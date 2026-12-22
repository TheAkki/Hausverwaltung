<?php

// KI-generiert

namespace Tests\Feature\Reports;

use App\Models\Account;
use App\Services\FinancialOverviewService;
use App\Services\Reports\AnnualStatement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Accounts\AccountFixtures;
use Tests\Feature\Accounts\LoanFixtures;
use Tests\TestCase;

/**
 * Kredite in den Auswertungen (Konzept.md "### Kontosystem", "#### Jahresabschluss"):
 * Tilgungsanteile von Rechnungen mit Darlehenskonto sind keine Ausgabe, externe
 * Sondertilgungen gehen in den Kontoabgleich ein, Konten werden nach Kontoart summiert.
 * Alle Namen und Beträge sind ausgedacht.
 */
class LoanReportsTest extends TestCase
{
    use AccountFixtures, LoanFixtures, RefreshDatabase;

    private const YEAR = 2026;

    /** Beginn der Konten im Vorjahr, damit die Initialbuchung nicht ins Jahr fällt. */
    private const OPENED = '2025-12-01';

    private Account $giro;

    private Account $loan;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::YEAR.'-12-31');
        $this->makeKontosystem();

        $this->managementGroup->accounts()->create([
            'name' => 'Partner', 'type' => Account::TYPE_CONTRIBUTION, 'initial_balance' => 0, 'start_date' => self::OPENED,
        ]);
        $this->giro = $this->makeAccount('Giro', 1000.0, self::OPENED);
        $this->loan = $this->makeLoan(start: self::OPENED);

        // Rate mit Darlehenskonto: 20 Zinsen, 80 Tilgung – bezahlt vom Giro.
        $this->loanInvoice($this->giro, $this->loan, 20.0, 80.0, [['2026-02-01', 100.0]]);
        // Tilgung ohne Darlehenskonto bleibt eine Ausgabe.
        $this->loanInvoice($this->giro, null, 5.0, 45.0, [['2026-03-01', 50.0]]);
        $this->loan->externalRepayments()->create(['repayment_date' => '2026-04-01', 'amount' => 500]);
        // Außerhalb des Jahres: zählt nicht.
        $this->loan->externalRepayments()->create(['repayment_date' => '2027-01-02', 'amount' => 999]);
    }

    private function statement(): array
    {
        return app(AnnualStatement::class)->for($this->managementGroup->fresh(), self::YEAR);
    }

    public function test_repayments_with_loan_account_are_no_expense_but_a_line_of_their_own(): void
    {
        $statement = $this->statement();

        $this->assertSame(70.0, $statement['expenses']['total']);
        $this->assertSame(-70.0, $statement['difference']);
        $this->assertSame([
            ['key' => AnnualStatement::REPAYMENT_INVOICES, 'label' => 'Tilgung', 'amount' => 80.0],
            ['key' => AnnualStatement::REPAYMENT_EXTERNAL, 'label' => 'Sondertilgung (extern)', 'amount' => 500.0],
        ], $statement['repayments']['rows']);
        $this->assertSame(580.0, $statement['repayments']['total']);
        $this->assertSame([45.0, 25.0], [
            collect($statement['expenses']['categories'])->firstWhere('name', self::REPAYMENT)['total'],
            collect($statement['expenses']['categories'])->firstWhere('name', self::INTEREST)['total'],
        ]);
    }

    public function test_external_repayments_reconcile_the_change_of_all_accounts(): void
    {
        $accounts = $this->statement()['accounts'];

        $this->assertSame(['Giro', 'Darlehen', 'Partner'], array_column($accounts['rows'], 'name'));
        $this->assertSame([Account::TYPE_BANK, Account::TYPE_LOAN, Account::TYPE_CONTRIBUTION], array_column($accounts['rows'], 'type'));
        $this->assertSame([-150.0, 580.0, 0.0], array_column($accounts['rows'], 'change'));
        $this->assertSame([430.0, -70.0, 500.0, 0.0], [$accounts['change'], $accounts['difference'], $accounts['externalRepayments'], $accounts['deviation']]);
        $this->assertSame([
            ['type' => Account::TYPE_BANK, 'label' => 'Bankkonto', 'opening' => 1000.0, 'closing' => 850.0, 'change' => -150.0],
            ['type' => Account::TYPE_LOAN, 'label' => 'Kredit', 'opening' => -10000.0, 'closing' => -9420.0, 'change' => 580.0],
            ['type' => Account::TYPE_CONTRIBUTION, 'label' => 'Einlage', 'opening' => 0.0, 'closing' => 0.0, 'change' => 0.0],
        ], $accounts['types']);
    }

    public function test_the_page_groups_accounts_by_type_and_shows_the_repayments(): void
    {
        $this->actingAs($this->owner)
            ->get(route('management-groups.annual-statement', [$this->managementGroup, 'year' => self::YEAR]))
            ->assertOk()
            ->assertSee('data-annual-account-type="'.Account::TYPE_LOAN.'"', false)
            ->assertSee('Summe Kredit')
            ->assertSee('data-annual-external', false)
            ->assertSee('data-annual-repayments', false)
            ->assertSee('Summe Tilgungen');
    }

    public function test_a_year_without_repayments_hides_the_section(): void
    {
        $this->actingAs($this->owner)
            ->get(route('management-groups.annual-statement', [$this->managementGroup, 'year' => self::YEAR - 1]))
            ->assertOk()
            ->assertDontSee('data-annual-repayments', false)
            ->assertDontSee('data-annual-external', false);
    }

    public function test_the_account_overview_sums_each_account_type(): void
    {
        $balances = (new FinancialOverviewService)->accountBalances($this->managementGroup->fresh(), self::YEAR);

        $this->assertSame(['Giro', 'Darlehen', 'Partner'], array_map(fn (array $row) => $row['account']->name, $balances['rows']));
        $this->assertSame([Account::TYPE_BANK, Account::TYPE_LOAN, Account::TYPE_CONTRIBUTION], array_column($balances['typeTotals'], 'type'));
        $loan = $balances['typeTotals'][1];
        $this->assertSame([-10000.0, -9420.0, 80.0, 500.0], [$loan['opening'], $loan['closing'], $loan['months'][2], $loan['months'][4]]);

        $this->actingAs($this->owner)
            ->get(route('account-overview.show', [$this->managementGroup, 'year' => self::YEAR]))
            ->assertOk()
            ->assertSee('data-account-type-total="'.Account::TYPE_LOAN.'"', false)
            ->assertSee('Summe Einlage');
    }

    public function test_the_account_overview_has_no_type_sums_with_a_single_type(): void
    {
        $this->managementGroup->accounts()->whereKeyNot($this->giro->id)->get()->each->delete();

        $this->actingAs($this->owner)
            ->get(route('account-overview.show', [$this->managementGroup, 'year' => self::YEAR]))
            ->assertOk()
            ->assertDontSee('data-account-type-total', false);
    }
}
