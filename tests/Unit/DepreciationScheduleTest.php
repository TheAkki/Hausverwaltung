<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\FixedAsset;
use App\Services\Depreciation\DepreciationSchedule;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Abschreibungsplan (Konzept.md "#### Abschreibungen (AfA)"): linear, monatsgenau, in
 * Cent gerechnet; Nutzungsdauer oder AfA-Satz; Abgang durch Verkauf oder Verschrottung.
 */
class DepreciationScheduleTest extends TestCase
{
    private DepreciationSchedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schedule = new DepreciationSchedule;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function asset(array $attributes = []): FixedAsset
    {
        return new FixedAsset([
            'type' => FixedAsset::TYPE_MOVABLE,
            'description' => 'Gegenstand',
            'acquisition_date' => '2026-01-15',
            'acquisition_cost' => 1000,
            'useful_life_years' => 10,
            ...$attributes,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $plan
     * @return array<int, float>
     */
    private function depreciationByYear(array $plan): array
    {
        return array_column($plan, 'depreciation', 'year');
    }

    /**
     * @param  list<array<string, mixed>>  $plan
     */
    private function totalWrittenOff(array $plan): float
    {
        return round(array_sum(array_column($plan, 'depreciation')) + array_sum(array_column($plan, 'disposal_write_off')), 2);
    }

    // KI-generiert
    public function test_an_acquisition_in_january_is_written_off_evenly_over_the_useful_life(): void
    {
        $plan = $this->schedule->plan($this->asset());

        $this->assertCount(10, $plan);
        $this->assertSame(array_fill(2026, 10, 100.0), $this->depreciationByYear($plan));
        $this->assertSame(1000.0, $this->totalWrittenOff($plan));
        $this->assertSame(0.0, end($plan)['book_value_end']);
    }

    // KI-generiert
    public function test_the_acquisition_month_counts_in_full_and_the_rest_runs_into_one_more_year(): void
    {
        $plan = $this->schedule->plan($this->asset(['acquisition_date' => '2026-07-31', 'useful_life_years' => 3]));

        $this->assertSame([2026 => 166.67, 2027 => 333.33, 2028 => 333.33, 2029 => 166.67], $this->depreciationByYear($plan));
        $this->assertSame(1000.0, $this->totalWrittenOff($plan));
    }

    // KI-generiert
    public function test_an_acquisition_in_december_counts_one_month_in_the_first_year(): void
    {
        $plan = $this->schedule->plan($this->asset(['acquisition_date' => '2026-12-01', 'acquisition_cost' => 1200, 'useful_life_years' => 1]));

        $this->assertSame([2026 => 100.0, 2027 => 1100.0], $this->depreciationByYear($plan));
    }

    // KI-generiert
    public function test_the_cent_rounding_remainder_lands_in_the_last_year(): void
    {
        $plan = $this->schedule->plan($this->asset(['acquisition_cost' => 100, 'useful_life_years' => 3]));

        $this->assertSame([2026 => 33.33, 2027 => 33.33, 2028 => 33.34], $this->depreciationByYear($plan));
        $this->assertSame(100.0, $this->totalWrittenOff($plan));
    }

    // KI-generiert
    public function test_the_book_values_chain_from_year_to_year(): void
    {
        $plan = $this->schedule->plan($this->asset(['acquisition_date' => '2026-04-10', 'useful_life_years' => 4]));

        $this->assertSame(0.0, $plan[0]['book_value_start'], 'Im Anschaffungsjahr gibt es keinen Restbuchwert zum 1.1.');

        foreach (array_slice($plan, 1, null, true) as $index => $row) {
            $this->assertSame($plan[$index - 1]['book_value_end'], $row['book_value_start']);
            $this->assertSame(round($row['book_value_start'] - $row['depreciation'], 2), $row['book_value_end']);
        }
    }

    /**
     * @return array<string, array{0: float, 1: string, 2: int}>
     */
    public static function buildingRates(): array
    {
        return [
            '2 % über 50 Jahre' => [2.0, '2026-03-01', 2076],
            '2,5 % über 40 Jahre' => [2.5, '2026-01-01', 2065],
            '3 % über 33⅓ Jahre' => [3.0, '2026-01-01', 2059],
        ];
    }

    // KI-generiert
    #[DataProvider('buildingRates')]
    public function test_a_building_is_written_off_by_its_rate_until_fully_depreciated(float $rate, string $acquired, int $lastYear): void
    {
        $asset = $this->asset([
            'type' => FixedAsset::TYPE_BUILDING, 'acquisition_date' => $acquired, 'acquisition_cost' => 300000,
            'useful_life_years' => null, 'depreciation_rate' => $rate,
        ]);
        $plan = $this->schedule->plan($asset);

        $this->assertSame($lastYear, end($plan)['year']);
        $this->assertSame(300000.0, $this->totalWrittenOff($plan));
        $this->assertSame(round(300000 * $rate / 100, 2), $plan[1]['depreciation'], 'Ein volles Jahr ist Anschaffungskosten × Satz.');
    }

    // KI-generiert
    public function test_a_building_acquired_in_march_depreciates_ten_twelfths_in_the_first_year(): void
    {
        $asset = $this->asset(['acquisition_date' => '2026-03-20', 'acquisition_cost' => 300000, 'useful_life_years' => null, 'depreciation_rate' => 2]);

        $this->assertSame(5000.0, $this->schedule->forYear($asset, 2026)['depreciation']);
        $this->assertSame(6000.0, $this->schedule->forYear($asset, 2027)['depreciation']);
        $this->assertSame(1000.0, $this->schedule->forYear($asset, 2076)['depreciation']);
    }

    // KI-generiert
    public function test_a_sale_stops_the_depreciation_after_the_disposal_month_without_deducting_the_rest(): void
    {
        $asset = $this->asset(['useful_life_years' => 10, 'acquisition_cost' => 1200, 'disposal_date' => '2028-03-10', 'disposal_type' => FixedAsset::DISPOSAL_SALE]);
        $plan = $this->schedule->plan($asset);
        $year = $this->schedule->forYear($asset, 2028);

        $this->assertSame(2028, end($plan)['year'], 'Der Plan endet im Abgangsjahr.');
        $this->assertSame(30.0, $year['depreciation'], 'Januar bis März: 3 × 10 €.');
        $this->assertSame(0.0, $year['disposal_write_off']);
        $this->assertSame(0.0, $year['book_value_end']);
        $this->assertTrue($year['disposed']);
        $this->assertSame(0.0, $this->schedule->forYear($asset, 2029)['depreciation']);
    }

    // KI-generiert
    public function test_scrapping_deducts_the_remaining_book_value_in_the_disposal_year(): void
    {
        $asset = $this->asset(['useful_life_years' => 10, 'acquisition_cost' => 1200, 'disposal_date' => '2028-03-10', 'disposal_type' => FixedAsset::DISPOSAL_SCRAPPING]);
        $year = $this->schedule->forYear($asset, 2028);

        $this->assertSame(960.0, $year['book_value_start']);
        $this->assertSame(30.0, $year['depreciation']);
        $this->assertSame(930.0, $year['disposal_write_off']);
        $this->assertSame(1200.0, $this->totalWrittenOff($this->schedule->plan($asset)));
    }

    // KI-generiert
    public function test_a_disposal_in_the_acquisition_month_depreciates_that_one_month(): void
    {
        $asset = $this->asset(['acquisition_cost' => 1200, 'acquisition_date' => '2026-05-02', 'disposal_date' => '2026-05-30', 'disposal_type' => FixedAsset::DISPOSAL_SALE]);
        $plan = $this->schedule->plan($asset);

        $this->assertCount(1, $plan);
        $this->assertSame(10.0, $plan[0]['depreciation']);
    }

    // KI-generiert
    public function test_years_before_the_acquisition_and_after_the_end_are_empty_and_not_relevant(): void
    {
        $asset = $this->asset(['useful_life_years' => 2]);

        foreach ([2025, 2028] as $year) {
            $values = $this->schedule->forYear($asset, $year);
            $this->assertSame(0.0, $values['depreciation'] + $values['book_value_start'] + $values['book_value_end'], "Jahr {$year}");
            $this->assertFalse($this->schedule->isRelevant($asset, $values), "Jahr {$year}");
        }

        $this->assertTrue($this->schedule->isRelevant($asset, $this->schedule->forYear($asset, 2027)));
    }

    // KI-generiert
    public function test_a_year_after_the_disposal_is_not_relevant_but_the_disposal_year_is(): void
    {
        $asset = $this->asset(['disposal_date' => '2027-06-01', 'disposal_type' => FixedAsset::DISPOSAL_SALE]);

        $this->assertTrue($this->schedule->isRelevant($asset, $this->schedule->forYear($asset, 2027)));
        $this->assertFalse($this->schedule->isRelevant($asset, $this->schedule->forYear($asset, 2028)));
        $this->assertSame(0.0, $this->schedule->forYear($asset, 2028)['book_value_start']);
    }

    // KI-generiert
    public function test_the_book_value_never_becomes_negative(): void
    {
        $asset = $this->asset(['acquisition_cost' => 0.01, 'useful_life_years' => null, 'depreciation_rate' => 100]);

        foreach ($this->schedule->plan($asset) as $row) {
            $this->assertGreaterThanOrEqual(0.0, $row['book_value_end']);
        }

        $this->assertSame(0.01, $this->totalWrittenOff($this->schedule->plan($asset)));
    }

    // KI-generiert
    public function test_an_asset_without_useful_life_or_rate_depreciates_nothing(): void
    {
        $asset = $this->asset(['useful_life_years' => null, 'depreciation_rate' => null]);

        $this->assertSame(0.0, $this->totalWrittenOff($this->schedule->plan($asset)));
        $this->assertSame(2026, $this->schedule->lastYear($asset));
    }

    // KI-generiert
    public function test_the_low_value_hint_applies_only_to_movable_assets_up_to_the_threshold(): void
    {
        config(['depreciation.low_value_threshold' => 800]);

        $this->assertTrue($this->asset(['acquisition_cost' => 800])->isLowValue());
        $this->assertFalse($this->asset(['acquisition_cost' => 800.01])->isLowValue());
        $this->assertFalse($this->asset(['acquisition_cost' => 500, 'type' => FixedAsset::TYPE_BUILDING])->isLowValue());
    }

    // KI-generiert
    public function test_labels_name_type_and_disposal(): void
    {
        $asset = $this->asset(['type' => FixedAsset::TYPE_BUILDING, 'disposal_type' => FixedAsset::DISPOSAL_SCRAPPING]);

        $this->assertSame('Gebäude', $asset->typeLabel());
        $this->assertSame('Verschrottung', $asset->disposalTypeLabel());
        $this->assertNull($this->asset()->disposalTypeLabel());
    }
}
