<?php

// KI-generiert

namespace Tests\Feature\Accounts;

use App\Exceptions\AccountBookingException;
use App\Exceptions\GroupMismatchException;
use App\Models\Account;
use App\Models\AccountExternalRepayment;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Services\Accounts\AccountBookingRules;
use App\Services\Accounts\AccountLedger;
use App\Services\Accounts\AccountLedgerLabels;
use App\Services\Accounts\LoanAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Kredite (Konzept.md "### Kontosystem"): Kontoart, Darlehenskonto einer Rechnung mit der
 * Gutschrift des Tilgungsanteils, externe Sondertilgungen und ihre Regeln.
 */
class LoanAccountsTest extends TestCase
{
    use AccountFixtures, LoanFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeKontosystem();
    }

    /**
     * @return list<array{0: string, 1: string, 2: float, 3: float}>
     */
    private function rows(Account $account): array
    {
        $ledger = (new AccountLedger)->forAccounts(collect([$account->fresh()]))[$account->id];

        return array_map(fn (array $e) => [$e['date'], $e['type'], $e['amount'], $e['balance']], $ledger['entries']);
    }

    private function assertRejected(string $field, \Closure $action, string $exception = AccountBookingException::class): void
    {
        try {
            $action();
            $this->fail('Die Buchung hätte abgelehnt werden müssen.');
        } catch (AccountBookingException|GroupMismatchException $caught) {
            $this->assertInstanceOf($exception, $caught);
            $this->assertSame($field, $caught->field);
        }
    }

    // --- Kontoart --------------------------------------------------------------------

    public function test_an_account_is_a_bank_account_by_default(): void
    {
        $account = $this->makeAccount('Giro');

        $this->assertSame(Account::TYPE_BANK, $account->type);
        $this->assertSame(Account::TYPE_BANK, $account->fresh()->type);
        $this->assertFalse($account->isLoan());
    }

    public function test_type_labels_and_options_cover_every_type(): void
    {
        $this->assertSame(Account::TYPES, array_keys(Account::typeOptions()));
        $this->assertSame(['Bankkonto', 'Kredit', 'Einlage'], array_values(Account::typeOptions()));
        $this->assertSame('Bankkonto', Account::typeLabel('unbekannt'));
    }

    public function test_a_referenced_loan_keeps_its_type(): void
    {
        $loan = $this->makeLoan();
        $this->loanInvoice($this->makeAccount('Giro'), $loan, 10.0, 90.0);

        $this->assertRejected(Account::FIELD_TYPE, fn () => $loan->update(['type' => Account::TYPE_BANK]));
        $this->assertSame(Account::TYPE_LOAN, $loan->fresh()->type);
    }

    public function test_a_loan_with_external_repayments_keeps_its_type(): void
    {
        $loan = $this->makeLoan();
        $loan->externalRepayments()->create(['repayment_date' => '2026-02-01', 'amount' => 100]);

        $this->assertRejected(Account::FIELD_TYPE, fn () => $loan->update(['type' => Account::TYPE_CONTRIBUTION]));
    }

    public function test_an_unreferenced_loan_and_a_bank_account_may_change_their_type(): void
    {
        $loan = $this->makeLoan();
        $giro = $this->makeAccount('Giro');

        $loan->update(['type' => Account::TYPE_BANK]);
        $giro->update(['type' => Account::TYPE_LOAN]);

        $this->assertSame([Account::TYPE_BANK, Account::TYPE_LOAN], [$loan->fresh()->type, $giro->fresh()->type]);
    }

    // --- Darlehenskonto einer Rechnung -------------------------------------------------

    public function test_the_loan_account_of_an_invoice_must_be_a_loan(): void
    {
        $giro = $this->makeAccount('Giro');

        $this->assertRejected(Invoice::FIELD_LOAN_ACCOUNT, fn () => $this->loanInvoice($giro, $this->makeAccount('Sparbuch'), 10.0, 90.0));
    }

    public function test_the_loan_account_of_an_invoice_must_exist(): void
    {
        $giro = $this->makeAccount('Giro');
        $missing = $this->makeLoan('Weg');
        $missing->delete();

        $this->assertRejected(Invoice::FIELD_LOAN_ACCOUNT, fn () => $this->loanInvoice($giro, $missing, 10.0, 90.0));
    }

    public function test_the_loan_account_must_belong_to_the_management_group_of_the_invoice(): void
    {
        $giro = $this->makeAccount('Giro');
        $foreign = $this->foreignManagementGroup()->accounts()->create([
            'name' => 'Fremdkredit', 'type' => Account::TYPE_LOAN, 'start_date' => self::START,
        ]);

        $this->assertRejected(Invoice::FIELD_LOAN_ACCOUNT, fn () => $this->loanInvoice($giro, $foreign, 10.0, 90.0), GroupMismatchException::class);
    }

    public function test_a_loan_account_needs_the_kontosystem(): void
    {
        $giro = $this->makeAccount('Giro');
        $loan = $this->makeLoan();
        $this->managementGroup->update(['kontosystem_enabled' => false]);

        $this->assertRejected(Invoice::FIELD_LOAN_ACCOUNT, fn () => $this->loanInvoice($giro, $loan, 10.0, 90.0));
    }

    public function test_a_payment_cannot_come_from_the_loan_account_of_its_invoice(): void
    {
        $loan = $this->makeLoan();

        $this->assertRejected('account_id', fn () => $this->loanInvoice($loan, $loan, 10.0, 90.0, [['2026-02-01', 100.0]]));
    }

    public function test_an_invoice_paid_from_an_account_cannot_get_it_as_loan_account(): void
    {
        $giro = $this->makeAccount('Giro', 0.0);
        $giro->update(['type' => Account::TYPE_LOAN]);
        $invoice = $this->loanInvoice($giro, null, 10.0, 90.0, [['2026-02-01', 100.0]]);

        $this->assertRejected(Invoice::FIELD_LOAN_ACCOUNT, fn () => $invoice->update([Invoice::FIELD_LOAN_ACCOUNT => $giro->id]));
    }

    public function test_a_payment_before_the_start_of_the_loan_account_is_rejected(): void
    {
        $giro = $this->makeAccount('Giro', 0.0, '2025-01-01');
        $loan = $this->makeLoan(start: '2026-03-01');

        $this->assertRejected('payment_date', fn () => $this->loanInvoice($giro, $loan, 10.0, 90.0, [['2026-02-01', 100.0]]));
    }

    public function test_a_loan_account_starting_after_existing_payments_cannot_be_set(): void
    {
        $giro = $this->makeAccount('Giro', 0.0, '2025-01-01');
        $loan = $this->makeLoan(start: '2026-03-01');
        $invoice = $this->loanInvoice($giro, null, 10.0, 90.0, [['2026-02-01', 100.0]]);

        $this->assertRejected(Invoice::FIELD_LOAN_ACCOUNT, fn () => $invoice->update([Invoice::FIELD_LOAN_ACCOUNT => $loan->id]));
    }

    public function test_the_start_date_of_a_loan_cannot_move_after_its_repayments(): void
    {
        $loan = $this->makeLoan();
        $this->loanInvoice($this->makeAccount('Giro'), $loan, 10.0, 90.0, [['2026-02-01', 100.0]]);

        $this->assertSame('2026-02-01', AccountBookingRules::earliestBookingDate($loan->id));
        $this->assertRejected(Account::FIELD_START_DATE, fn () => $loan->update(['start_date' => '2026-03-01']));
    }

    public function test_an_unchanged_invoice_is_not_checked_again(): void
    {
        $loan = $this->makeLoan();
        $invoice = $this->loanInvoice($this->makeAccount('Giro'), $loan, 10.0, 90.0);
        $this->managementGroup->update(['kontosystem_enabled' => false]);

        $invoice->update(['description' => 'geändert']);

        $this->assertSame('geändert', $invoice->fresh()->description);
    }

    // --- Externe Sondertilgung -----------------------------------------------------------

    public function test_an_external_repayment_needs_a_loan(): void
    {
        $giro = $this->makeAccount('Giro');

        $this->assertRejected(LoanAccounts::FIELD_ACCOUNT, fn () => $giro->externalRepayments()->create(['repayment_date' => '2026-02-01', 'amount' => 100]));
    }

    public function test_an_external_repayment_needs_a_positive_amount(): void
    {
        $loan = $this->makeLoan();

        $this->assertRejected(AccountExternalRepayment::FIELD_AMOUNT, fn () => $loan->externalRepayments()->create(['repayment_date' => '2026-02-01', 'amount' => 0]));
    }

    public function test_an_external_repayment_is_not_before_the_start_of_the_loan(): void
    {
        $loan = $this->makeLoan();

        $this->assertRejected(AccountExternalRepayment::FIELD_REPAYMENT_DATE, fn () => $loan->externalRepayments()->create(['repayment_date' => '2025-12-31', 'amount' => 100]));
        $this->assertSame(0, AccountExternalRepayment::count());
    }

    // --- Kontoverlauf -------------------------------------------------------------------

    public function test_the_repayment_share_of_each_payment_is_credited_to_the_loan(): void
    {
        $giro = $this->makeAccount('Giro', 1000.0);
        $loan = $this->makeLoan();
        $invoice = $this->loanInvoice($giro, $loan, 20.0, 80.0, [['2026-02-01', 50.0], ['2026-03-01', 50.0]]);

        $this->assertSame([
            [self::START, AccountLedger::TYPE_INITIAL, 1000.0, 1000.0],
            ['2026-02-01', AccountLedger::TYPE_INVOICE_PAYMENT, -50.0, 950.0],
            ['2026-03-01', AccountLedger::TYPE_INVOICE_PAYMENT, -50.0, 900.0],
        ], $this->rows($giro));
        $this->assertSame([
            [self::START, AccountLedger::TYPE_INITIAL, -10000.0, -10000.0],
            ['2026-02-01', AccountLedger::TYPE_LOAN_REPAYMENT, 40.0, -9960.0],
            ['2026-03-01', AccountLedger::TYPE_LOAN_REPAYMENT, 40.0, -9920.0],
        ], $this->rows($loan));
        $this->assertSame($invoice->payments()->pluck('id')->all(), array_column(
            array_slice((new AccountLedger)->forAccounts(collect([$loan->fresh()]))[$loan->id]['entries'], 1),
            'id',
        ));
    }

    public function test_an_invoice_without_repayment_share_credits_nothing(): void
    {
        $giro = $this->makeAccount('Giro');
        $loan = $this->makeLoan();
        $this->loanInvoice($giro, $loan, 100.0, 0.0, [['2026-02-01', 100.0]]);

        $this->assertSame([[self::START, AccountLedger::TYPE_INITIAL, -10000.0, -10000.0]], $this->rows($loan));
    }

    public function test_a_subcategory_of_a_repayment_category_counts_as_repayment(): void
    {
        $this->category(self::REPAYMENT, true);
        $giro = $this->makeAccount('Giro');
        $loan = $this->makeLoan();
        $this->loanInvoice($giro, $loan, 10.0, 90.0, [['2026-02-01', 100.0]], self::REPAYMENT.CostCategory::SEPARATOR.'Sonder');

        $this->assertSame(['2026-02-01', AccountLedger::TYPE_LOAN_REPAYMENT, 90.0, -9910.0], $this->rows($loan)[1]);
    }

    public function test_an_external_repayment_credits_only_the_loan(): void
    {
        $loan = $this->makeLoan();
        $repayment = $loan->externalRepayments()->create(['repayment_date' => '2026-04-01', 'amount' => 2500, 'comment' => 'Zuschuss']);

        $this->assertSame(['2026-04-01', AccountLedger::TYPE_EXTERNAL_REPAYMENT, 2500.0, -7500.0], $this->rows($loan)[1]);

        $labels = (new AccountLedgerLabels)->for([['type' => AccountLedger::TYPE_EXTERNAL_REPAYMENT, 'id' => $repayment->id]], $loan);
        $this->assertSame([
            'label' => 'Sondertilgung (extern)', 'detail' => 'Zuschuss',
            'url' => route('external-repayments.edit', $repayment), 'edits' => true,
        ], $labels[AccountLedger::TYPE_EXTERNAL_REPAYMENT.':'.$repayment->id]);
    }

    public function test_a_loan_repayment_is_labelled_with_the_issuer_and_links_the_invoice(): void
    {
        $loan = $this->makeLoan();
        $invoice = $this->loanInvoice($this->makeAccount('Giro'), $loan, 10.0, 90.0, [['2026-02-01', 100.0]]);
        $invoice->update(['description' => 'Rate Februar']);
        $paymentId = $invoice->payments()->value('id');

        $labels = (new AccountLedgerLabels)->for([
            ['type' => AccountLedger::TYPE_LOAN_REPAYMENT, 'id' => $paymentId],
            ['type' => AccountLedger::TYPE_LOAN_REPAYMENT, 'id' => 0],
            ['type' => AccountLedger::TYPE_EXTERNAL_REPAYMENT, 'id' => 0],
        ], $loan);

        $this->assertSame([
            'label' => 'Tilgung: Bank', 'detail' => 'Rate Februar', 'url' => route('invoices.show', $invoice), 'edits' => false,
        ], $labels[AccountLedger::TYPE_LOAN_REPAYMENT.':'.$paymentId]);
        $this->assertSame(['label' => 'Tilgung', 'detail' => null, 'url' => null, 'edits' => false], $labels[AccountLedger::TYPE_LOAN_REPAYMENT.':0']);
        $this->assertSame(['label' => 'Sondertilgung (extern)', 'detail' => null, 'url' => null, 'edits' => true], $labels[AccountLedger::TYPE_EXTERNAL_REPAYMENT.':0']);
    }

    // --- Merkmal "Tilgung" einer Kategorie ------------------------------------------------

    public function test_subcategories_inherit_and_follow_the_loan_repayment_flag(): void
    {
        $main = $this->category('Darlehen', true);
        $sub = CostCategory::create(['name' => 'Darlehen::KfW', 'is_relevant_for_billing' => true, 'is_tax_relevant' => true, 'is_loan_repayment' => false]);

        $this->assertTrue($sub->fresh()->is_loan_repayment);

        $main->update(['is_loan_repayment' => false]);

        $this->assertFalse($sub->fresh()->is_loan_repayment);
    }

    public function test_a_main_category_created_after_its_subcategory_passes_on_only_the_flags_it_sets(): void
    {
        $sub = CostCategory::create(['name' => 'Kredit::Rate', 'is_relevant_for_billing' => true, 'is_tax_relevant' => true, 'is_loan_repayment' => false]);

        CostCategory::create(['name' => 'Kredit', 'is_loan_repayment' => true]);

        $this->assertSame([true, true, true], [$sub->fresh()->is_relevant_for_billing, $sub->fresh()->is_tax_relevant, $sub->fresh()->is_loan_repayment]);
    }
}
