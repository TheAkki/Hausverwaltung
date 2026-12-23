<?php

namespace App\Services;

/**
 * Saldo der Betriebskostenabrechnung eines Mietvertrags (Konzept.md "##### Saldo") –
 * eine Rechnung für Abrechnung (BillingStatementController), Statistik
 * (BillingStatistics) und Template:
 *
 * - Ergebnis = umgelegte Betriebskosten − Soll-Vorauszahlungen der Mietintervalle
 *   − gebuchte Sondervorauszahlungen. Positiv ist eine Nachzahlung, negativ eine
 *   Rückerstattung.
 * - Noch offen = Ergebnis − bereits gebuchte Forderungen desselben Abrechnungsintervalls.
 *   Wird eine Abrechnung nach einer schon bezahlten Forderung korrigiert (z. B. weil sich
 *   Ausgaben geändert haben), bleibt so nur die Differenz zu zahlen bzw. zu erstatten.
 *
 * Erwartet einen Eintrag von BillingStatementLeaseResolver::forInterval() (oder
 * BillingCostAllocationService::vacancyLeaseEntries()).
 */
final class BillingBalance
{
    /**
     * @param  array<string, mixed>  $entry
     */
    public static function result(float $allocatedTotal, array $entry): float
    {
        return round(
            $allocatedTotal - (float) ($entry['totalUtilityAdvance'] ?? 0.0) - (float) ($entry['totalSpecialAdvance'] ?? 0.0),
            MONEY_DECIMALS,
        );
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    public static function outstanding(float $result, array $entry): float
    {
        return round($result - (float) ($entry['totalSettledClaims'] ?? 0.0), MONEY_DECIMALS);
    }
}
