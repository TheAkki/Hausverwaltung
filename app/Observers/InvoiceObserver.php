<?php

namespace App\Observers;

use App\Exceptions\SettlementNotAllowedException;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Services\GroupOwnership\GroupOwnership;
use App\Services\GroupOwnership\ReferenceIntegrity;

/**
 * Der Rechnungssteller einer Rechnung gehört zur Benutzergruppe der
 * Verwaltungsgruppe, der die Rechnung zugeordnet ist (siehe GroupOwnership), ihr
 * Kundenaccount zu diesem Rechnungssteller (ReferenceIntegrity). Geprüft wird nur, wenn
 * sich Rechnungssteller, Kundenaccount oder Zuordnung ändern – bestehende Rechnungen
 * bleiben sonst bearbeitbar.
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

    public function saving(Invoice $invoice): void
    {
        // Gilt immer, auch beim Backup-Import (GroupOwnership ausgesetzt).
        $this->assertSettlingAllowed($invoice);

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
}
