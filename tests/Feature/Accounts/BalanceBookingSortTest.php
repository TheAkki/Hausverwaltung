<?php

// KI-generiert

namespace Tests\Feature\Accounts;

use App\Http\Controllers\AccountBalanceBookingController as Controller;
use App\Models\AccountBalanceBooking;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Sortierbare Spalten der Übersicht der Saldenbuchungen (samt Initialbuchungen).
 */
class BalanceBookingSortTest extends TestCase
{
    use AccountFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeKontosystem();

        // Zeilen: "B1" Initialbuchung Bausparen (0 €), "G1" Initialbuchung Giro (100 €),
        // "B2" Bausparen Tagesende 30 €, "G2" Giro Tagesanfang 50 € (Buchungshöhe -50 €).
        $giro = $this->makeAccount('Giro', 100.0);
        $bausparen = $this->makeAccount('bausparen');
        $bausparen->balanceBookings()->create(['booking_date' => '2026-02-01', 'position' => AccountBalanceBooking::POSITION_END, 'balance' => 30, 'comment' => 'Auszug']);
        $giro->balanceBookings()->create(['booking_date' => '2026-02-28', 'position' => AccountBalanceBooking::POSITION_START, 'balance' => 50, 'comment' => 'Zettel']);
    }

    /** @return list<string> Kürzel der Zeilen in der angezeigten Reihenfolge */
    private function sortedRows(array $query): array
    {
        $rows = $this->actingAs($this->owner)->get(route('balance-bookings.index', [$this->managementGroup, ...$query]))
            ->assertOk()->viewData('rows');

        return array_map(fn (array $row) => strtoupper($row['account']->name[0]).($row['booking'] ? '2' : '1'), $rows);
    }

    /**
     * @return array<string, array{string, list<string>, list<string>}>
     */
    public static function columns(): array
    {
        return [
            // Gleiche Daten behalten die Grundordnung nach Konto.
            'Datum' => [Controller::SORT_DATE, ['B1', 'G1', 'B2', 'G2'], ['G2', 'B2', 'B1', 'G1']],
            'Zeitpunkt: Initialbuchung, Tagesanfang, Tagesende' => [Controller::SORT_POSITION, ['B1', 'G1', 'G2', 'B2'], ['B2', 'G2', 'B1', 'G1']],
            'Konto ohne Groß-/Kleinschreibung' => [Controller::SORT_ACCOUNT, ['B1', 'B2', 'G1', 'G2'], ['G1', 'G2', 'B1', 'B2']],
            'Kontostand' => [Controller::SORT_TARGET, ['B1', 'B2', 'G2', 'G1'], ['G1', 'G2', 'B2', 'B1']],
            'Buchungshöhe' => [Controller::SORT_AMOUNT, ['G2', 'B1', 'B2', 'G1'], ['G1', 'B2', 'B1', 'G2']],
            'Notiz' => [Controller::SORT_COMMENT, ['B1', 'G1', 'B2', 'G2'], ['G2', 'B2', 'B1', 'G1']],
        ];
    }

    /**
     * @param  list<string>  $ascending
     * @param  list<string>  $descending
     */
    #[DataProvider('columns')]
    public function test_each_column_sorts_in_both_directions(string $column, array $ascending, array $descending): void
    {
        $this->assertSame($ascending, $this->sortedRows(['sort' => $column, 'direction' => 'asc']));
        $this->assertSame($descending, $this->sortedRows(['sort' => $column, 'direction' => 'desc']));
    }

    public function test_the_default_and_invalid_input_sort_by_date(): void
    {
        $this->assertSame(['B1', 'G1', 'B2', 'G2'], $this->sortedRows([]));
        $this->assertSame(['B1', 'G1', 'B2', 'G2'], $this->sortedRows(['sort' => 'secret', 'direction' => 'desc']));
        $this->assertSame(['B1', 'G1', 'B2', 'G2'], $this->sortedRows(['sort' => ['amount']]));
    }

    public function test_the_headers_link_to_the_next_direction(): void
    {
        $this->actingAs($this->owner)->get(route('balance-bookings.index', [$this->managementGroup, 'sort' => 'amount', 'direction' => 'asc']))
            ->assertSee('aria-sort="ascending" data-sort-column="amount"', false)
            ->assertSee('aria-sort="none" data-sort-column="date"', false)
            ->assertSee('/management-groups/'.$this->managementGroup->id.'/balance-bookings?sort=amount&amp;direction=desc"', false)
            ->assertSee('/management-groups/'.$this->managementGroup->id.'/balance-bookings?sort=account&amp;direction=asc"', false);
    }

    public function test_strangers_still_cannot_see_the_overview_when_sorting(): void
    {
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->get(route('balance-bookings.index', [$this->managementGroup, 'sort' => 'amount']))->assertForbidden();
    }
}
