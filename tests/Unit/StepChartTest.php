<?php

// KI-generiert

namespace Tests\Unit;

use App\Support\StepChart;
use PHPUnit\Framework\TestCase;

/**
 * Geometrie des Treppendiagramms (StepChart): Pfade, Wertebereich mit "schönen"
 * Achsenwerten samt Null und Zeitachse je nach Zeitspanne.
 */
class StepChartTest extends TestCase
{
    /**
     * @param  list<array{0: string, 1: float}>  $values
     * @return list<array{date: string, v: float}>
     */
    private function points(array $values): array
    {
        return array_map(fn (array $pair) => ['date' => $pair[0], 'v' => $pair[1]], $values);
    }

    public function test_without_points_or_series_there_is_no_chart(): void
    {
        $this->assertNull(StepChart::build([], ['v']));
        $this->assertNull(StepChart::build($this->points([['2026-01-01', 1.0]]), []));
    }

    public function test_the_path_steps_from_point_to_point_inside_the_plot(): void
    {
        $chart = StepChart::build($this->points([['2026-01-01', 0.0], ['2026-07-01', 100.0], ['2026-12-31', 50.0]]), ['v']);

        $plot = $chart['plot'];
        $this->assertSame([StepChart::MARGIN_LEFT, StepChart::WIDTH - StepChart::MARGIN_RIGHT], [$plot['left'], $plot['right']]);
        $this->assertStringStartsWith('M'.$plot['left'].' '.$plot['bottom'], $chart['paths']['v']);
        $this->assertStringEndsWith('H'.$plot['right'].' V'.$chart['scaleY'](50.0), $chart['paths']['v']);
        $this->assertSame(3, substr_count($chart['paths']['v'], 'V') + 1);
        $this->assertSame((float) $plot['top'], $chart['scaleY'](100.0));
    }

    public function test_value_ticks_are_nice_numbers_and_include_zero(): void
    {
        $chart = StepChart::build($this->points([['2026-01-01', 10000.0], ['2026-06-01', 849874.89]]), ['v']);

        $values = array_column($chart['valueTicks'], 'value');
        $this->assertSame(0.0, $values[0]);
        $this->assertSame(1000000.0, end($values));
        $this->assertSame(200000.0, $values[1] - $values[0]);
    }

    public function test_a_step_above_five_rounds_up_to_the_next_power_of_ten(): void
    {
        // 300 / 5 Linien = 60 → nächste "schöne" Schrittweite 100.
        $chart = StepChart::build($this->points([['2026-01-01', 0.0], ['2026-02-01', 300.0]]), ['v']);

        $this->assertSame([0.0, 100.0, 200.0, 300.0], array_column($chart['valueTicks'], 'value'));
    }

    public function test_negative_values_and_a_flat_line_get_a_range(): void
    {
        $negative = StepChart::build($this->points([['2026-01-01', -30.0], ['2026-02-01', 70.0]]), ['v']);
        $values = array_column($negative['valueTicks'], 'value');
        $this->assertSame([-40.0, 80.0], [$values[0], end($values)]);

        $flat = StepChart::build($this->points([['2026-01-01', 0.0], ['2026-02-01', 0.0]]), ['v']);
        $this->assertSame([0.0, 1.0], array_column($flat['valueTicks'], 'value'));
    }

    public function test_a_single_day_does_not_divide_by_zero(): void
    {
        $chart = StepChart::build($this->points([['2026-03-01', 5.0]]), ['v']);

        $this->assertSame('M'.StepChart::MARGIN_LEFT.' '.$chart['scaleY'](5.0), $chart['paths']['v']);
        $this->assertSame([['x' => (float) StepChart::MARGIN_LEFT, 'label' => '03/2026']], $chart['timeTicks']);

        $midMonth = StepChart::build($this->points([['2026-03-10', 5.0]]), ['v']);
        $this->assertSame([], $midMonth['timeTicks']);
    }

    public function test_long_spans_label_years_and_short_spans_months(): void
    {
        $long = StepChart::build($this->points([['2021-06-01', 1.0], ['2026-12-22', 2.0]]), ['v']);
        $this->assertSame(['2022', '2023', '2024', '2025', '2026'], array_column($long['timeTicks'], 'label'));

        $short = StepChart::build($this->points([['2026-01-15', 1.0], ['2026-05-20', 2.0]]), ['v']);
        $this->assertSame(['02/2026', '03/2026', '04/2026', '05/2026'], array_column($short['timeTicks'], 'label'));

        $quarters = StepChart::build($this->points([['2025-01-01', 1.0], ['2026-06-30', 2.0]]), ['v']);
        $this->assertSame(['01/2025', '04/2025', '07/2025', '10/2025', '01/2026', '04/2026'], array_column($quarters['timeTicks'], 'label'));

        $decades = StepChart::build($this->points([['1990-01-01', 1.0], ['2026-01-01', 2.0]]), ['v']);
        $this->assertSame(['1990', '1995', '2000', '2005', '2010', '2015', '2020', '2025'], array_column($decades['timeTicks'], 'label'));

        $century = StepChart::build($this->points([['1900-01-01', 1.0], ['2026-01-01', 2.0]]), ['v']);
        $this->assertSame('1900', $century['timeTicks'][0]['label']);
        $this->assertCount(13, $century['timeTicks']);
    }
}
