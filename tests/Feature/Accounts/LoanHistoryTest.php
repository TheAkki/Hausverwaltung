<?php

// KI-generiert

namespace Tests\Feature\Accounts;

use App\Models\Account;
use App\Models\AccountExternalRepayment;
use App\Models\User;
use App\Services\Accounts\LoanHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Kreditverlauf (Konzept.md "##### Kreditverlauf"): Restschuld und Schuld ohne Tilgungen
 * über der Zeit, Höchststand, Summe der Tilgungen – im Service, auf der Feinübersicht
 * eines Kredits, im Detailbild der Verwaltungsgruppe (nachgeladen) und in der API.
 */
class LoanHistoryTest extends TestCase
{
    use AccountFixtures, LoanFixtures, RefreshDatabase;

    private const TODAY = '2026-06-30';

    private Account $loan;

    private Account $bank;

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

    /**
     * Kredit über 10.000 €, am 1.2. weitere 2.000 € ausgezahlt (Zahlung vom Kredit), am
     * 1.3. eine Rate mit 400 € Tilgung, am 1.4. eine externe Sondertilgung über 1.000 €.
     */
    private function scenario(): void
    {
        $this->loan = $this->makeLoan('Darlehen', -10000.0);
        $this->bank = $this->makeAccount('Giro', 5000.0);
        $this->bookedCost($this->loan, 2000.0, '2026-02-01');
        $this->loanInvoice($this->bank, $this->loan, 100.0, 400.0, [['2026-03-01', 500.0]]);
        AccountExternalRepayment::create(['account_id' => $this->loan->id, 'repayment_date' => '2026-04-01', 'amount' => 1000]);
    }

    private function stranger(): User
    {
        return User::factory()->create();
    }

    // --- Service ---------------------------------------------------------------------------

    public function test_the_history_has_debt_debt_without_repayments_and_the_peak(): void
    {
        $this->scenario();

        $history = (new LoanHistory)->forAccount($this->loan);

        $this->assertSame([
            ['date' => '2026-01-01', 'debt' => 10000.0, 'gross' => 10000.0],
            ['date' => '2026-02-01', 'debt' => 12000.0, 'gross' => 12000.0],
            ['date' => '2026-03-01', 'debt' => 11600.0, 'gross' => 12000.0],
            ['date' => '2026-04-01', 'debt' => 10600.0, 'gross' => 12000.0],
            ['date' => self::TODAY, 'debt' => 10600.0, 'gross' => 12000.0],
        ], $history['points']);
        $this->assertSame(['date' => '2026-02-01', 'amount' => 12000.0], $history['peak']);
        $this->assertSame([10600.0, 1400.0, 1000.0], [$history['current'], $history['repaid'], $history['external']]);
    }

    public function test_the_management_group_sums_all_loans_and_ignores_other_accounts(): void
    {
        $this->scenario();
        $this->makeLoan('Zweitkredit', -500.0, '2026-03-15');

        $history = (new LoanHistory)->forManagementGroup($this->managementGroup);

        $this->assertSame(['date' => '2026-03-15', 'debt' => 12100.0, 'gross' => 12500.0], $history['points'][3]);
        $this->assertSame(['date' => '2026-03-15', 'amount' => 12500.0], $history['peak']);
        $this->assertSame(11100.0, $history['current']);
        $this->assertSame(['Darlehen', 'Zweitkredit'], LoanHistory::loanAccounts($this->managementGroup)->pluck('name')->all());
    }

    public function test_without_debt_there_is_no_peak_and_without_loans_no_points(): void
    {
        $loan = $this->makeLoan('Leer', 0.0);

        $history = (new LoanHistory)->forAccount($loan);
        $this->assertNull($history['peak']);
        $this->assertSame([self::START, self::TODAY], array_column($history['points'], 'date'));

        $loan->update(['type' => Account::TYPE_BANK]);
        $empty = (new LoanHistory)->forManagementGroup($this->managementGroup);
        $this->assertSame([[], null, 0.0, 0.0, 0.0], [$empty['points'], $empty['peak'], $empty['current'], $empty['repaid'], $empty['external']]);
        $this->assertNull(LoanHistory::chart($empty));
    }

    public function test_a_history_ending_today_or_later_is_not_extended(): void
    {
        $loan = $this->makeLoan('Heute', -100.0, self::TODAY);

        $this->assertSame([self::TODAY], array_column((new LoanHistory)->forAccount($loan)['points'], 'date'));
    }

    // --- Feinübersicht des Kredits ---------------------------------------------------------

    public function test_the_loan_page_shows_the_chart_with_peak_and_summary(): void
    {
        $this->scenario();

        $this->actingAs($this->owner)->get(route('accounts.show', $this->loan))
            ->assertOk()
            ->assertSee('data-loan-history', false)
            ->assertSee('data-loan-series="debt"', false)
            ->assertSee('data-loan-series="gross"', false)
            ->assertSee('data-loan-peak', false)
            ->assertSeeInOrder(['data-loan-peak', 'data-loan-series="gross"', 'data-loan-series="debt"', 'loan-chart-peak-point'], false)
            ->assertSee('Höchststand ohne Tilgungen')
            ->assertSee('12.000,00 €')
            ->assertSee('davon extern: 1.000,00 €')
            ->assertSee('10.600,00 €');
    }

    public function test_the_chart_ignores_the_selected_period_and_is_missing_on_other_accounts(): void
    {
        $this->scenario();

        $this->actingAs($this->owner)->get(route('accounts.show', ['account' => $this->loan, 'from' => '2026-05-01', 'to' => '2026-05-31']))
            ->assertOk()->assertSee('12.000,00 €');
        $this->actingAs($this->owner)->get(route('accounts.show', $this->bank))
            ->assertOk()->assertDontSee('data-loan-history', false);
    }

    public function test_a_loan_without_bookings_shows_a_hint_instead_of_a_chart(): void
    {
        $loan = $this->makeLoan('Ohne Start', 0.0, null);

        $this->actingAs($this->owner)->get(route('accounts.show', $loan))
            ->assertOk()->assertSee('Noch keine Buchungen auf dem Kredit.')->assertDontSee('data-loan-series', false);
    }

    // --- Verwaltungsgruppe (nachgeladen) ---------------------------------------------------

    public function test_the_management_group_page_offers_the_lazy_chart_only_with_a_loan(): void
    {
        $this->makeAccount('Giro');
        $this->actingAs($this->owner)->get(route('management-groups.show', $this->managementGroup))
            ->assertOk()->assertDontSee('data-loan-history-lazy', false);

        $this->scenario();
        $this->actingAs($this->owner)->get(route('management-groups.show', $this->managementGroup))
            ->assertOk()
            ->assertSee('data-loan-history-lazy', false)
            ->assertSee(route('loan-history.management-group', $this->managementGroup), false);
    }

    public function test_the_lazy_block_contains_the_summed_chart(): void
    {
        $this->scenario();

        $this->actingAs($this->owner)->get(route('loan-history.management-group', $this->managementGroup))
            ->assertOk()
            ->assertSee('<svg', false)
            ->assertSee('data-loan-peak', false)
            ->assertSee('12.000,00 €')
            ->assertDontSee('<html', false);
    }

    public function test_the_lazy_block_is_forbidden_for_strangers_and_missing_without_kontosystem(): void
    {
        $this->scenario();

        $this->actingAs($this->stranger())->get(route('loan-history.management-group', $this->managementGroup))->assertForbidden();

        $this->managementGroup->update(['kontosystem_enabled' => false]);
        $this->actingAs($this->owner)->get(route('loan-history.management-group', $this->managementGroup))->assertNotFound();
    }

    // --- API -------------------------------------------------------------------------------

    public function test_the_api_returns_the_history_of_a_loan(): void
    {
        $this->scenario();
        Sanctum::actingAs($this->owner, ['*']);

        $this->getJson("/api/accounts/{$this->loan->id}/loan-history")
            ->assertOk()
            ->assertJsonPath('account.name', 'Darlehen')
            ->assertJsonPath('account.type', Account::TYPE_LOAN)
            ->assertJsonPath('peak.amount', 12000)
            ->assertJsonPath('peak.date', '2026-02-01')
            ->assertJsonPath('repaid', 1400)
            ->assertJsonPath('external', 1000)
            ->assertJsonPath('current', 10600)
            ->assertJsonCount(5, 'points');
    }

    public function test_the_api_rejects_other_account_types_strangers_and_disabled_kontosystem(): void
    {
        $this->scenario();

        Sanctum::actingAs($this->owner, ['*']);
        $this->getJson("/api/accounts/{$this->bank->id}/loan-history")->assertNotFound()->assertJsonPath('message', 'Das Konto „Giro“ ist kein Kredit.');

        Sanctum::actingAs($this->stranger(), ['*']);
        $this->getJson("/api/accounts/{$this->loan->id}/loan-history")->assertForbidden();
        $this->getJson("/api/management-groups/{$this->managementGroup->id}/loan-history")->assertForbidden();

        Sanctum::actingAs($this->owner, ['*']);
        $this->managementGroup->update(['kontosystem_enabled' => false]);
        $this->getJson("/api/management-groups/{$this->managementGroup->id}/loan-history")->assertNotFound();
    }

    public function test_the_api_returns_the_summed_history_of_the_management_group(): void
    {
        $this->scenario();
        $this->makeLoan('Zweitkredit', -500.0, '2026-03-15');
        Sanctum::actingAs($this->owner, ['*']);

        $this->getJson("/api/management-groups/{$this->managementGroup->id}/loan-history")
            ->assertOk()
            ->assertJsonPath('accounts.0.name', 'Darlehen')
            ->assertJsonPath('accounts.1.name', 'Zweitkredit')
            ->assertJsonCount(2, 'accounts')
            ->assertJsonPath('peak.amount', 12500)
            ->assertJsonPath('current', 11100);
    }
}
