<?php

namespace App\Services\Accounts;

use App\Models\Account;
use App\Models\ManagementGroup;
use App\Support\StepChart;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Zeitlicher Kreditverlauf (Konzept.md "##### Kreditverlauf") für ein Kreditkonto oder
 * alle Kredite einer Verwaltungsgruppe zusammen. Gemeinsame Grundlage für Weboberfläche
 * und API, gerechnet aus dem Kontoverlauf (AccountLedger).
 *
 * - Die Schuld ist der negative Kontostand (ein Kredit steht im Minus).
 * - "Ohne Tilgungen" ist die Schuld, die ohne jede Tilgung bestünde: Schuld plus alle
 *   bis dahin gutgeschriebenen Tilgungsanteile und externen Sondertilgungen.
 * - Der Höchststand ist der größte Wert ohne Tilgungen, also alles, was je
 *   aufgenommen wurde; maßgeblich ist der erste Tag, an dem er erreicht ist. Ohne
 *   positive Schuld gibt es keinen.
 * - Je Tag mit Buchungen gibt es einen Punkt (Stand am Tagesende). Liegt heute nach der
 *   letzten Buchung, reicht der Verlauf mit dem letzten Stand bis heute.
 */
final class LoanHistory
{
    /** Buchungsarten, die eine Tilgung sind (mindern die Schuld ohne Auszahlung). */
    public const REPAYMENT_TYPES = [AccountLedger::TYPE_LOAN_REPAYMENT, AccountLedger::TYPE_EXTERNAL_REPAYMENT];

    /** Reihen des Diagramms: Restschuld und Schuld ohne Tilgungen. */
    public const SERIES_DEBT = 'debt';

    public const SERIES_GROSS = 'gross';

    /** Nachkommastellen der Beträge. */
    private const PRECISION = 2;

    public function __construct(private readonly AccountLedger $ledger = new AccountLedger) {}

    /**
     * @return array{points: list<array{date: string, debt: float, gross: float}>, peak: array{date: string, amount: float}|null, current: float, repaid: float, external: float}
     */
    public function forAccount(Account $account): array
    {
        return $this->forAccounts(collect([$account]));
    }

    /**
     * Alle Kredite der Verwaltungsgruppe zusammen (leer ohne Kreditkonto).
     *
     * @return array{points: list<array{date: string, debt: float, gross: float}>, peak: array{date: string, amount: float}|null, current: float, repaid: float, external: float}
     */
    public function forManagementGroup(ManagementGroup $managementGroup): array
    {
        return $this->forAccounts(self::loanAccounts($managementGroup));
    }

    /**
     * Geometrie des Diagramms (null ohne Datenpunkte); die Linie ohne Tilgungen liegt
     * unter der Restschuld, damit diese sichtbar bleibt, wo beide gleich sind.
     *
     * @param  array{points: list<array{date: string, debt: float, gross: float}>}  $history
     * @return array<string, mixed>|null
     */
    public static function chart(array $history): ?array
    {
        return StepChart::build($history['points'], [self::SERIES_GROSS, self::SERIES_DEBT]);
    }

    /**
     * @return Collection<int, Account>
     */
    public static function loanAccounts(ManagementGroup $managementGroup): Collection
    {
        return $managementGroup->accounts()->where(Account::FIELD_TYPE, Account::TYPE_LOAN)->orderBy('id')->get();
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @return array{points: list<array{date: string, debt: float, gross: float}>, peak: array{date: string, amount: float}|null, current: float, repaid: float, external: float}
     */
    public function forAccounts(Collection $accounts): array
    {
        $ledgers = $accounts->isEmpty() ? [] : $this->ledger->forAccounts($accounts);
        $byDate = $this->entriesByDate($ledgers);

        $balances = array_map(fn (array $ledger) => $ledger['base'], $ledgers);
        $repaid = 0.0;
        $external = 0.0;
        $points = [];

        foreach ($byDate as $date => $entries) {
            foreach ($entries as [$accountId, $entry]) {
                $balances[$accountId] = $entry['balance'];
                if (in_array($entry['type'], self::REPAYMENT_TYPES, true)) {
                    $repaid += $entry['amount'];
                    if ($entry['type'] === AccountLedger::TYPE_EXTERNAL_REPAYMENT) {
                        $external += $entry['amount'];
                    }
                }
            }
            $points[] = $this->point($date, -array_sum($balances), $repaid);
        }

        $points = $this->extendToToday($points);

        return [
            'points' => $points,
            'peak' => $this->peak($points),
            'current' => $points === [] ? 0.0 : end($points)['debt'],
            'repaid' => round($repaid, self::PRECISION),
            'external' => round($external, self::PRECISION),
        ];
    }

    /**
     * Buchungen aller Konten nach Datum, je Datum in der Reihenfolge der Kontoverläufe.
     *
     * @param  array<int, array{base: float, entries: list<array<string, mixed>>}>  $ledgers
     * @return array<string, list<array{0: int, 1: array<string, mixed>}>>
     */
    private function entriesByDate(array $ledgers): array
    {
        $byDate = [];

        foreach ($ledgers as $accountId => $ledger) {
            foreach ($ledger['entries'] as $entry) {
                $byDate[$entry['date']][] = [$accountId, $entry];
            }
        }

        ksort($byDate);

        return $byDate;
    }

    /**
     * @return array{date: string, debt: float, gross: float}
     */
    private function point(string $date, float $debt, float $repaid): array
    {
        return [
            'date' => $date,
            'debt' => round($debt, self::PRECISION),
            'gross' => round($debt + $repaid, self::PRECISION),
        ];
    }

    /**
     * @param  list<array{date: string, debt: float, gross: float}>  $points
     * @return list<array{date: string, debt: float, gross: float}>
     */
    private function extendToToday(array $points): array
    {
        $today = Carbon::today()->toDateString();

        if ($points !== [] && end($points)['date'] < $today) {
            $points[] = [...end($points), 'date' => $today];
        }

        return $points;
    }

    /**
     * @param  list<array{date: string, debt: float, gross: float}>  $points
     * @return array{date: string, amount: float}|null
     */
    private function peak(array $points): ?array
    {
        $peak = null;

        foreach ($points as $point) {
            if ($peak === null || $point['gross'] > $peak['amount']) {
                $peak = ['date' => $point['date'], 'amount' => $point['gross']];
            }
        }

        // Ohne je aufgenommene Schuld gibt es keinen Höchststand.
        return $peak !== null && $peak['amount'] > 0 ? $peak : null;
    }
}
