<?php

namespace App\Services\InvoiceSeries;

use App\Models\Account;

/**
 * Eine Teilzahlung einer einmaligen Rechnung: Datum, Beträge je Kategorie und optional
 * das Konto, von dem bezahlt wurde (ohne Angabe das Defaultkonto).
 */
final class PartialPayment
{
    /**
     * @param  list<CostAllocation>  $allocations
     */
    public function __construct(
        public readonly string $date,
        public readonly array $allocations,
        public readonly ?Account $account = null,
    ) {}
}
