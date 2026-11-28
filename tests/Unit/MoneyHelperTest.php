<?php

// KI-generiert

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class MoneyHelperTest extends TestCase
{
    public function test_amounts_for_input_fields_always_have_two_decimals(): void
    {
        // KI-generiert: deutsches Format wie in der Anzeige (Textfeld statt type="number")
        $this->assertSame('45,50', money_input(45.5));
        $this->assertSame('100,00', money_input(100));
        $this->assertSame('1.234,57', money_input('1234.567'));
        $this->assertSame('-12,30', money_input('-12.3'));
        $this->assertSame('0,00', money_input(0));
    }

    public function test_an_empty_amount_stays_empty(): void
    {
        $this->assertSame('', money_input(null));
        $this->assertSame('', money_input(''));
        $this->assertSame('', money_input('  '));
    }

    public function test_display_amounts_use_the_same_number_of_decimals(): void
    {
        $this->assertSame(2, MONEY_DECIMALS);
        $this->assertSame('1.234,50', euro(1234.5));
        $this->assertSame('3,0', euro(3, 1));
    }
}
