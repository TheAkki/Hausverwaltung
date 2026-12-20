<?php

// KI-generiert

namespace Tests\Unit;

use App\Support\RegistrationSetting;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RegistrationSettingTest extends TestCase
{
    public function test_an_unset_or_empty_value_keeps_registration_enabled(): void
    {
        $this->assertTrue(RegistrationSetting::enabled(null));
        $this->assertTrue(RegistrationSetting::enabled(''));
        $this->assertTrue(RegistrationSetting::enabled('   '));
    }

    public function test_booleans_from_env_are_passed_through(): void
    {
        $this->assertTrue(RegistrationSetting::enabled(true));
        $this->assertFalse(RegistrationSetting::enabled(false));
    }

    /**
     * @return array<string, array{0: bool|int|string, 1: bool}>
     */
    public static function recognisedValues(): array
    {
        return [
            'true' => ['true', true],
            'TRUE mit Leerzeichen' => [' TRUE ', true],
            'eins' => ['1', true],
            'eins als Zahl' => [1, true],
            'yes' => ['Yes', true],
            'on' => ['on', true],
            'false' => ['false', false],
            'FALSE' => ['FALSE', false],
            'null' => ['0', false],
            'null als Zahl' => [0, false],
            'no' => ['no', false],
            'off' => ['Off', false],
        ];
    }

    #[DataProvider('recognisedValues')]
    public function test_recognised_values_are_interpreted(bool|int|string $value, bool $expected): void
    {
        $this->assertSame($expected, RegistrationSetting::enabled($value));
    }

    /**
     * @return array<string, array{0: int|string}>
     */
    public static function unknownValues(): array
    {
        return [
            'Tippfehler' => ['flase'],
            'deutsches Wort' => ['nein'],
            'andere Zahl' => [2],
            'Zahl als Text' => ['-1'],
        ];
    }

    #[DataProvider('unknownValues')]
    public function test_an_unknown_value_is_rejected_instead_of_silently_allowing_registration(int|string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(RegistrationSetting::ENVIRONMENT_VARIABLE);

        RegistrationSetting::enabled($value);
    }
}
