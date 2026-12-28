<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ProvidesInvoiceFormData;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\InvoiceIssuerAccount;
use App\Models\InvoiceSeries;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\RentalUnit;
use App\Models\SettlementClaim;
use App\Models\Tag;
use App\Rules\DateAfterField;
use App\Rules\SameSignAs;
use App\Services\GroupOwnership\GroupOwnership;
use App\Services\InvoiceListSort;
use App\Services\InvoiceReceipts;
use App\Services\InvoiceSeries\CostableManagementGroup;
use App\Services\InvoiceSeries\InvalidSeriesException;
use App\Services\InvoiceSeries\InvoiceSeriesService;
use App\Services\InvoiceSeries\OnceInvoiceSync;
use App\Services\Tags\RecordTags;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * CRUD for Invoices, including validation of recurring/manual periodicity and
 * generation of allocated Costs against the chosen costable entity.
 */
class InvoiceController extends Controller
{
    /** Session-Hinweis: Betrag/Termin geändert, Kostenzeilen und Zahlungen nicht mitgezogen (OnceInvoiceSync). */
    public const COST_SYNC_FLASH = 'invoice-cost-sync';

    use ProvidesInvoiceFormData;

    /** Höchstzahl der Forderungen, die die Suche nach einem Tag zusätzlich zeigt. */
    private const TAGGED_CLAIMS_LIMIT = 200;

    /**
     * Kriterien von "Rechnungen finden"; ist eines ausgefüllt, durchsucht die Übersicht
     * auch erledigte Rechnungen.
     */
    public const SEARCH_FIELDS = [
        'issuer_id', 'issuer_account_id', 'date_from', 'date_to', 'amount_min', 'amount_max', 'cost_category_id',
        'description', 'booking_date_from', 'booking_date_to', 'has_file', 'invoice_number', 'tag',
    ];

    public function __construct()
    {
        $this->authorizeResource(Invoice::class, 'invoice');
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request, InvoiceListSort $listSort): View
    {
        $showCompleted = $request->boolean('show_completed');
        $searching = $this->isSearching($request);
        $sort = InvoiceListSort::fromRequest($request);

        $query = Invoice::visibleTo($request->user())
            ->with('invoiceIssuer', 'costable', 'costs', 'payments', 'tags');

        // "Erledigt" (Invoice::isSettled(): komplett bezahlt oder über die
        // Betriebskostenabrechnung verrechnet) ausgeblendet, sofern nicht "show_completed"
        // gesetzt ist (analog zu LeaseController::index()s "show_expired") oder gesucht
        // wird – eine Suche umfasst immer auch erledigte Rechnungen. In SQL
        // (Invoice::scopeUnsettled()), damit paginate() auf der echten Gesamtzahl arbeitet.
        if (! $showCompleted && ! $searching) {
            $query->unsettled();
        }

        $this->applySearch($query, $request);
        $listSort->apply($query, $sort);

        $invoices = $query->paginate(20)->withQueryString();

        $user = $request->user();

        return view('invoices.index', [
            'invoices' => $invoices,
            'sort' => $sort,
            'showCompleted' => $showCompleted,
            'searching' => $searching,
            'invoiceIssuers' => InvoiceIssuer::visibleTo($user)->orderBy('name')->get(),
            // Je Name einmal: dieselbe Kategorie kann in mehreren Gruppen angelegt sein
            // (z. B. persönliche Gruppe und GbR); die Suche findet alle gleichnamigen.
            'costCategories' => CostCategory::visibleTo($user)->orderBy('name')->orderBy('id')->get()->unique('name')->values(),
            'accountsByIssuer' => InvoiceIssuerAccount::whereIn('invoice_issuer_id', InvoiceIssuer::visibleTo($user)->pluck('id'))
                ->orderBy('customer_number')->get()->groupBy('invoice_issuer_id'),
            'tagNames' => app(RecordTags::class)->suggestions($user),
            'searchedTag' => $this->searchedTag($request),
            'taggedClaims' => $this->taggedClaims($request),
        ]);
    }

    /**
     * Ob mindestens ein Kriterium von "Rechnungen finden" ausgefüllt ist (ein leer
     * abgeschicktes Suchformular zählt nicht).
     */
    private function isSearching(Request $request): bool
    {
        foreach (self::SEARCH_FIELDS as $field) {
            $value = $request->input($field);

            if (is_string($value) && trim($value) !== '') {
                return true;
            }
        }

        return false;
    }

    /** Das gesuchte Tag ("tag") oder null. */
    private function searchedTag(Request $request): ?string
    {
        $tag = $request->input('tag');

        return is_string($tag) && trim($tag) !== '' ? trim($tag) : null;
    }

    /**
     * Bei der Suche nach einem Tag auch die Forderungen mit diesem Tag (Konzept.md
     * "#### Tags") – nur aus den eigenen Gruppen: das Tag liegt immer in der Gruppe der
     * Forderung (RecordTags).
     *
     * @return Collection<int, SettlementClaim>
     */
    private function taggedClaims(Request $request)
    {
        $tag = $this->searchedTag($request);

        if ($tag === null) {
            return collect();
        }

        return SettlementClaim::whereHas('tags', fn ($q) => $q->visibleTo($request->user())->named([$tag]))
            ->with('tags', 'lease.tenants', 'lease.rentalUnit', 'rentalUnit', 'billingInterval')
            ->orderByDesc('date')->orderByDesc('id')
            ->limit(self::TAGGED_CLAIMS_LIMIT)
            ->get();
    }

    /**
     * "Rechnungen finden" (Konzept.md "#### Rechnungen findem"): filtert die Übersicht
     * nach Rechnungssteller (und dessen Accounts), Rechnungsdatum-Zeitraum,
     * Betragsbereich, Kategorie, Beschreibung, Buchungsdatum-Zeitraum, ob ein Beleg
     * (Datei) vorhanden ist, sowie der Rechnungsnummer. Alle ausgefüllten Kriterien
     * werden je nach "match" (per AskUserQuestion geklärt: ein globaler Schalter statt
     * eines vollen UND/ODER-Ausdrucksbaums) entweder alle mit UND oder alle mit ODER
     * verknüpft.
     */
    /**
     * Die gewählte Kategorie und alle sichtbaren gleichen Namens (in anderen Gruppen).
     * Eine nicht sichtbare oder unbekannte Id ergibt keine Kategorie, also keinen Treffer.
     *
     * @return list<int>
     */
    private function sameNamedCategoryIds(Request $request): array
    {
        $visible = fn () => CostCategory::visibleTo($request->user());
        $name = $visible()->whereKey($request->integer('cost_category_id'))->value('name');

        return $name === null ? [] : $visible()->where('name', $name)->pluck('id')->all();
    }

    private function applySearch(Builder $query, Request $request): void
    {
        $filters = [];

        if ($request->filled('issuer_account_id')) {
            $accountId = $request->integer('issuer_account_id');
            $filters[] = fn ($q) => $q->where('invoice_issuer_account_id', $accountId);
        } elseif ($request->filled('issuer_id')) {
            $issuerId = $request->integer('issuer_id');
            $filters[] = fn ($q) => $q->where('invoice_issuer_id', $issuerId);
        }

        if ($request->filled('date_from')) {
            $filters[] = fn ($q) => $q->whereDate('invoice_date', '>=', $request->date('date_from'));
        }
        if ($request->filled('date_to')) {
            $filters[] = fn ($q) => $q->whereDate('invoice_date', '<=', $request->date('date_to'));
        }

        if ($request->filled('amount_min')) {
            $filters[] = fn ($q) => $q->where('amount', '>=', (float) $request->input('amount_min'));
        }
        if ($request->filled('amount_max')) {
            $filters[] = fn ($q) => $q->where('amount', '<=', (float) $request->input('amount_max'));
        }

        if ($request->filled('cost_category_id')) {
            $categoryIds = $this->sameNamedCategoryIds($request);
            $filters[] = fn ($q) => $q->whereHas('costs', fn ($cq) => $cq->whereIn('cost_category_id', $categoryIds));
        }

        if ($request->filled('description')) {
            $description = $request->input('description');
            $filters[] = fn ($q) => $q->where('description', 'like', '%'.$description.'%');
        }

        if ($request->filled('booking_date_from') || $request->filled('booking_date_to')) {
            $from = $request->filled('booking_date_from') ? $request->date('booking_date_from') : null;
            $to = $request->filled('booking_date_to') ? $request->date('booking_date_to') : null;
            // Sowohl das eigene booking_date der Rechnung (relevant bei einmaligen
            // Rechnungen ohne je erzeugte Kostenzeile) als auch das Datum jeder ihrer
            // Zahlungen (Konzept.md "#### Zahlungen") zählt.
            $filters[] = function ($q) use ($from, $to) {
                $withRange = fn (string $column) => function ($q2) use ($from, $to, $column) {
                    $q2->whereNotNull($column);
                    if ($from) {
                        $q2->whereDate($column, '>=', $from);
                    }
                    if ($to) {
                        $q2->whereDate($column, '<=', $to);
                    }

                    return $q2;
                };

                $q->where($withRange('booking_date'))->orWhereHas('payments', $withRange('payment_date'));
            };
        }

        if ($request->filled('has_file')) {
            $hasFile = $request->input('has_file') === 'yes';
            $filters[] = fn ($q) => $hasFile ? $q->has('receipts') : $q->doesntHave('receipts');
        }

        if ($request->filled('invoice_number')) {
            $invoiceNumber = $request->input('invoice_number');
            $filters[] = fn ($q) => $q->where('invoice_number', 'like', '%'.$invoiceNumber.'%');
        }

        // Tag (Konzept.md "#### Tags"): gleichnamige Tags aller sichtbaren Gruppen zählen.
        if (is_string($request->input('tag')) && $request->filled('tag')) {
            $tag = $request->string('tag')->toString();
            $filters[] = fn ($q) => $q->whereHas('tags', fn ($tq) => $tq->named([$tag]));
        }

        if ($filters === []) {
            return;
        }

        $matchAll = $request->input('match', 'all') !== 'any';

        $query->where(function ($q) use ($filters, $matchAll) {
            foreach ($filters as $filter) {
                $matchAll ? $q->where($filter) : $q->orWhere($filter);
            }
        });
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request): View
    {
        $selectedCostable = null;
        $backTo = route('invoices.index');

        if ($request->filled('lease_id')) {
            $lease = Lease::findOrFail($request->query('lease_id'));
            $this->authorize('update', $lease);
            $selectedCostable = "{$lease->getMorphClass()}:{$lease->id}";
            $backTo = route('leases.show', $lease).'#rechnungen';
        }

        return view('invoices.create', [
            ...$this->invoiceFormData($request),
            'selectedCostable' => $selectedCostable,
            'backTo' => $backTo,
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request, InvoiceSeriesService $series): RedirectResponse
    {
        $validated = $this->validateInvoice($request);
        $tags = app(RecordTags::class)->fromRequest($request);

        abort_unless(
            InvoiceIssuer::visibleTo($request->user())->whereKey($validated['invoice_issuer_id'])->exists(),
            403
        );

        [$costableType, $costableId] = explode(':', $validated['costable']);
        $costable = $this->resolveCostable($costableType, $costableId);
        $this->authorize('update', $costable);

        $costCategory = CostCategory::findOrFail($validated['cost_category_id']);
        $this->authorize('view', $costCategory);
        $this->assertFitsManagementGroup($validated['invoice_issuer_id'], $costCategory, $costable);
        $this->assertSeriesVisible($request, $validated);

        $invoice = Invoice::create([
            ...collect($validated)->except(InvoiceReceipts::FIELD_FILES)->all(),
            'costable_type' => $costable->getMorphClass(),
            'costable_id' => $costable->getKey(),
            'amount' => $validated['periodicity'] === Invoice::PERIODICITY_MANUAL
                ? collect($validated['occurrences'])->sum('amount')
                : $validated['amount'],
            'disable_amount_cap' => $request->boolean('disable_amount_cap'),
            // Das Formular schickt den Schalter immer mit; fehlt er, belegt InvoiceObserver ihn vor.
            ...$this->settledViaBilling($request),
        ]);
        $this->attachUpload($request, $invoice);

        if ($validated['periodicity'] === Invoice::PERIODICITY_MANUAL) {
            foreach ($validated['occurrences'] as $occurrence) {
                $invoice->occurrences()->create($occurrence);
            }
            $invoice->load('occurrences');
        }

        $series->write($invoice, $costable, $costCategory);
        app(RecordTags::class)->syncIfGiven($invoice, $tags);

        return $costable instanceof Lease
            ? redirect()->route('leases.show', $costable)->withFragment('rechnungen')
            : redirect()->route('invoices.show', $invoice);
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, Invoice $invoice): View
    {
        $invoice->load('invoiceIssuer', 'costable', 'occurrences', 'tags', 'receipts', 'series.invoiceIssuer', 'costs.costCategory', 'costs.costable', 'costs.billingInterval', 'payments.account', 'fixedAssets');

        return view('invoices.show', [...$this->invoiceFormData($request, $request->user()->can('update', $invoice)), 'invoice' => $invoice]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Request $request, Invoice $invoice): View
    {
        $invoice->load('occurrences', 'costable', 'tags', 'receipts', 'costs.costCategory', 'costs.costable', 'costs.billingInterval', 'payments.account');

        return view('invoices.edit', [...$this->invoiceFormData($request), 'invoice' => $invoice]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Invoice $invoice): RedirectResponse
    {
        $validated = $request->validate([
            'invoice_issuer_id' => ['required', 'exists:invoice_issuers,id'],
            'amount' => ['required', 'numeric'],
            'effective_amount' => ['nullable', 'numeric', new SameSignAs($request->input('amount'))],
            'invoice_number' => ['nullable', 'string', 'max:255'],
            'invoice_date' => ['required', 'date'],
            'booking_date' => ['nullable', 'date'],
            'description' => ['nullable', 'string'],
            ...InvoiceReceipts::rules(withRemoval: true),
            'recurrence_start' => ['nullable', 'date'],
            'recurrence_end' => ['nullable', 'date', new DateAfterField($request->input('recurrence_start'), 'Das Ende der Wiederholung muss am oder nach dem Beginn liegen.', orEqual: true)],
            InvoiceSeries::FIELD_SERIES => ['nullable', 'integer'],
            Invoice::FIELD_LOAN_ACCOUNT => ['nullable', 'integer'],
        ]);

        $tags = app(RecordTags::class)->fromRequest($request);
        $this->assertSeriesVisible($request, $validated);

        abort_unless(
            InvoiceIssuer::visibleTo($request->user())->whereKey($validated['invoice_issuer_id'])->exists(),
            403
        );

        $validated['disable_amount_cap'] = $request->boolean('disable_amount_cap');
        $validated = [...$validated, ...$this->settledViaBilling($request)];

        // Ein Kundenaccount gehört zu genau einem Rechnungssteller (ReferenceIntegrity).
        if ((int) $validated['invoice_issuer_id'] !== $invoice->invoice_issuer_id) {
            $validated['invoice_issuer_account_id'] = null;
        }

        // Betrag/Termin einer einmaligen Rechnung: Kostenzeile und automatische Zahlung ziehen mit.
        $costSync = DB::transaction(function () use ($invoice, $validated) {
            $before = OnceInvoiceSync::snapshot($invoice);
            $invoice->update(collect($validated)->except([InvoiceReceipts::FIELD_FILES, InvoiceReceipts::FIELD_REMOVE])->all());

            return app(OnceInvoiceSync::class)->follow($invoice, $before);
        });
        $this->attachUpload($request, $invoice);
        app(RecordTags::class)->syncIfGiven($invoice, $tags);

        $redirect = $invoice->costable instanceof Lease
            ? redirect()->route('leases.show', $invoice->costable)->withFragment('rechnungen')
            : redirect()->route('invoices.show', $invoice);

        return $costSync === OnceInvoiceSync::MANUAL ? $redirect->with(self::COST_SYNC_FLASH, $costSync) : $redirect;
    }

    /**
     * Retroactively generate the missing Cost rows for a recurring invoice that was
     * assigned its Zuordnung (costable) after creation, so it never went through the
     * automatic per-occurrence generation that happens at invoice creation time.
     */
    public function completeSeries(Request $request, Invoice $invoice, InvoiceSeriesService $series): RedirectResponse
    {
        abort_if($invoice->costable === null, 422, 'Die Rechnung hat keine Zuordnung.');
        $this->authorize('update', $invoice);
        abort_unless(in_array($invoice->periodicity, [
            Invoice::PERIODICITY_WEEKLY, Invoice::PERIODICITY_BIWEEKLY, Invoice::PERIODICITY_MONTHLY,
            Invoice::PERIODICITY_QUARTERLY, Invoice::PERIODICITY_YEARLY,
        ], true), 422, 'Serie kann nur bei wiederkehrenden Rechnungen vervollständigt werden.');

        $validated = $request->validate([
            'cost_category_id' => ['required', 'exists:cost_categories,id'],
            'until' => ['nullable', 'date'],
        ]);

        $costCategory = CostCategory::findOrFail($validated['cost_category_id']);
        $this->authorize('view', $costCategory);
        GroupOwnership::assertCategoryFits($costCategory, CostableManagementGroup::of($invoice->costable));

        try {
            $series->complete($invoice, $costCategory, isset($validated['until']) ? Carbon::parse($validated['until'])->toDateString() : null);
        } catch (InvalidSeriesException $exception) {
            throw ValidationException::withMessages(['until' => $exception->getMessage()]);
        }

        return redirect()->route('invoices.show', $invoice);
    }

    /**
     * Rechnungssteller und Kategorie gehören zur Benutzergruppe der Verwaltungsgruppe
     * der Zuordnung (GroupOwnership) – geprüft, bevor Rechnung und Kostenzeilen entstehen.
     */
    private function assertFitsManagementGroup(int|string $issuerId, CostCategory $costCategory, Model $costable): void
    {
        $managementGroup = CostableManagementGroup::of($costable);

        GroupOwnership::assertIssuerFits(InvoiceIssuer::findOrFail($issuerId), $managementGroup);
        GroupOwnership::assertCategoryFits($costCategory, $managementGroup);
    }

    /**
     * "Gehört zu Serie": nur eine Serie, die der Benutzer sehen darf. Ob die Rechnung zu
     * ihr passt, prüft InvoiceObserver (SeriesMembership).
     *
     * @param  array<string, mixed>  $validated
     */
    private function assertSeriesVisible(Request $request, array $validated): void
    {
        $seriesId = $validated[InvoiceSeries::FIELD_SERIES] ?? null;

        if ($seriesId !== null && ! InvoiceSeries::visibleTo($request->user())->whereKey($seriesId)->exists()) {
            throw ValidationException::withMessages([InvoiceSeries::FIELD_SERIES => __('Die Serie gibt es nicht.')]);
        }
    }

    /**
     * Hochgeladene Belege an die Rechnung hängen und angekreuzte entfernen.
     */
    private function attachUpload(Request $request, Invoice $invoice): void
    {
        app(InvoiceReceipts::class)->applyRequest($request, $invoice);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Invoice $invoice): RedirectResponse
    {
        $costable = $invoice->costable;

        app(InvoiceReceipts::class)->removeAll($invoice);

        $invoice->delete();

        return $costable instanceof Lease
            ? redirect()->route('leases.show', $costable)->withFragment('rechnungen')
            : redirect()->route('invoices.index');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateInvoice(Request $request): array
    {
        $signReference = $request->input('periodicity') === Invoice::PERIODICITY_MANUAL
            ? $request->input('occurrences.0.amount')
            : $request->input('amount');

        $validated = $request->validate([
            'invoice_issuer_id' => ['required', 'exists:invoice_issuers,id'],
            'invoice_issuer_account_id' => ['nullable', 'exists:invoice_issuer_accounts,id'],
            'invoice_number' => ['nullable', 'string', 'max:255'],
            'invoice_date' => ['required', 'date'],
            'booking_date' => ['nullable', 'date'],
            'description' => ['nullable', 'string'],
            ...InvoiceReceipts::rules(),
            'effective_amount' => ['nullable', 'numeric', new SameSignAs($signReference)],
            'periodicity' => ['required', 'in:once,weekly,biweekly,monthly,quarterly,yearly,manual'],
            'recurrence_start' => ['required_if:periodicity,weekly,biweekly,monthly,quarterly,yearly', 'nullable', 'date'],
            'recurrence_end' => ['required_if:periodicity,weekly,biweekly,monthly,quarterly,yearly', 'nullable', 'date', new DateAfterField($request->input('recurrence_start'), 'Das Ende der Wiederholung muss am oder nach dem Beginn liegen.', orEqual: true)],
            'occurrences' => ['required_if:periodicity,manual', 'array'],
            'occurrences.*.occurrence_date' => ['required_with:occurrences', 'date'],
            'occurrences.*.amount' => ['required_with:occurrences', 'numeric', new SameSignAs($signReference)],
            'amount' => ['required_unless:periodicity,manual', 'nullable', 'numeric'],
            'costable' => ['required', 'string'],
            'billing_interval_id' => ['required', 'exists:billing_intervals,id'],
            'cost_category_id' => ['required', 'exists:cost_categories,id'],
            InvoiceSeries::FIELD_SERIES => ['nullable', 'integer'],
            Invoice::FIELD_LOAN_ACCOUNT => ['nullable', 'integer'],
        ]);

        if ($validated['periodicity'] === Invoice::PERIODICITY_MANUAL && empty($validated['occurrences'])) {
            throw ValidationException::withMessages([
                'occurrences' => 'Bei händischer Periodizität muss mindestens ein Termin angegeben werden.',
            ]);
        }

        return $validated;
    }

    private function resolveCostable(string $type, int|string $id): Model
    {
        $class = Relation::getMorphedModel($type);

        abort_if($class === null, 404);

        return match ($class) {
            ManagementGroup::class => ManagementGroup::findOrFail($id),
            ManagementUnit::class => ManagementUnit::findOrFail($id),
            RentalUnit::class => RentalUnit::findOrFail($id),
            Lease::class => Lease::findOrFail($id),
            default => abort(404),
        };
    }

    /**
     * Schalter "Wird über die Betriebskostenabrechnung verrechnet" aus der Anfrage –
     * leer, wenn er fehlt (Anlegen: Vorbelegung, Bearbeiten: unverändert).
     *
     * @return array<string, bool>
     */
    private function settledViaBilling(Request $request): array
    {
        return $request->has(Invoice::FIELD_SETTLED_VIA_BILLING)
            ? [Invoice::FIELD_SETTLED_VIA_BILLING => $request->boolean(Invoice::FIELD_SETTLED_VIA_BILLING)]
            : [];
    }
}
