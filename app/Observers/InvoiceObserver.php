<?php

namespace App\Observers;

use App\Exceptions\SettlementNotAllowedException;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\InvoiceSeries;
use App\Services\Accounts\LoanAccounts;
use App\Services\GroupOwnership\GroupOwnership;
use App\Services\GroupOwnership\ReferenceIntegrity;
use App\Services\InvoiceSeries\SeriesForecast;
use App\Services\InvoiceSeries\SeriesMembership;
use Illuminate\Validation\ValidationException;

/**
 * Der Rechnungssteller einer Rechnung gehört zur Benutzergruppe der
 * Verwaltungsgruppe, der die Rechnung zugeordnet ist (siehe GroupOwnership), ihr
 * Kundenaccount zu diesem Rechnungssteller (ReferenceIntegrity). Geprüft wird nur, wenn
 * sich Rechnungssteller, Kundenaccount oder Zuordnung ändern – bestehende Rechnungen
 * bleiben sonst bearbeitbar.
 *
 * Ein Darlehenskonto der Rechnung prüft LoanAccounts.
 *
 * Gehört die Rechnung zu einer Serie (Konzept.md "#### Serie"), muss sie zu ihr passen
 * (SeriesMembership); ändert sich etwas, das die Erfüllung oder die Prognose der Serie
 * betrifft, wird deren Prognose neu berechnet.
 */
class InvoiceObserver
{
    /**
     * Ohne ausdrückliche Angabe wird der Schalter "Wird über die
     * Betriebskostenabrechnung verrechnet" nach der Zuordnung vorbelegt – für Web,
     * API, Seeder und ältere Backups gleich (Invoice::settlesViaBillingByDefault()).
     */
    /**
     * "Wird über die Betriebskostenabrechnung verrechnet" nur an einem Mietvertrag.
     *
     * @throws SettlementNotAllowedException
     */
    private function assertSettlingAllowed(Invoice $invoice): void
    {
        if ($invoice->settled_via_billing && ! Invoice::allowsSettlingViaBilling($invoice->costable_type)) {
            throw new SettlementNotAllowedException(Invoice::FIELD_SETTLED_VIA_BILLING, __(
                'Nur eine Rechnung an einem Mietvertrag kann über die Betriebskostenabrechnung verrechnet werden.'
            ));
        }
    }

    public function creating(Invoice $invoice): void
    {
        if (! array_key_exists(Invoice::FIELD_SETTLED_VIA_BILLING, $invoice->getAttributes())) {
            $invoice->setAttribute(Invoice::FIELD_SETTLED_VIA_BILLING, Invoice::settlesViaBillingByDefault($invoice->costable_type));
        }
    }

    /** Attribute, deren Änderung die Prognose der Serie beeinflusst. */
    private const FORECAST_ATTRIBUTES = [InvoiceSeries::FIELD_SERIES, 'amount', 'effective_amount'];

    public function saving(Invoice $invoice): void
    {
        // Gilt immer, auch beim Backup-Import (GroupOwnership ausgesetzt).
        $this->assertSettlingAllowed($invoice);
        $this->assertFitsSeries($invoice);
        LoanAccounts::assertInvoiceAllowed($invoice);

        if (GroupOwnership::isSuspended()) {
            return;
        }

        if ($invoice->isDirty(['invoice_issuer_id', 'invoice_issuer_account_id'])) {
            ReferenceIntegrity::assertIssuerAccountBelongsTo($invoice->invoice_issuer_account_id, $invoice->invoice_issuer_id);
        }

        if (! $invoice->isDirty(['invoice_issuer_id', 'costable_type', 'costable_id'])) {
            return;
        }

        $managementGroup = GroupOwnership::managementGroupOf($invoice->costable_type, $invoice->costable_id);
        $issuer = InvoiceIssuer::find($invoice->invoice_issuer_id);

        if ($managementGroup !== null && $issuer !== null) {
            GroupOwnership::assertIssuerFits($issuer, $managementGroup);
        }
    }

    public function saved(Invoice $invoice): void
    {
        if (! $invoice->wasChanged(self::FORECAST_ATTRIBUTES) && ! $invoice->wasRecentlyCreated) {
            return;
        }

        $forecast = app(SeriesForecast::class);
        $previous = $invoice->getPrevious()[InvoiceSeries::FIELD_SERIES] ?? null;

        if ($previous !== null && (int) $previous !== (int) $invoice->invoice_series_id) {
            $forecast->refreshById((int) $previous);
        }

        $forecast->refreshById($invoice->invoice_series_id);
    }

    public function deleted(Invoice $invoice): void
    {
        app(SeriesForecast::class)->refreshById($invoice->invoice_series_id);
    }

    private function assertFitsSeries(Invoice $invoice): void
    {
        if ($invoice->invoice_series_id === null || ! $invoice->isDirty(SeriesMembership::RELEVANT_ATTRIBUTES)) {
            return;
        }

        $series = InvoiceSeries::find($invoice->invoice_series_id);

        if ($series === null) {
            throw ValidationException::withMessages([SeriesMembership::FIELD => __('Die Serie gibt es nicht.')]);
        }

        SeriesMembership::assertFits($invoice, $series);
    }
}
