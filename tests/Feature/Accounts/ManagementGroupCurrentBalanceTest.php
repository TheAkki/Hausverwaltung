<?php

// KI-generiert

namespace Tests\Feature\Accounts;

use App\Models\Account;
use App\Services\Accounts\AccountLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Aktueller Saldo je Konto in der Übersicht einer Verwaltungsgruppe: Stand am Ende des
 * heutigen Tages, spätere Buchungen zählen noch nicht.
 */
class ManagementGroupCurrentBalanceTest extends TestCase
{
    use AccountFixtures, RefreshDatabase;

    private const TODAY = '2026-03-15';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY);
        $this->makeKontosystem();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function currentBalanceCell(Account $account): string
    {
        $html = $this->actingAs($this->owner)->get(route('management-groups.show', $this->managementGroup))->assertOk()->getContent();
        preg_match('/data-current-balance="'.$account->id.'">([^<]*)</', $html, $match);
        $this->assertNotEmpty($match, 'Saldo-Zelle fehlt.');

        return trim($match[1]);
    }

    // KI-generiert
    public function test_the_current_balance_counts_bookings_up_to_and_including_today(): void
    {
        $giro = $this->makeAccount('Giro', 1000.0);
        $this->bookedCost($giro, 200.0, '2026-02-01');
        $this->bookedCost($giro, 50.0, self::TODAY);
        $this->bookedCost($giro, 300.0, '2026-04-01');

        $this->assertSame(euro(750.0).' €', $this->currentBalanceCell($giro));
    }

    // KI-generiert
    public function test_a_negative_balance_is_highlighted(): void
    {
        $giro = $this->makeAccount('Giro');
        $this->bookedCost($giro, 80.0, '2026-02-01');

        $this->actingAs($this->owner)->get(route('management-groups.show', $this->managementGroup))
            ->assertOk()
            ->assertSee('text-red-600" data-current-balance="'.$giro->id.'"', false)
            ->assertSee('Aktueller Saldo');
    }

    // KI-generiert
    public function test_an_account_starting_in_the_future_stands_at_zero(): void
    {
        $later = $this->makeAccount('Später', 500.0, '2026-06-01');

        $this->assertSame(euro(0.0).' €', $this->currentBalanceCell($later));
    }

    // KI-generiert
    public function test_without_kontosystem_no_balances_are_computed(): void
    {
        $this->makeKontosystem(enabled: false);

        $this->actingAs($this->owner)->get(route('management-groups.show', $this->managementGroup))
            ->assertOk()
            ->assertViewHas('accountBalances', [])
            ->assertDontSee('data-current-balance', false);
    }

    // KI-generiert
    public function test_balance_at_includes_the_given_day_unlike_balance_before(): void
    {
        $giro = $this->makeAccount('Giro', 100.0);
        $this->bookedCost($giro, 40.0, '2026-02-01');
        $ledger = (new AccountLedger)->forAccounts(collect([$giro->fresh()]))[$giro->id];

        $this->assertSame(100.0, AccountLedger::balanceBefore($ledger, '2026-02-01'));
        $this->assertSame(60.0, AccountLedger::balanceAt($ledger, '2026-02-01'));
        $this->assertSame(0.0, AccountLedger::balanceAt($ledger, '2025-12-31'));
    }
}
