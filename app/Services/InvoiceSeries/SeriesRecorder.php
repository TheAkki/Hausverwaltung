<?php

namespace App\Services\InvoiceSeries;

use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\InvoiceSeries;
use App\Models\ManagementGroup;
use App\Services\GroupOwnership\GroupOwnership;
use App\Services\GroupOwnership\ReferenceIntegrity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Serie anlegen und ändern (Konzept.md "#### Serie") – eine Logik für Web, REST-API und
 * Seeder. Die Aufrufer prüfen nur die Form der Eingabe (Typen, Pflichtfelder); die
 * fachlichen Regeln stehen hier:
 *
 * - Periodizität monatlich, quartalsweise oder jährlich, Ende nicht vor dem Beginn,
 * - mindestens eine Kategorie, jede höchstens einmal, alle aus der Benutzergruppe der
 *   Verwaltungsgruppe; Rechnungssteller ebenso, Kundenaccount von diesem Rechnungssteller,
 * - hat die Serie schon Rechnungen, müssen sie nach der Änderung noch passen
 *   (SeriesMembership).
 *
 * Danach wird die Prognose neu berechnet (SeriesForecast).
 */
final class SeriesRecorder
{
    public const FIELD_PERIODICITY = 'periodicity';

    public const FIELD_END = 'recurrence_end';

    public const FIELD_ALLOCATIONS = 'allocations';

    public function __construct(private readonly SeriesForecast $forecast) {}

    /**
     * @param  array{invoice_issuer_id: int|string, invoice_issuer_account_id?: int|string|null, description?: ?string, periodicity: string, recurrence_start: string, recurrence_end?: ?string}  $attributes
     * @param  list<array{cost_category_id: int|string, amount?: float|int|string|null}>  $allocations
     *
     * @throws ValidationException
     */
    public function create(Model $costable, array $attributes, array $allocations): InvoiceSeries
    {
        $series = new InvoiceSeries([
            ...$this->attributes($attributes),
            'costable_type' => $costable->getMorphClass(),
            'costable_id' => $costable->getKey(),
        ]);

        return $this->save($series, $costable, $allocations);
    }

    /**
     * @param  array<string, mixed>  $attributes  wie bei create(), ohne Zuordnung
     * @param  list<array{cost_category_id: int|string, amount?: float|int|string|null}>|null  $allocations  null = unverändert
     *
     * @throws ValidationException
     */
    public function update(InvoiceSeries $series, array $attributes, ?array $allocations, ?Model $costable = null): InvoiceSeries
    {
        $costable ??= $series->costable;

        // Ein Kundenaccount gehört zu genau einem Rechnungssteller (ReferenceIntegrity).
        if (isset($attributes['invoice_issuer_id']) && (int) $attributes['invoice_issuer_id'] !== (int) $series->invoice_issuer_id
            && ! array_key_exists('invoice_issuer_account_id', $attributes)) {
            $attributes['invoice_issuer_account_id'] = null;
        }

        $series->fill([
            ...$this->attributes([...$series->only(['invoice_issuer_id', 'invoice_issuer_account_id', 'description', 'periodicity']),
                'recurrence_start' => $series->recurrence_start?->toDateString(),
                'recurrence_end' => $series->recurrence_end?->toDateString(),
                ...$attributes]),
            'costable_type' => $costable->getMorphClass(),
            'costable_id' => $costable->getKey(),
        ]);

        $allocations ??= $series->allocations->map(fn ($allocation) => [
            'cost_category_id' => $allocation->cost_category_id, 'amount' => $allocation->amount,
        ])->all();

        return $this->save($series, $costable, $allocations);
    }

    /**
     * @param  list<array{cost_category_id: int|string, amount?: float|int|string|null}>  $allocations
     */
    private function save(InvoiceSeries $series, Model $costable, array $allocations): InvoiceSeries
    {
        $this->assertSchedule($series);
        $managementGroup = CostableManagementGroup::of($costable);
        GroupOwnership::assertIssuerFits(InvoiceIssuer::findOrFail($series->invoice_issuer_id), $managementGroup);
        ReferenceIntegrity::assertIssuerAccountBelongsTo($series->invoice_issuer_account_id, $series->invoice_issuer_id);
        $categories = $this->categories($allocations, $managementGroup);

        DB::transaction(function () use ($series, $allocations, $categories) {
            $series->save();
            $this->assertInvoicesStillFit($series);
            $series->allocations()->delete();

            foreach ($allocations as $i => $allocation) {
                $series->allocations()->create([
                    'cost_category_id' => $categories[$i]->id,
                    'amount' => round((float) ($allocation['amount'] ?? 0), 2),
                ]);
            }
        });

        $this->forecast->refresh($series->fresh());

        return $series->fresh(['allocations.costCategory', 'invoiceIssuer', 'invoiceIssuerAccount', 'costable']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function attributes(array $attributes): array
    {
        $description = trim((string) ($attributes['description'] ?? ''));
        $end = $attributes['recurrence_end'] ?? null;

        return [
            'invoice_issuer_id' => (int) $attributes['invoice_issuer_id'],
            'invoice_issuer_account_id' => empty($attributes['invoice_issuer_account_id']) ? null : (int) $attributes['invoice_issuer_account_id'],
            'description' => $description !== '' ? $description : null,
            'periodicity' => (string) $attributes['periodicity'],
            'recurrence_start' => Carbon::parse($attributes['recurrence_start'])->toDateString(),
            'recurrence_end' => $end === null || $end === '' ? null : Carbon::parse($end)->toDateString(),
        ];
    }

    private function assertSchedule(InvoiceSeries $series): void
    {
        if (! in_array($series->periodicity, InvoiceSeries::PERIODICITIES, true)) {
            throw ValidationException::withMessages([
                self::FIELD_PERIODICITY => __('Eine Serie wiederholt sich monatlich, quartalsweise oder jährlich.'),
            ]);
        }

        if ($series->recurrence_end !== null && $series->recurrence_end->lt($series->recurrence_start)) {
            throw ValidationException::withMessages([
                self::FIELD_END => __('Das Ende der Serie muss am oder nach ihrem Beginn liegen.'),
            ]);
        }
    }

    /**
     * @param  list<array{cost_category_id: int|string, amount?: float|int|string|null}>  $allocations
     * @return list<CostCategory>
     */
    private function categories(array $allocations, ManagementGroup $managementGroup): array
    {
        if ($allocations === []) {
            throw ValidationException::withMessages([
                self::FIELD_ALLOCATIONS => __('Eine Serie braucht mindestens eine Kategorie.'),
            ]);
        }

        $ids = array_map(fn (array $allocation) => (int) $allocation['cost_category_id'], $allocations);

        if (count(array_unique($ids)) !== count($ids)) {
            throw ValidationException::withMessages([
                self::FIELD_ALLOCATIONS => __('Jede Kategorie darf in einer Serie nur einmal vorkommen.'),
            ]);
        }

        return array_map(function (int $id) use ($managementGroup) {
            $category = CostCategory::find($id);

            if ($category === null) {
                throw ValidationException::withMessages([self::FIELD_ALLOCATIONS => __('Die Kategorie gibt es nicht.')]);
            }

            GroupOwnership::assertCategoryFits($category, $managementGroup, self::FIELD_ALLOCATIONS);

            return $category;
        }, $ids);
    }

    /**
     * Eine Änderung von Rechnungssteller oder Zuordnung darf die zugehörigen Rechnungen
     * nicht aus der Serie fallen lassen.
     */
    private function assertInvoicesStillFit(InvoiceSeries $series): void
    {
        $series->invoices()->get()->each(fn (Invoice $invoice) => SeriesMembership::assertFits($invoice, $series));
    }
}
