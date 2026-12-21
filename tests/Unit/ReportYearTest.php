<?php

namespace Tests\Unit;

use App\Support\ReportYear;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * KI-generiert: Berichtsjahr einer Anfrage (Standard laufendes Jahr, Grenzen MIN–MAX).
 */
class ReportYearTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_without_year_the_current_year_is_used(): void
    {
        Carbon::setTestNow('2031-05-01');

        $this->assertSame(2031, ReportYear::fromRequest(Request::create('/x')));
    }

    public function test_a_given_year_within_the_limits_is_used(): void
    {
        $this->assertSame(ReportYear::MIN, ReportYear::fromRequest(Request::create('/x', 'GET', ['year' => (string) ReportYear::MIN])));
        $this->assertSame(ReportYear::MAX, ReportYear::fromRequest(Request::create('/x', 'GET', ['year' => (string) ReportYear::MAX])));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidYears(): array
    {
        return [
            'zu früh' => [(string) (ReportYear::MIN - 1)],
            'zu spät' => [(string) (ReportYear::MAX + 1)],
            'kein Jahr' => ['abc'],
        ];
    }

    #[DataProvider('invalidYears')]
    public function test_an_invalid_year_is_rejected(string $year): void
    {
        $this->expectException(ValidationException::class);

        ReportYear::fromRequest(Request::create('/x', 'GET', ['year' => $year]));
    }
}
