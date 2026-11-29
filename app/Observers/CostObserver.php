<?php

namespace App\Observers;

use App\Models\Cost;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Services\GroupOwnership\GroupOwnership;
use App\Services\GroupOwnership\ReferenceIntegrity;
use App\Services\InvoiceSeries\SeriesForecast;

/**
 * Kategorie und Rechnungssteller einer Kostenzeile gehören zur Benutzergruppe der
 * Verwaltungsgruppe, auf die sie gebucht ist (siehe GroupOwnership), ihr
 * Abrechnungsintervall zu dieser Verwaltungsgruppe (ReferenceIntegrity). Geprüft wird
 * nur, wenn sich Kategorie, Zuordnung, Rechnung oder Abrechnungsintervall ändern.
 *
 * Gehört die Rechnung der Zeile zu einer Serie, entscheidet die erste Kostenzeile über
 * den erfüllten Termin (Konzept.md "#### Serie") – ändert sie sich, wird die Prognose
 * der Serie neu berechnet.
 */
class CostObserver
{
    /** Formularfeld, an dem ein unpassender Rechnungssteller gemeldet wird. */
    public const FIELD_COSTABLE = 'costable_id';

    public function saving(Cost $cost): void
    {
        if (GroupOwnership::isSuspended() || ! $cost->isDirty(['cost_category_id', 'costable_type', 'costable_id', 'invoice_id', 'billing_interval_id'])) {
            return;
        }

        $managementGroup = GroupOwnership::managementGroupOf($cost->costable_type, $cost->costable_id);

        if ($managementGroup === null) {
            return;
        }

        ReferenceIntegrity::assertIntervalBelongsTo($cost->billing_interval_id, $managementGroup);

        $category = CostCategory::find($cost->cost_category_id);
        if ($category !== null) {
            GroupOwnership::assertCategoryFits($category, $managementGroup);
        }

        $issuer = $cost->invoice_id === null ? null : Invoice::find($cost->invoice_id)?->invoiceIssuer;
        if ($issuer !== null) {
            GroupOwnership::assertIssuerFits($issuer, $managementGroup, self::FIELD_COSTABLE);
        }
    }

    /** Attribute einer Kostenzeile, die den erfüllten Termin einer Serie bestimmen. */
    private const SERIES_ATTRIBUTES = ['invoice_id', 'billing_interval_id', 'period_date'];

    public function saved(Cost $cost): void
    {
        if ($cost->wasRecentlyCreated || $cost->wasChanged(self::SERIES_ATTRIBUTES)) {
            $this->refreshSeriesOf($cost->invoice_id);

            $previous = $cost->getPrevious()['invoice_id'] ?? null;
            if ($previous !== null && (int) $previous !== (int) $cost->invoice_id) {
                $this->refreshSeriesOf((int) $previous);
            }
        }
    }

    public function deleted(Cost $cost): void
    {
        $this->refreshSeriesOf($cost->invoice_id);
    }

    /**
     * Prognose der Serie der Rechnung neu berechnen – nicht für die Prognosezeilen
     * selbst (die haben keine Rechnung) und nicht während einer Neuberechnung.
     */
    private function refreshSeriesOf(?int $invoiceId): void
    {
        if ($invoiceId === null || SeriesForecast::isRunning()) {
            return;
        }

        $seriesId = Invoice::whereKey($invoiceId)->value('invoice_series_id');

        if ($seriesId !== null) {
            app(SeriesForecast::class)->refreshById((int) $seriesId);
        }
    }
}
