<?php

namespace App\Services\Payments;

use App\Models\Account;

/**
 * Eine zu erfassende Zahlung: Zahlungsdatum, Betrag, optional das Konto (sonst das
 * Defaultkonto) und der Termin (sonst der dem Zahlungsdatum nächstgelegene).
 */
final class PaymentInput
{
    public function __construct(
        public readonly string $date,
        public readonly float $amount,
        public readonly ?Account $account = null,
        public readonly ?string $periodDate = null,
    ) {}
}
