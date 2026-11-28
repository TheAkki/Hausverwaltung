<?php

// KI-generiert

namespace Tests\Unit;

use App\Support\MoneyInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * MoneyInput: Beträge der Weboberfläche im deutschen Format lesen und anzeigen.
 */
class MoneyInputTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function readableInputs(): array
    {
        return [
            'Dezimalkomma' => ['3,40', '3.40'],
            'Tausenderpunkt und Komma' => ['1.234,56', '1234.56'],
            'mehrere Tausenderpunkte' => ['1.234.567,8', '1234567.8'],
            'Euro und Leerzeichen' => ['1.234,56 €', '1234.56'],
            'Euro vorn, Leerzeichen als Tausendertrenner' => ['€ 1 234,5', '1234.5'],
            'geschütztes Leerzeichen' => ["1\u{00A0}234,5", '1234.5'],
            'schmales geschütztes Leerzeichen' => ["1\u{202F}234,5", '1234.5'],
            'nur Komma und Nachkommastellen' => [',5', '0.5'],
            'negativ' => ['-12,30', '-12.30'],
            'typografisches Minus' => ["\u{2212}12,30", '-12.30'],
            'Pluszeichen' => ['+7', '7'],
            'nur Tausenderpunkt' => ['1.500', '1500'],
            'Tausenderpunkte ohne Komma' => ['1.234.567', '1234567'],
            'Punkt als Dezimalzeichen' => ['3.40', '3.40'],
            'Punkt mit einer Nachkommastelle' => ['1234.5', '1234.5'],
            'Punkt mit vier Ziffern danach' => ['1.2345', '1.2345'],
            'nur Punkt und Nachkommastellen' => ['.5', '0.5'],
            'ganze Zahl' => ['100', '100'],
        ];
    }

    #[DataProvider('readableInputs')]
    public function test_readable_inputs_become_numbers(string $input, string $expected): void
    {
        $this->assertSame($expected, MoneyInput::parse($input));
        $this->assertTrue(is_numeric(MoneyInput::parse($input)));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unreadableInputs(): array
    {
        return [
            'Text' => ['abc'],
            'zwei Kommas' => ['1,2,3'],
            'Punkt nach dem Komma' => ['12,3.4'],
            'falsche Gruppierung' => ['1.23,45'],
            'Gruppe nach Dezimalpunkt' => ['12.34,5'],
            'zwei Punkte ohne Gruppierung' => ['1.2.3'],
            'Exponent' => ['1e5'],
            'nur Vorzeichen' => ['-'],
            'nur Euro' => ['€'],
            'leer' => [''],
            'zu lang' => [str_repeat('1', 65)],
        ];
    }

    #[DataProvider('unreadableInputs')]
    public function test_unreadable_inputs_stay_unchanged_for_the_validation(string $input): void
    {
        $this->assertSame($input, MoneyInput::parse($input));
    }

    public function test_other_types_are_left_alone(): void
    {
        $this->assertNull(MoneyInput::parse(null));
        $this->assertSame(12.5, MoneyInput::parse(12.5));
        $this->assertSame(7, MoneyInput::parse(7));
        $this->assertSame(['1,5'], MoneyInput::parse(['1,5']));
    }

    public function test_amounts_are_shown_in_german_with_two_decimals(): void
    {
        $this->assertSame('45,50', MoneyInput::format(45.5));
        $this->assertSame('1.234,57', MoneyInput::format('1234.567'));
        $this->assertSame('-12,30', MoneyInput::format(-12.3));
        $this->assertSame('0,00', MoneyInput::format(0));
        $this->assertSame('0,00', MoneyInput::format(-0.001));
        $this->assertSame('1.000.000,00', MoneyInput::format(1000000));
    }

    public function test_empty_stays_empty_and_invalid_input_is_shown_as_typed(): void
    {
        $this->assertSame('', MoneyInput::format(null));
        $this->assertSame('', MoneyInput::format(''));
        $this->assertSame('', MoneyInput::format('  '));
        $this->assertSame('12,3,4', MoneyInput::format('12,3,4'));
    }

    public function test_a_formatted_amount_reads_back_as_the_same_number(): void
    {
        foreach ([0.01, 3.4, 1234.56, -9876543.21, 1500] as $amount) {
            $this->assertEqualsWithDelta($amount, (float) MoneyInput::parse(MoneyInput::format($amount)), 0.001, (string) $amount);
        }
    }
}
