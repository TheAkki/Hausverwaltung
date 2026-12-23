<?php

namespace App\Services\Depreciation;

use App\Models\FixedAsset;
use Carbon\CarbonInterface;

/**
 * Abschreibungsplan eines Anlageguts (Konzept.md "#### Abschreibungen (AfA)"): linear und
 * monatsgenau, ohne Datenbankzugriff.
 *
 * Gerechnet wird in Cent über die bis zum Ende eines Jahres vergangenen Monate (der
 * Anschaffungsmonat zählt voll): Der Jahresbetrag ist auf Cent gerundet
 * (Anschaffungskosten / Nutzungsdauer bzw. Anschaffungskosten × Satz), die kumulierte
 * AfA nach n Monaten round(Jahresbetrag × n / 12), höchstens die Anschaffungskosten; ist
 * die Nutzungsdauer erreicht, sind es genau die Anschaffungskosten. Die AfA eines Jahres
 * ist die Differenz zweier solcher Werte – so landet der Rundungsrest im letzten Jahr.
 * Beim Abgang endet die Zählung mit dem Abgangsmonat; bei einer Verschrottung wird der
 * Restbuchwert zusätzlich abgesetzt.
 */
final class DepreciationSchedule
{
    public const MONTHS_PER_YEAR = 12;

    private const CENTS_PER_EURO = 100;

    /** Nenner für einen Prozentsatz je Monat: 100 % × 12 Monate. */
    private const PERCENT_MONTHS = 1200;

    private const PERCENT = 100;

    /**
     * Werte eines Jahres in Euro: Restbuchwert am Jahresanfang, AfA des Jahres,
     * abgesetzter Restbuchwert beim Abgang, Restbuchwert zum Jahresende sowie ob das
     * Anlagegut in diesem Jahr abgeht.
     *
     * @return array{year: int, book_value_start: float, depreciation: float, disposal_write_off: float, book_value_end: float, disposed: bool}
     */
    public function forYear(FixedAsset $asset, int $year): array
    {
        $cost = $this->cents($asset->acquisition_cost);
        $before = $this->depreciatedBy($asset, $cost, $year - 1);
        $after = $this->depreciatedBy($asset, $cost, $year);
        $disposed = $asset->disposal_date !== null && $asset->disposal_date->year === $year;
        $disposedEarlier = $asset->disposal_date !== null && $asset->disposal_date->year < $year;
        $notYetAcquired = $asset->acquisition_date->year > $year;

        $bookValueStart = ($disposedEarlier || $notYetAcquired || $asset->acquisition_date->year === $year) ? 0 : $cost - $before;
        $remaining = $cost - $after;
        $writeOff = $disposed && $asset->disposal_type === FixedAsset::DISPOSAL_SCRAPPING ? $remaining : 0;
        $bookValueEnd = ($disposed || $disposedEarlier || $notYetAcquired) ? 0 : $remaining;

        return [
            'year' => $year,
            'book_value_start' => $this->euros($bookValueStart),
            'depreciation' => $this->euros($disposedEarlier ? 0 : $after - $before),
            'disposal_write_off' => $this->euros($writeOff),
            'book_value_end' => $this->euros($bookValueEnd),
            'disposed' => $disposed,
        ];
    }

    /**
     * Ob das Anlagegut im Jahr in der Steuerübersicht erscheint: Restbuchwert am
     * Jahresanfang, AfA, Anschaffung oder Abgang in diesem Jahr.
     *
     * @param  array{book_value_start: float, depreciation: float, disposal_write_off: float, disposed: bool}  $values  forYear()
     */
    public function isRelevant(FixedAsset $asset, array $values): bool
    {
        return $values['book_value_start'] > 0 || $values['depreciation'] > 0 || $values['disposal_write_off'] > 0
            || $values['disposed'] || $asset->acquisition_date->year === $values['year'];
    }

    /**
     * Vollständiger Plan vom Anschaffungsjahr bis zum Jahr, in dem das Anlagegut
     * abgeschrieben ist oder abgeht.
     *
     * @return list<array{year: int, book_value_start: float, depreciation: float, disposal_write_off: float, book_value_end: float, disposed: bool}>
     */
    public function plan(FixedAsset $asset): array
    {
        $plan = [];
        $year = $asset->acquisition_date->year;
        $lastYear = $this->lastYear($asset);

        for (; $year <= $lastYear; $year++) {
            $plan[] = $this->forYear($asset, $year);
        }

        return $plan;
    }

    /**
     * Letztes Jahr des Plans: das Abgangsjahr oder das Jahr, in dem die kumulierte AfA die
     * Anschaffungskosten erreicht.
     */
    public function lastYear(FixedAsset $asset): int
    {
        $start = $asset->acquisition_date->year;
        $monthsToFull = $this->monthsUntilFullyDepreciated($asset);
        $fullYear = $start + intdiv($asset->acquisition_date->month - 1 + $monthsToFull - 1, self::MONTHS_PER_YEAR);

        return $asset->disposal_date === null ? $fullYear : min($fullYear, max($start, $asset->disposal_date->year));
    }

    /**
     * Kumulierte AfA in Cent bis zum Ende des Jahres.
     */
    private function depreciatedBy(FixedAsset $asset, int $cost, int $year): int
    {
        $months = $this->monthsElapsed($asset->acquisition_date, $asset->disposal_date, $year);
        $annual = $this->annualCents($asset, $cost);

        if ($months === 0 || $annual === 0) {
            return 0;
        }

        if ($months >= $this->monthsUntilFullyDepreciated($asset)) {
            return $cost;
        }

        return min($cost, (int) round($annual * $months / self::MONTHS_PER_YEAR));
    }

    /**
     * Jahresbetrag in Cent: Anschaffungskosten / Nutzungsdauer bzw. × Satz.
     */
    private function annualCents(FixedAsset $asset, int $cost): int
    {
        $useful = $asset->useful_life_years;

        if ($useful !== null && $useful > 0) {
            return (int) round($cost / $useful);
        }

        return (int) round($cost * (float) $asset->depreciation_rate / self::PERCENT);
    }

    /**
     * Monate vom Anschaffungsmonat (einschließlich) bis Dezember des Jahres, höchstens bis
     * zum Abgangsmonat (einschließlich).
     */
    private function monthsElapsed(CarbonInterface $acquisition, ?CarbonInterface $disposal, int $year): int
    {
        $start = $this->monthIndex($acquisition->year, $acquisition->month);
        $end = $this->monthIndex($year, self::MONTHS_PER_YEAR);

        if ($disposal !== null) {
            $end = min($end, $this->monthIndex($disposal->year, $disposal->month));
        }

        return max(0, $end - $start + 1);
    }

    /**
     * Monate, bis die AfA die Anschaffungskosten erreicht (Nutzungsdauer × 12 bzw.
     * aufgerundet 1200 / Satz).
     */
    private function monthsUntilFullyDepreciated(FixedAsset $asset): int
    {
        $useful = $asset->useful_life_years;

        if ($useful !== null && $useful > 0) {
            return $useful * self::MONTHS_PER_YEAR;
        }

        $rate = (float) $asset->depreciation_rate;

        return $rate > 0 ? (int) ceil(self::PERCENT_MONTHS / $rate) : self::MONTHS_PER_YEAR;
    }

    private function monthIndex(int $year, int $month): int
    {
        return $year * self::MONTHS_PER_YEAR + $month - 1;
    }

    private function cents(string|float|int|null $amount): int
    {
        return (int) round((float) $amount * self::CENTS_PER_EURO);
    }

    private function euros(int $cents): float
    {
        return $cents / self::CENTS_PER_EURO;
    }
}
