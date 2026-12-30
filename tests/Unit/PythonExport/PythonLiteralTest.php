<?php

// KI-generiert

namespace Tests\Unit\PythonExport;

use App\Services\PythonExport\PythonCode;
use App\Services\PythonExport\PythonLiteral;
use App\Services\PythonExport\PythonTuple;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PythonLiteralTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function values(): array
    {
        return [
            'None' => [null, 'None'],
            'True' => [true, 'True'],
            'False' => [false, 'False'],
            'Ganzzahl' => [-7, '-7'],
            'Kommazahl' => [2.5, '2.5'],
            'Kommazahl ohne Nachkommastellen' => [3.0, '3.0'],
            'große Zahl' => [1.0E+25, '1.0E+25'],
            'Text' => ['Weg 1', "'Weg 1'"],
            'Anführungszeichen und Backslash' => ["O'Brien \\ x", "'O\\'Brien \\\\ x'"],
            'Zeilenumbrüche und Tab' => ["a\nb\r\tc", "'a\\nb\\r\\tc'"],
            'Steuerzeichen' => ["a\x00b\x7F", "'a\\x00b\\x7f'"],
            'Umlaute bleiben' => ['Größe', "'Größe'"],
            'Code' => [new PythonCode('rs1'), 'rs1'],
            'Liste' => [[1, 'a'], "[1, 'a']"],
            'leere Liste' => [[], '[]'],
            'Wörterbuch' => [['a' => 1, 'b' => null], "{'a': 1, 'b': None}"],
            'Tupel' => [new PythonTuple(['2026-01-01', 2.0]), "('2026-01-01', 2.0)"],
            'Tupel mit einem Eintrag' => [new PythonTuple(['x']), "('x',)"],
            'Datum' => [CarbonImmutable::parse('2026-03-04 12:00:00'), "'2026-03-04'"],
        ];
    }

    #[DataProvider('values')]
    public function test_values_are_written_as_python_literals(mixed $value, string $expected): void
    {
        $this->assertSame($expected, PythonLiteral::encode($value));
    }

    public function test_a_long_list_has_one_item_per_line(): void
    {
        $items = array_fill(0, 12, 'Kostenzeile');

        $encoded = PythonLiteral::encode($items, 1);

        $lines = explode("\n", $encoded);
        $this->assertSame('[', $lines[0]);
        $this->assertSame("        'Kostenzeile',", $lines[1]);
        $this->assertSame('    ]', end($lines));
        $this->assertCount(14, $lines);
    }

    public function test_a_single_long_item_stays_on_one_line(): void
    {
        $long = str_repeat('x', PythonLiteral::LINE_LIMIT * 2);

        $this->assertSame("['".$long."']", PythonLiteral::encode([$long]));
    }

    public function test_values_that_python_cannot_hold_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PythonLiteral::encode(new \stdClass);
    }

    public function test_infinite_numbers_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PythonLiteral::encode(INF);
    }

    public function test_dates_and_amounts_from_the_database(): void
    {
        $this->assertSame('2026-01-05', PythonLiteral::date('2026-01-05 00:00:00'));
        $this->assertSame('2026-01-05', PythonLiteral::date(CarbonImmutable::parse('2026-01-05')));
        $this->assertNull(PythonLiteral::date(''));
        $this->assertNull(PythonLiteral::date(null));
        $this->assertSame(478.4, PythonLiteral::money('478.40'));
        $this->assertSame(0.33, PythonLiteral::money(1 / 3));
        $this->assertNull(PythonLiteral::money(''));
    }
}
