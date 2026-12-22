<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Geometrie eines Treppendiagramms über der Zeit, als SVG auf dem Server gezeichnet:
 * kein JavaScript und keine Diagramm-Bibliothek, damit es auch auf schwachen Geräten
 * schnell erscheint. Ein Wert gilt ab seinem Datum bis zum nächsten (Kontostände
 * ändern sich sprunghaft).
 *
 * Eingabe: Datenpunkte mit 'date' (Y-m-d) und je Reihe einem Wert. Ausgabe: SVG-Pfad je
 * Reihe, Achsenbeschriftung (Zeit und Betrag) und die Lage einzelner Markierungen. Die
 * Farben setzt die Ansicht über CSS-Klassen, damit Themes sie überschreiben können.
 */
final class StepChart
{
    public const WIDTH = 800;

    public const HEIGHT = 320;

    /** Ränder für die Beschriftung: links Beträge, unten Jahre. */
    public const MARGIN_LEFT = 96;

    public const MARGIN_RIGHT = 16;

    public const MARGIN_TOP = 16;

    public const MARGIN_BOTTOM = 32;

    /** Abstand der Beschriftung zur Achse bzw. Linie. */
    public const LABEL_GAP = 8;

    /** Achsenwerte sind runde Beträge und brauchen keine Nachkommastellen. */
    public const AXIS_DECIMALS = 0;

    /** Radius eines markierten Punkts. */
    public const MARKER_RADIUS = 4;

    /** Zielzahl der Betragslinien; die Schrittweite wird auf 1, 2 oder 5 × 10^n gerundet. */
    private const VALUE_TICKS = 5;

    private const NICE_STEPS = [1, 2, 5];

    /** Abstände der Zeitachse in Monaten, der kleinste mit höchstens TIME_TICKS Strichen gilt. */
    private const MONTH_STEPS = [1, 3, 6, 12, 24, 60, 120];

    private const TIME_TICKS = 8;

    private const MONTHS_PER_YEAR = 12;

    private const YEAR_FORMAT = 'Y';

    private const MONTH_FORMAT = 'm/Y';

    /** Nachkommastellen der Koordinaten. */
    private const PRECISION = 1;

    private const BASE = 10;

    /**
     * @param  list<array<string, mixed>>  $points  nach Datum sortiert
     * @param  list<string>  $series  Schlüssel der Werte, je einer ein Pfad
     * @return array{paths: array<string, string>, valueTicks: list<array{y: float, value: float}>, timeTicks: list<array{x: float, label: string}>, scaleY: \Closure(float): float, scaleX: \Closure(string): float, plot: array{left: int, right: int, top: int, bottom: int}}|null
     */
    public static function build(array $points, array $series): ?array
    {
        if ($points === [] || $series === []) {
            return null;
        }

        $first = Carbon::parse($points[0]['date']);
        $last = Carbon::parse(end($points)['date']);
        [$min, $max, $step] = self::valueRange($points, $series);

        $plot = [
            'left' => self::MARGIN_LEFT, 'right' => self::WIDTH - self::MARGIN_RIGHT,
            'top' => self::MARGIN_TOP, 'bottom' => self::HEIGHT - self::MARGIN_BOTTOM,
        ];
        $days = max(1, $first->diffInDays($last));
        $scaleX = fn (string $date): float => round(
            $plot['left'] + ($plot['right'] - $plot['left']) * $first->diffInDays(Carbon::parse($date)) / $days,
            self::PRECISION,
        );
        $scaleY = fn (float $value): float => round(
            $plot['bottom'] - ($plot['bottom'] - $plot['top']) * ($value - $min) / ($max - $min),
            self::PRECISION,
        );

        $paths = [];
        foreach ($series as $key) {
            $paths[$key] = self::stepPath($points, $key, $scaleX, $scaleY);
        }

        return [
            'paths' => $paths,
            'valueTicks' => self::valueTicks($min, $max, $step, $scaleY),
            'timeTicks' => self::timeTicks($first, $last, $scaleX),
            'scaleX' => $scaleX,
            'scaleY' => $scaleY,
            'plot' => $plot,
        ];
    }

    /**
     * Wertebereich mit "schönen" Grenzen; die Null liegt immer im Bereich.
     *
     * @param  list<array<string, mixed>>  $points
     * @param  list<string>  $series
     * @return array{0: float, 1: float, 2: float}
     */
    private static function valueRange(array $points, array $series): array
    {
        $values = [0.0];
        foreach ($points as $point) {
            foreach ($series as $key) {
                $values[] = (float) $point[$key];
            }
        }

        $low = min($values);
        $high = max($values);
        $step = self::niceStep(($high - $low) / self::VALUE_TICKS);

        $min = floor($low / $step) * $step;
        $max = ceil($high / $step) * $step;

        return [$min, $max > $min ? $max : $min + $step, $step];
    }

    private static function niceStep(float $raw): float
    {
        if ($raw <= 0) {
            return 1.0;
        }

        $magnitude = self::BASE ** floor(log10($raw));
        foreach (self::NICE_STEPS as $nice) {
            if ($raw <= $nice * $magnitude) {
                return $nice * $magnitude;
            }
        }

        return self::BASE * $magnitude;
    }

    /**
     * @param  list<array<string, mixed>>  $points
     */
    private static function stepPath(array $points, string $key, \Closure $scaleX, \Closure $scaleY): string
    {
        $path = 'M'.$scaleX($points[0]['date']).' '.$scaleY((float) $points[0][$key]);

        foreach (array_slice($points, 1) as $point) {
            $path .= ' H'.$scaleX($point['date']).' V'.$scaleY((float) $point[$key]);
        }

        return $path;
    }

    /**
     * @return list<array{y: float, value: float}>
     */
    private static function valueTicks(float $min, float $max, float $step, \Closure $scaleY): array
    {
        $ticks = [];
        $count = (int) round(($max - $min) / $step);

        for ($i = 0; $i <= $count; $i++) {
            $value = $min + $i * $step;
            $ticks[] = ['y' => $scaleY($value), 'value' => $value];
        }

        return $ticks;
    }

    /**
     * Striche am Monatsanfang im kleinsten Abstand, bei dem es nicht zu viele werden; ab
     * einem Jahr Abstand nur die Jahreszahl.
     *
     * @return list<array{x: float, label: string}>
     */
    private static function timeTicks(Carbon $first, Carbon $last, \Closure $scaleX): array
    {
        $months = $first->copy()->startOfMonth()->diffInMonths($last->copy()->startOfMonth());
        $step = self::MONTH_STEPS[array_key_last(self::MONTH_STEPS)];
        foreach (self::MONTH_STEPS as $candidate) {
            if ($months / $candidate <= self::TIME_TICKS) {
                $step = $candidate;
                break;
            }
        }

        $format = $step >= self::MONTHS_PER_YEAR ? self::YEAR_FORMAT : self::MONTH_FORMAT;
        $tick = $step >= self::MONTHS_PER_YEAR ? $first->copy()->startOfYear() : $first->copy()->startOfMonth();
        if ($tick->lt($first)) {
            $tick->addMonthsNoOverflow($step >= self::MONTHS_PER_YEAR ? self::MONTHS_PER_YEAR : 1);
        }

        $ticks = [];
        while ($tick->lte($last)) {
            $ticks[] = ['x' => $scaleX($tick->toDateString()), 'label' => $tick->format($format)];
            $tick->addMonthsNoOverflow($step);
        }

        return $ticks;
    }
}
