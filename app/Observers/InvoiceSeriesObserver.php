<?php

namespace App\Observers;

use App\Models\InvoiceIssuer;
use App\Models\InvoiceSeries;
use App\Services\GroupOwnership\GroupOwnership;
use App\Services\GroupOwnership\ReferenceIntegrity;

/**
 * Wie bei einer Rechnung (InvoiceObserver): Der Rechnungssteller einer Serie gehört zur
 * Benutzergruppe ihrer Verwaltungsgruppe, ihr Kundenaccount zu diesem
 * Rechnungssteller – auch für Schreibwege außerhalb von SeriesRecorder.
 */
class InvoiceSeriesObserver
{
    public function saving(InvoiceSeries $series): void
    {
        if (GroupOwnership::isSuspended()) {
            return;
        }

        if ($series->isDirty(['invoice_issuer_id', 'invoice_issuer_account_id'])) {
            ReferenceIntegrity::assertIssuerAccountBelongsTo($series->invoice_issuer_account_id, $series->invoice_issuer_id);
        }

        if (! $series->isDirty(['invoice_issuer_id', 'costable_type', 'costable_id'])) {
            return;
        }

        $managementGroup = GroupOwnership::managementGroupOf($series->costable_type, $series->costable_id);
        $issuer = InvoiceIssuer::find($series->invoice_issuer_id);

        if ($managementGroup !== null && $issuer !== null) {
            GroupOwnership::assertIssuerFits($issuer, $managementGroup);
        }
    }
}
