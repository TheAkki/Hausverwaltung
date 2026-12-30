<?php

namespace App\Services\PythonExport\Sections;

use App\Models\Account;
use App\Models\BillingInterval;
use App\Models\Cost;
use App\Models\FixedAsset;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\InvoiceIssuerAccount;
use App\Models\InvoiceOccurrence;
use App\Models\InvoicePayment;
use App\Models\InvoiceReceipt;
use App\Models\InvoiceSeries;
use App\Models\InvoiceSeriesAllocation;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Services\PythonExport\ExportFiles;
use App\Services\PythonExport\PythonCode;
use App\Services\PythonExport\PythonLiteral;
use App\Services\PythonExport\PythonTuple;
use App\Services\PythonExport\VariableRegistry;
use Illuminate\Database\Eloquent\Builder;

/**
 * Serien, Rechnungen und Anlagegüter je Verwaltungsgruppe.
 *
 * Eine Rechnung kommt mit ihren genauen Kostenzeilen (costs=) und Zahlungen (payments=):
 * Die Anwendung rechnet beim Import nichts neu aus, ihre Termine, Aufteilung und
 * Prognose sind danach dieselben wie hier. Prognosezeilen einer Serie (ohne Rechnung)
 * entstehen beim Import von selbst.
 */
final class InvoiceSection extends Section
{
    /** So viele Rechnungen werden auf einmal gelesen (Speicher auf schwachen Servern). */
    public const CHUNK_SIZE = 200;

    /** Zuordnungen einer Rechnung (Morph-Alias) und wie sie zur Verwaltungsgruppe führen. */
    private const COSTABLE_PATHS = [
        'management_group' => null,
        'management_unit' => 'managementUnits',
        'rental_unit' => 'managementUnits.rentalUnits',
        'lease' => 'managementUnits.rentalUnits.leases',
    ];

    public function write(): void
    {
        foreach ($this->context->managementGroups() as $managementGroup) {
            $costables = $this->costables($managementGroup);
            $this->series($costables);
            $this->invoices($managementGroup, $costables);
            $this->fixedAssets($managementGroup);
        }
    }

    /**
     * IDs je Zuordnungsart der Verwaltungsgruppe.
     *
     * @return array<string, list<int>>
     */
    private function costables(ManagementGroup $managementGroup): array
    {
        $managementGroup->load('managementUnits.rentalUnits.leases');
        $ids = [];

        foreach (self::COSTABLE_PATHS as $type => $path) {
            $ids[$type] = $path === null ? [$managementGroup->id] : $this->idsAlong($managementGroup, $path);
        }

        return $ids;
    }

    /**
     * @return list<int>
     */
    private function idsAlong(ManagementGroup $managementGroup, string $path): array
    {
        $items = collect([$managementGroup]);

        foreach (explode('.', $path) as $relation) {
            $items = $items->flatMap(fn ($model) => $model->{$relation});
        }

        return $items->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @param  array<string, list<int>>  $costables
     */
    private function forCostables(Builder $query, array $costables): Builder
    {
        return $query->where(function (Builder $where) use ($costables) {
            foreach ($costables as $type => $ids) {
                $where->orWhere(fn (Builder $one) => $one->where('costable_type', $type)->whereIn('costable_id', $ids));
            }
        });
    }

    /**
     * @param  array<string, list<int>>  $costables
     */
    private function series(array $costables): void
    {
        $series = $this->forCostables(InvoiceSeries::query(), $costables)->orderBy('id')->get();

        if ($series->isNotEmpty()) {
            $this->script()->section(__('Serien'));
        }

        foreach ($series as $one) {
            $allocations = InvoiceSeriesAllocation::where('invoice_series_id', $one->id)->orderBy('id')->get()
                ->map(fn (InvoiceSeriesAllocation $allocation) => new PythonTuple([
                    $this->context->categoryName($allocation->cost_category_id), self::money($allocation, 'amount'),
                ]))->all();

            $this->script()->call($this->context->vars->assign(VariableRegistry::SERIES, $one), 'series', [
                $this->context->vars->ofId(InvoiceIssuer::class, self::integer($one, 'invoice_issuer_id')),
                $this->context->vars->ofMorph(self::text($one, 'costable_type'), self::integer($one, 'costable_id')),
                (string) self::text($one, 'periodicity'), self::date($one, 'recurrence_start'), $allocations,
            ], [
                'recurrence_end' => self::date($one, 'recurrence_end'),
                'issuer_account' => $this->context->vars->ofId(InvoiceIssuerAccount::class, self::integer($one, 'invoice_issuer_account_id')),
                'description' => self::text($one, 'description'),
            ]);
        }
    }

    /**
     * @param  array<string, list<int>>  $costables
     */
    private function invoices(ManagementGroup $managementGroup, array $costables): void
    {
        // Alles, was eine Rechnung braucht, je Block in wenigen Abfragen statt je Rechnung.
        $query = $this->forCostables(Invoice::query(), $costables)
            ->with(['tags', 'occurrences', 'receipts', 'payments', 'costs' => fn ($costs) => $costs->orderBy('period_date')->orderBy('id')]);

        if ($query->clone()->exists()) {
            $this->script()->section(__('Rechnungen: :name', ['name' => $managementGroup->description]));
        }

        $query->chunkById(self::CHUNK_SIZE, function ($invoices) {
            foreach ($invoices as $invoice) {
                $this->invoice($invoice);
            }
        });
    }

    private function invoice(Invoice $invoice): void
    {
        $costable = $this->context->vars->ofMorph(self::text($invoice, 'costable_type'), self::integer($invoice, 'costable_id'));
        $issuer = $this->context->vars->ofId(InvoiceIssuer::class, self::integer($invoice, 'invoice_issuer_id'));

        if ($costable === null || $issuer === null) {
            $this->context->warn(__('Rechnung vom :date ohne exportierbare Zuordnung oder Rechnungssteller – übersprungen.', [
                'date' => self::date($invoice, 'invoice_date'),
            ]));

            return;
        }

        $variable = $this->context->vars->assign(VariableRegistry::INVOICE, $invoice);
        $this->script()->call($variable, 'invoice',
            [$issuer, $costable, self::date($invoice, 'invoice_date'), (string) self::text($invoice, 'periodicity')],
            [...$this->invoiceFields($invoice), 'costs' => $this->costs($invoice, $costable), 'payments' => $this->payments($invoice)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceFields(Invoice $invoice): array
    {
        $segments = $this->segments($invoice);
        $settled = self::flag($invoice, Invoice::FIELD_SETTLED_VIA_BILLING);
        $files = $this->receipts($invoice);

        return [
            'amount' => $segments === null ? self::money($invoice, 'amount') : null,
            'effective_amount' => self::money($invoice, 'effective_amount'),
            'invoice_number' => self::text($invoice, 'invoice_number'),
            'description' => self::text($invoice, 'description'),
            'booking_date' => self::date($invoice, 'booking_date'),
            'recurrence_start' => $segments === null ? self::date($invoice, 'recurrence_start') : null,
            'recurrence_end' => $segments === null ? self::date($invoice, 'recurrence_end') : null,
            'disable_amount_cap' => self::flag($invoice, 'disable_amount_cap') ?: null,
            Invoice::FIELD_SETTLED_VIA_BILLING => $settled === Invoice::settlesViaBillingByDefault(self::text($invoice, 'costable_type')) ? null : $settled,
            'issuer_account' => $this->context->vars->ofId(InvoiceIssuerAccount::class, self::integer($invoice, 'invoice_issuer_account_id')),
            'series' => $this->context->vars->ofId(InvoiceSeries::class, self::integer($invoice, InvoiceSeries::FIELD_SERIES)),
            'loan_account' => $this->context->vars->ofId(Account::class, self::integer($invoice, Invoice::FIELD_LOAN_ACCOUNT)),
            'tags' => $invoice->tags->sortBy('name')->pluck('name')->map(fn ($name) => (string) $name)->values()->all() ?: null,
            'segments' => $segments === null ? null : $this->withAllocations($invoice, $segments),
            'occurrences' => $this->occurrences($invoice),
            'file' => count($files) === 1 ? $files[0] : ($files ?: null),
        ];
    }

    /**
     * Betragsintervalle, wie die Rechnung sie festhält.
     *
     * @return list<array<string, mixed>>|null
     */
    private function segments(Invoice $invoice): ?array
    {
        $segments = $invoice->amount_segments;

        if (! is_array($segments) || $segments === []) {
            return null;
        }

        return array_values(array_map(fn (array $segment) => [
            'start_date' => PythonLiteral::date($segment['start_date'] ?? null),
            'end_date' => PythonLiteral::date($segment['end_date'] ?? null),
            'amount' => PythonLiteral::money($segment['amount'] ?? null),
        ], $segments));
    }

    /**
     * Je Betragsintervall die Aufteilung seines ersten Termins – nur nötig, damit die
     * Rechnung angelegt werden kann; danach gelten die genauen Kostenzeilen. Ergibt sie
     * nicht den Betrag des Intervalls (kein Termin darin, abweichende Buchung), steht nur
     * die erste Kategorie der Rechnung mit offenem Betrag da – die API prüft dann keine
     * Summe.
     *
     * @param  list<array<string, mixed>>  $segments
     * @return list<array<string, mixed>>
     */
    private function withAllocations(Invoice $invoice, array $segments): array
    {
        $first = $this->firstTermIn($invoice, null, null)[0] ?? null;
        $fallback = $first === null ? [] : [new PythonTuple([$first->items[0], null])];

        return array_map(function (array $segment) use ($invoice, $fallback) {
            $shares = $this->firstTermIn($invoice, $segment['start_date'], $segment['end_date']);

            return [...$segment, 'allocations' => self::sumsTo($shares, $segment['amount']) ? $shares : $fallback];
        }, $segments);
    }

    /**
     * @param  list<PythonTuple>  $shares
     */
    private static function sumsTo(array $shares, ?float $amount): bool
    {
        $sum = array_sum(array_map(fn (PythonTuple $share) => (float) $share->items[1], $shares));

        return $shares !== [] && $amount !== null && round($sum, 2) === round($amount, 2);
    }

    /**
     * Aufteilung (kategorie, betrag) des ersten Termins zwischen $start und $end.
     *
     * @return list<PythonTuple>
     */
    private function firstTermIn(Invoice $invoice, ?string $start, ?string $end): array
    {
        $inside = $invoice->costs->filter(function (Cost $cost) use ($start, $end) {
            $date = (string) self::date($cost, 'period_date');

            return ($start === null || $date >= $start) && ($end === null || $date <= $end);
        })->values();
        $first = self::date($inside->first() ?? new Cost, 'period_date');

        return $inside->filter(fn (Cost $cost) => self::date($cost, 'period_date') === $first)->values()
            ->map(fn (Cost $cost) => new PythonTuple([$this->context->categoryName($cost->cost_category_id), self::money($cost, 'amount')]))
            ->all();
    }

    /**
     * @return list<PythonTuple>|null
     */
    private function occurrences(Invoice $invoice): ?array
    {
        if (self::text($invoice, 'periodicity') !== Invoice::PERIODICITY_MANUAL) {
            return null;
        }

        return $invoice->occurrences->sortBy(fn (InvoiceOccurrence $occurrence) => [self::date($occurrence, 'occurrence_date'), $occurrence->id])->values()
            ->map(fn (InvoiceOccurrence $occurrence) => new PythonTuple([
                self::date($occurrence, 'occurrence_date'), self::money($occurrence, 'amount'),
            ]))->all();
    }

    /**
     * @return list<string>
     */
    private function receipts(Invoice $invoice): array
    {
        return $invoice->receipts->sortBy('id')->values()
            ->map(fn (InvoiceReceipt $receipt) => $this->context->file(ExportFiles::RECEIPTS,
                self::text($receipt, 'file_path'), self::text($receipt, 'original_name'), __('Beleg')))
            ->filter()->values()->all();
    }

    /**
     * Kostenzeilen (termin, kategorie, betrag, intervall[, notiz[, zuordnung]]).
     *
     * @return list<PythonTuple>
     */
    private function costs(Invoice $invoice, PythonCode $costable): array
    {
        $rows = [];

        foreach ($invoice->costs as $cost) {
            $row = $this->cost($cost, $costable);

            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    private function cost(Cost $cost, PythonCode $invoiceCostable): ?PythonTuple
    {
        $category = $this->context->categoryName($cost->cost_category_id);
        $interval = $this->context->vars->ofId(BillingInterval::class, self::integer($cost, 'billing_interval_id'));
        $costable = $this->context->vars->ofMorph(self::text($cost, 'costable_type'), self::integer($cost, 'costable_id'));

        if ($category === null || $interval === null || $costable === null) {
            $this->context->warn(__('Kostenzeile vom :date ohne exportierbare Kategorie, Abrechnungsintervall oder Zuordnung – übersprungen.', [
                'date' => self::date($cost, 'period_date'),
            ]));

            return null;
        }

        $items = [self::date($cost, 'period_date'), $category, self::money($cost, 'amount'), $interval];
        $note = self::text($cost, 'note');
        $otherCostable = $costable->code !== $invoiceCostable->code;

        if ($note !== null || $otherCostable) {
            $items[] = $note;
        }

        if ($otherCostable) {
            $items[] = $costable;
        }

        return new PythonTuple($items);
    }

    /**
     * Zahlungen (termin, zahlungsdatum, betrag[, konto]).
     *
     * @return list<PythonTuple>
     */
    private function payments(Invoice $invoice): array
    {
        return $invoice->payments->sortBy(fn (InvoicePayment $payment) => [self::date($payment, 'payment_date'), $payment->id])->values()
            ->map(function (InvoicePayment $payment) {
                $items = [self::date($payment, 'period_date'), self::date($payment, 'payment_date'), self::money($payment, 'amount')];
                $account = $this->context->vars->ofId(Account::class, self::integer($payment, 'account_id'));

                return new PythonTuple($account === null ? $items : [...$items, $account]);
            })->all();
    }

    private function fixedAssets(ManagementGroup $managementGroup): void
    {
        $assets = FixedAsset::where('management_group_id', $managementGroup->id)->orderBy('id')->get();

        if ($assets->isNotEmpty()) {
            $this->script()->section(__('Anlagegüter'));
        }

        foreach ($assets as $asset) {
            $rate = self::raw($asset, 'depreciation_rate');
            $this->script()->call(null, 'fixed_asset', [
                $this->context->vars->of($managementGroup), (string) $asset->description,
                self::date($asset, 'acquisition_date'), self::money($asset, 'acquisition_cost'),
            ], [
                'useful_life_years' => self::integer($asset, 'useful_life_years'),
                'depreciation_rate' => $rate === null || $rate === '' ? null : (float) $rate,
                'type' => self::text($asset, 'type'),
                'management_unit' => $this->context->vars->ofId(ManagementUnit::class, self::integer($asset, 'management_unit_id')),
                'invoice' => $this->context->vars->ofId(Invoice::class, self::integer($asset, 'invoice_id')),
                'disposal_date' => self::date($asset, 'disposal_date'),
                'disposal_type' => self::text($asset, 'disposal_type'),
                'notes' => self::text($asset, 'notes'),
            ]);
        }
    }
}
