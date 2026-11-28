<?php

namespace App\Services\InvoiceSeries;

use App\Models\Invoice;
use App\Models\InvoiceSeries;
use App\Services\GroupOwnership\GroupOwnership;
use Illuminate\Validation\ValidationException;

/**
 * "Gehört zu Serie" (Konzept.md "#### Serie"): Nur eine einmalige Rechnung mit
 * Zuordnung kann zu einer Serie gehören, und zwar zu einer Serie desselben
 * Rechnungsstellers in derselben Verwaltungsgruppe. Der Kundenaccount darf abweichen.
 * Gilt für Web, REST-API, Seeder und Backup (InvoiceObserver).
 */
final class SeriesMembership
{
    public const FIELD = InvoiceSeries::FIELD_SERIES;

    /** Attribute einer Rechnung, deren Änderung die Zugehörigkeit erneut prüft. */
    public const RELEVANT_ATTRIBUTES = [
        InvoiceSeries::FIELD_SERIES, 'invoice_issuer_id', 'periodicity', 'costable_type', 'costable_id',
    ];

    /**
     * @throws ValidationException wenn die Rechnung nicht zur Serie passt
     */
    public static function assertFits(Invoice $invoice, InvoiceSeries $series): void
    {
        if ($invoice->periodicity !== Invoice::PERIODICITY_ONCE) {
            self::fail(__('Nur eine einmalige Rechnung kann zu einer Serie gehören.'));
        }

        if ((int) $invoice->invoice_issuer_id !== (int) $series->invoice_issuer_id) {
            self::fail(__('Die Rechnung muss denselben Rechnungssteller haben wie die Serie „:series“.', ['series' => $series->label()]));
        }

        $invoiceGroup = GroupOwnership::managementGroupOf($invoice->costable_type, $invoice->costable_id);
        $seriesGroup = GroupOwnership::managementGroupOf($series->costable_type, $series->costable_id);

        if ($invoiceGroup === null || $seriesGroup === null || ! $invoiceGroup->is($seriesGroup)) {
            self::fail(__('Die Rechnung muss zur selben Verwaltungsgruppe gehören wie die Serie „:series“.', ['series' => $series->label()]));
        }
    }

    /**
     * @throws ValidationException
     */
    private static function fail(string $message): never
    {
        throw ValidationException::withMessages([self::FIELD => $message]);
    }
}
