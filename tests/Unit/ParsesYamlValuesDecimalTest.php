<?php

// KI-generiert

namespace Tests\Unit;

use Database\Seeders\Concerns\ParsesYamlValues;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Beträge in den Seed-Daten: Tausenderpunkte werden erkannt ("22.500,00 €" ist 22500,
 * nicht 22,5), Mehrdeutiges und Unlesbares bricht ab, statt still falsch zu buchen.
 */
class ParsesYamlValuesDecimalTest extends TestCase
{
    private function parse(mixed $value): ?float
    {
        $parser = new class
        {
            use ParsesYamlValues;

            public function decimal(mixed $value): ?float
            {
                return $this->parseDecimal($value);
            }
        };

        return $parser->decimal($value);
    }

    /**
     * @return array<string, array{0: mixed, 1: float}>
     */
    public static function readableAmounts(): array
    {
        return [
            'YAML-Ganzzahl' => [12, 12.0],
            'YAML-Gleitkommazahl' => [108.3, 108.3],
            'negative YAML-Zahl' => [-5, -5.0],
            'ganze Zahl als Text' => ['108', 108.0],
            'Komma' => ['108,30', 108.3],
            'Punkt' => ['108.30', 108.3],
            'Punkt, vierstellig davor' => ['9999.99 €', 9999.99],
            'Komma ohne führende Null' => [',5', 0.5],
            'Euro ohne Leerzeichen' => ['7,00€', 7.0],
            'Euro und Leerraum' => ['  999,99 €  ', 999.99],
            'geschütztes Leerzeichen' => ["12,50\u{00A0}€", 12.5],
            'Vorzeichen minus' => ['-1234,56 €', -1234.56],
            'Vorzeichen plus' => ['+3,5', 3.5],
            'Tausenderpunkt mit Komma' => ['22.500,00€', 22500.0],
            'mehrere Tausenderpunkte mit Komma' => ['1.234.567,8', 1234567.8],
            'mehrere Tausenderpunkte ohne Komma' => ['-1.234.567', -1234567.0],
            'Tausenderpunkt, kurze Nachkommastelle' => ['-1.234,5', -1234.5],
        ];
    }

    // KI-generiert
    #[DataProvider('readableAmounts')]
    public function test_readable_amounts_are_parsed(mixed $value, float $expected): void
    {
        $this->assertSame($expected, $this->parse($value));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function emptyAmounts(): array
    {
        return ['null' => [null], 'leerer Text' => [''], 'nur Leerraum' => ['   '], 'nur Euro' => ['€']];
    }

    // KI-generiert
    #[DataProvider('emptyAmounts')]
    public function test_empty_amounts_yield_null(mixed $value): void
    {
        $this->assertNull($this->parse($value));
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function rejectedAmounts(): array
    {
        return [
            'einzelner Tausenderpunkt' => ['1.500', 'Mehrdeutiger Betrag "1.500"'],
            'einzelner Tausenderpunkt mit Euro' => ['22.500 €', 'Mehrdeutiger Betrag "22.500 €"'],
            'englische Tausendertrenner' => ['1,234.56', 'Ungültiger Betrag "1,234.56"'],
            'falsch gruppiert' => ['12.34,56', 'Ungültiger Betrag "12.34,56"'],
            'zwei Dezimaltrenner' => ['1,2,3', 'Ungültiger Betrag "1,2,3"'],
            'Währungstext' => ['12,50 EUR', 'Ungültiger Betrag "12,50 EUR"'],
            'Leerzeichen in der Zahl' => ['1 500', 'Ungültiger Betrag "1 500"'],
            'Text' => ['abc', 'Ungültiger Betrag "abc"'],
            'nur Vorzeichen' => ['-', 'Ungültiger Betrag "-"'],
            'Exponent' => ['1e3', 'Ungültiger Betrag "1e3"'],
            'Wahrheitswert' => [true, 'gefunden bool'],
            'Liste' => [[1, 2], 'gefunden array'],
        ];
    }

    // KI-generiert
    #[DataProvider('rejectedAmounts')]
    public function test_unreadable_amounts_abort(mixed $value, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);

        $this->parse($value);
    }
}
