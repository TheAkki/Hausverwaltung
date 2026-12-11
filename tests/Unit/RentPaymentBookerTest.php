<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\RentalUnit;
use App\Models\RentPayment;
use App\Models\User;
use App\Services\InvalidRentMonthException;
use App\Services\RentPaymentBooker;
use App\Services\RentPaymentGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RentPaymentBookerTest extends TestCase
{
    use RefreshDatabase;

    private RentalUnit $rentalUnit;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-04-20');
        $user = User::factory()->create();
        $managementGroup = ManagementGroup::create(['description' => 'VG', 'user_group_id' => $user->groups()->first()->id]);
        $unit = $managementGroup->managementUnits()->create(['street' => 'S', 'postal_code' => '1', 'city' => 'O']);
        $this->rentalUnit = $unit->rentalUnits()->create(['type' => 'Wohnung', 'size' => 50, 'is_relevant_for_billing' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function lease(string $start = '2026-01-01', array $attributes = []): Lease
    {
        return Lease::create([
            'rental_unit_id' => $this->rentalUnit->id, 'start_date' => $start,
            'rent_adjustment_type' => 'fixed', 'cold_rent' => 500, ...$attributes,
        ]);
    }

    /**
     * @return array<string, array{string, int, string}>
     */
    public static function periods(): array
    {
        return [
            'pünktlich am Ersten' => ['2026-02-01', 1, '2026-02-01'],
            'früh für den Folgemonat' => ['2026-01-28', 1, '2026-02-01'],
            'mitten im Monat' => ['2026-01-14', 1, '2026-01-01'],
            'Zahltag am 10.' => ['2026-01-20', 10, '2026-01-01'],
            'kurzer Monat' => ['2026-02-27', 31, '2026-02-01'],
        ];
    }

    // KI-generiert
    #[DataProvider('periods')]
    public function test_the_half_month_rule_decides_the_paid_month(string $date, int $day, string $expected): void
    {
        $this->assertSame($expected, (new RentPaymentBooker(app(RentPaymentGenerator::class)))->periodFor($date, $day)->toDateString());
    }

    // KI-generiert
    public function test_book_all_books_the_open_payment_of_each_month(): void
    {
        $lease = $this->lease();
        $booked = app(RentPaymentBooker::class)->bookAll($lease, ['2025-12-30', '2026-03-02']);

        $this->assertSame('2026-01-01', $booked[0]->period_date->toDateString());
        $this->assertSame('2026-03-02', RentPayment::whereDate('period_date', '2026-03-01')->sole()->booking_date->toDateString());
        $this->assertSame(4, RentPayment::count());
    }

    // KI-generiert: Rebooking changes nothing; a date before the lease stays unbooked.
    public function test_rebooking_changes_nothing_and_dates_before_the_lease_stay_unbooked(): void
    {
        $lease = $this->lease();
        $booker = app(RentPaymentBooker::class);
        $booker->bookAll($lease, ['2026-02-01']);

        $result = $booker->bookAll($lease, ['2026-02-01', '2025-06-01']);

        $this->assertSame('2026-02-01', $result[0]->period_date->toDateString());
        $this->assertNull($result[1]);
        $this->assertSame(1, RentPayment::whereNotNull('booking_date')->count());
    }

    // KI-generiert: Rule b – the same day twice pays the month and the oldest open rent.
    public function test_two_rents_on_the_same_day_pay_the_oldest_open_rent_too(): void
    {
        $lease = $this->lease();
        $booker = app(RentPaymentBooker::class);
        $booker->bookAll($lease, ['2026-01-02']);

        $result = $booker->bookAll($lease, ['2026-01-02', '2026-04-02', '2026-04-02']);

        $this->assertSame(['2026-01-01', '2026-04-01', '2026-02-01'], array_map(fn ($p) => $p->period_date->toDateString(), $result));
        $this->assertSame(['2026-03-01'], $this->openMonths()->all());
    }

    // KI-generiert: Rule b also applies to a second, different date in an already paid month.
    public function test_a_second_payment_in_a_paid_month_pays_the_oldest_open_rent(): void
    {
        $lease = $this->lease();

        $result = app(RentPaymentBooker::class)->bookAll($lease, ['2026-03-02', '2026-03-10']);

        $this->assertSame('2026-03-01', $result[0]->period_date->toDateString());
        $this->assertSame('2026-01-01', $result[1]->period_date->toDateString());
        $this->assertSame('2026-03-10', $result[1]->booking_date->toDateString());
    }

    // KI-generiert: Rerunning rule b books nothing twice.
    public function test_rule_b_is_idempotent(): void
    {
        $lease = $this->lease();
        $booker = app(RentPaymentBooker::class);
        $first = $booker->bookAll($lease, ['2026-04-02', '2026-04-02']);

        $again = $booker->bookAll($lease, ['2026-04-02', '2026-04-02']);

        $this->assertSame(array_map(fn ($p) => $p->id, $first), array_map(fn ($p) => $p->id, $again));
        $this->assertSame(2, RentPayment::whereNotNull('booking_date')->count());
    }

    // KI-generiert: Rule b only pays rents up to the payment date and nothing when all are paid.
    public function test_rule_b_needs_an_open_rent_up_to_the_payment_date(): void
    {
        $lease = $this->lease();

        $result = app(RentPaymentBooker::class)->bookAll($lease, ['2026-01-02', '2026-01-02']);

        $this->assertSame('2026-01-01', $result[0]->period_date->toDateString());
        $this->assertNull($result[1]);
    }

    // KI-generiert: Rule c – an explicit month wins over the half-month rule.
    public function test_an_explicit_month_pays_that_month(): void
    {
        $lease = $this->lease();
        $booker = app(RentPaymentBooker::class);

        $result = $booker->bookAll($lease, ['2026-04-02', ['date' => '2026-04-02', 'month' => '2026-02']]);

        $this->assertSame('2026-04-01', $result[0]->period_date->toDateString());
        $this->assertSame('2026-02-01', $result[1]->period_date->toDateString());
        $this->assertSame(['2026-01-01', '2026-03-01'], $this->openMonths()->all());
    }

    // KI-generiert: Payments with a month are booked first, so a plain date takes what is left.
    public function test_payments_with_a_month_are_booked_before_plain_dates(): void
    {
        $lease = $this->lease();

        $result = app(RentPaymentBooker::class)->bookAll($lease, ['2026-04-02', ['date' => '2026-04-02', 'month' => '2026-04']]);

        $this->assertSame('2026-01-01', $result[0]->period_date->toDateString());
        $this->assertSame('2026-04-01', $result[1]->period_date->toDateString());
    }

    // KI-generiert
    public function test_an_explicit_month_is_idempotent(): void
    {
        $lease = $this->lease();
        $booker = app(RentPaymentBooker::class);
        $entry = ['date' => '2026-04-02', 'month' => '2026-02'];
        $first = $booker->bookAll($lease, [$entry])[0];

        $this->assertSame($first->id, $booker->bookAll($lease, [$entry])[0]->id);
        $this->assertSame(1, RentPayment::whereNotNull('booking_date')->count());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidMonths(): array
    {
        return [
            'kein Monat' => ['2026-13', 'kein Monat'],
            'falsches Format' => ['2.2026', 'kein Monat'],
            'außerhalb des Vertrags' => ['2025-12', 'keine Miete'],
            'schon gebucht' => ['2026-01', 'schon gebucht'],
        ];
    }

    // KI-generiert: An explicit month without an open rent is an error and books nothing.
    #[DataProvider('invalidMonths')]
    public function test_an_explicit_month_without_an_open_rent_is_an_error(string $month, string $message): void
    {
        $lease = $this->lease();
        $booker = app(RentPaymentBooker::class);
        $booker->bookAll($lease, ['2026-01-02']);

        try {
            $booker->bookAll($lease, ['2026-03-02', ['date' => '2026-04-02', 'month' => $month]]);
            $this->fail('InvalidRentMonthException erwartet');
        } catch (InvalidRentMonthException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }

        $this->assertSame(1, RentPayment::whereNotNull('booking_date')->count());
    }

    // KI-generiert
    public function test_a_coupled_lease_books_nothing_itself(): void
    {
        $main = $this->lease();
        $coupled = $this->lease('2026-01-01', ['coupled_to_lease_id' => $main->id]);

        $this->expectException(\InvalidArgumentException::class);
        app(RentPaymentBooker::class)->bookAll($coupled, ['2026-02-01']);
    }

    // KI-generiert: Eine nach Vertragsende eingegangene Miete bezahlt die älteste offene Miete des Vertrags.
    public function test_a_payment_after_the_end_of_the_lease_pays_its_oldest_open_rent(): void
    {
        $lease = $this->lease('2026-01-07', ['end_date' => '2026-02-28']);
        $booker = app(RentPaymentBooker::class);

        $result = $booker->bookAll($lease, ['2026-03-20', '2026-04-10']);

        $this->assertSame('2026-01-01', $result[0]->period_date->toDateString());
        $this->assertSame('2026-02-01', $result[1]->period_date->toDateString());
        $this->assertSame(['2026-03-20', '2026-04-10'], RentPayment::orderBy('period_date')->get()->map(fn ($p) => $p->booking_date->toDateString())->all());
    }

    // KI-generiert: Erneutes Buchen derselben späten Zahlung ändert nichts; ohne offene Miete bleibt sie ungebucht.
    public function test_a_late_payment_is_idempotent_and_needs_an_open_rent(): void
    {
        $lease = $this->lease('2026-01-01', ['end_date' => '2026-01-31']);
        $booker = app(RentPaymentBooker::class);
        $first = $booker->bookAll($lease, ['2026-03-20'])[0];

        $again = $booker->bookAll($lease, ['2026-03-20', '2026-03-25']);

        $this->assertSame($first->id, $again[0]->id);
        $this->assertNull($again[1]);
        $this->assertSame(1, RentPayment::whereNotNull('booking_date')->count());
    }

    // KI-generiert: Vor Vertragsbeginn und bei laufendem Vertrag gilt weiter die Halbmonatsregel.
    public function test_dates_before_the_start_are_not_treated_as_late_payments(): void
    {
        $lease = $this->lease('2026-02-01', ['end_date' => '2026-02-28']);

        $this->assertNull(app(RentPaymentBooker::class)->bookAll($lease, ['2026-01-05'])[0]);
        $this->assertSame(0, RentPayment::whereNotNull('booking_date')->count());
    }

    /**
     * @return Collection<int, string>
     */
    private function openMonths(): Collection
    {
        return RentPayment::whereNull('booking_date')->orderBy('period_date')->get()->map(fn ($p) => $p->period_date->toDateString());
    }
}
