<?php

// KI-generiert

namespace Tests\Feature\Api;

use App\Models\Account;
use App\Models\AccountExternalRepayment;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\Accounts\AccountLedger;
use App\Support\FileStorage;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * REST-API für Kredite (Konzept.md "### Kontosystem"): Kontoart, Darlehenskonto einer
 * Rechnung, Merkmal "Tilgung" einer Kategorie und externe Sondertilgungen mit Beleg –
 * dieselben Regeln wie Weboberfläche und Seeder.
 */
class LoanAccountsApiTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private const START = '2026-01-01';

    private User $user;

    private ManagementGroup $managementGroup;

    private Account $giro;

    private Account $loan;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-15');
        Storage::fake(FileStorage::diskName());
        $this->seed(CostCategorySeeder::class);
        $this->user = $this->apiUser();
        $this->managementGroup = $this->makeManagementGroup($this->user, kontosystem: true);
        $this->giro = $this->managementGroup->accounts()->create(['name' => 'Giro', 'start_date' => self::START, 'is_default' => true]);
        $this->loan = $this->managementGroup->accounts()->create(['name' => 'Darlehen', 'type' => Account::TYPE_LOAN, 'start_date' => self::START]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function category(string $name): CostCategory
    {
        return CostCategory::where('name', $name)->whereNull('user_group_id')->firstOrFail();
    }

    // --- Kontoart ---------------------------------------------------------------------

    public function test_an_account_is_created_and_updated_with_its_type(): void
    {
        $payload = ['management_group_id' => $this->managementGroup->id, 'name' => 'Partner', 'start_date' => self::START];

        $this->postJson(route('api.accounts.store'), [...$payload, 'type' => 'sparbuch'])->assertJsonValidationErrors('type');
        $id = $this->postJson(route('api.accounts.store'), [...$payload, 'type' => Account::TYPE_CONTRIBUTION])
            ->assertCreated()->assertJsonPath('type', Account::TYPE_CONTRIBUTION)->json('id');
        $bank = $this->postJson(route('api.accounts.store'), [...$payload, 'name' => 'Zweitkonto'])->assertCreated()->json('id');
        $this->assertSame(Account::TYPE_BANK, Account::find($bank)->type);

        $this->putJson(route('api.accounts.update', $id), ['name' => 'Partner', 'start_date' => self::START])
            ->assertOk()->assertJsonPath('type', Account::TYPE_CONTRIBUTION);
        $this->putJson(route('api.accounts.update', $id), ['name' => 'Partner', 'start_date' => self::START, 'type' => Account::TYPE_LOAN])
            ->assertOk()->assertJsonPath('type', Account::TYPE_LOAN);
    }

    // --- Merkmal "Tilgung" -------------------------------------------------------------------

    public function test_a_category_is_created_and_updated_with_the_loan_repayment_flag(): void
    {
        $this->assertTrue($this->category('Tilgung')->is_loan_repayment);
        $this->assertFalse($this->category('Zinsen')->is_loan_repayment);

        $id = $this->postJson(route('api.cost-categories.store'), [
            'user_group_id' => $this->groupOf($this->user)->id, 'name' => 'Sondertilgung', 'is_loan_repayment' => true,
        ])->assertCreated()->assertJsonPath('is_loan_repayment', true)->json('id');

        $this->putJson(route('api.cost-categories.update', $id), ['is_relevant_for_billing' => false])->assertOk()->assertJsonPath('is_loan_repayment', true);
        $this->putJson(route('api.cost-categories.update', $id), ['is_loan_repayment' => false])->assertOk()->assertJsonPath('is_loan_repayment', false);
        $this->putJson(route('api.cost-categories.update', $id), ['is_loan_repayment' => 'vielleicht'])->assertJsonValidationErrors('is_loan_repayment');
    }

    // --- Darlehenskonto einer Rechnung ----------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function rate(array $overrides = []): array
    {
        return [
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id,
            'invoice_date' => '2026-02-01',
            'booking_date' => '2026-02-03',
            'periodicity' => 'once',
            'amount' => 100,
            'costable' => "management_group:{$this->managementGroup->id}",
            'allocations' => [
                ['cost_category_id' => $this->category('Zinsen')->id, 'amount' => 30],
                ['cost_category_id' => $this->category('Tilgung')->id, 'amount' => 70],
            ],
            'loan_account_id' => $this->loan->id,
            ...$overrides,
        ];
    }

    public function test_an_invoice_with_allocations_credits_its_repayment_share_to_the_loan(): void
    {
        $id = $this->postJson(route('api.invoices.store'), $this->rate())->assertCreated()->assertJsonPath('loan_account_id', $this->loan->id)->json('id');

        $ledger = (new AccountLedger)->forAccounts(collect([$this->loan->fresh()]))[$this->loan->id];
        $this->assertSame(['2026-02-03', AccountLedger::TYPE_LOAN_REPAYMENT, 70.0], [
            $ledger['entries'][1]['date'], $ledger['entries'][1]['type'], $ledger['entries'][1]['amount'],
        ]);
        $this->assertSame($this->giro->id, Invoice::find($id)->payments()->value('account_id'));
    }

    public function test_a_simple_invoice_keeps_its_loan_account(): void
    {
        $this->postJson(route('api.invoices.store'), [
            ...collect($this->rate())->except('allocations')->all(),
            'billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id,
            'cost_category_id' => $this->category('Tilgung')->id,
        ])->assertCreated()->assertJsonPath('loan_account_id', $this->loan->id);
    }

    public function test_an_invoice_paid_from_its_loan_account_is_rejected_completely(): void
    {
        $this->postJson(route('api.invoices.store'), $this->rate(['account_id' => $this->loan->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('account_id');

        $this->assertSame(0, Invoice::count());
    }

    public function test_a_loan_account_that_is_no_loan_or_foreign_is_rejected(): void
    {
        $this->postJson(route('api.invoices.store'), $this->rate(['loan_account_id' => $this->giro->id]))->assertJsonValidationErrors('loan_account_id');
        $this->postJson(route('api.invoices.store'), $this->rate(['loan_account_id' => 'abc']))->assertJsonValidationErrors('loan_account_id');

        $foreign = $this->makeManagementGroup(User::factory()->create(), kontosystem: true)->accounts()->create([
            'name' => 'Fremd', 'type' => Account::TYPE_LOAN, 'start_date' => self::START,
        ]);
        $this->postJson(route('api.invoices.store'), $this->rate(['loan_account_id' => $foreign->id]))->assertJsonValidationErrors('loan_account_id');
    }

    public function test_the_loan_account_of_an_invoice_can_be_changed_and_removed(): void
    {
        $id = $this->postJson(route('api.invoices.store'), $this->rate(['loan_account_id' => null]))->assertCreated()->json('id');
        $update = ['invoice_issuer_id' => Invoice::find($id)->invoice_issuer_id, 'amount' => 100, 'invoice_date' => '2026-02-01'];

        $this->putJson(route('api.invoices.update', $id), [...$update, 'loan_account_id' => $this->loan->id])->assertOk()->assertJsonPath('loan_account_id', $this->loan->id);
        $this->putJson(route('api.invoices.update', $id), $update)->assertOk()->assertJsonPath('loan_account_id', $this->loan->id);
        $this->putJson(route('api.invoices.update', $id), [...$update, 'loan_account_id' => null])->assertOk()->assertJsonPath('loan_account_id', null);
    }

    // --- Externe Sondertilgungen ---------------------------------------------------------------

    public function test_external_repayments_can_be_created_updated_and_deleted_with_receipt(): void
    {
        $id = $this->postJson(route('api.external-repayments.store', $this->loan), [
            'repayment_date' => '2026-04-01', 'amount' => 2500, 'comment' => 'Zuschuss',
        ])->assertCreated()->assertJsonPath('comment', 'Zuschuss')->json('id');

        $this->getJson(route('api.management-groups.show', $this->managementGroup))
            ->assertOk()->assertJsonPath('accounts.1.external_repayments.0.id', $id);

        $this->putJson(route('api.external-repayments.update', $id), ['repayment_date' => '2026-04-02', 'amount' => 2000])
            ->assertOk()->assertJsonPath('amount', '2000.00')->assertJsonPath('comment', null);

        $this->post(route('api.external-repayments.file.store', $id), ['file' => UploadedFile::fake()->create('zuschuss.pdf', 1, 'application/pdf')])
            ->assertOk()->assertJsonPath('file_original_name', 'zuschuss.pdf');
        $this->get(route('api.external-repayments.file.show', $id))->assertOk();
        $this->deleteJson(route('api.external-repayments.file.destroy', $id))->assertOk()->assertJsonPath('file_path', null);

        $this->deleteJson(route('api.external-repayments.destroy', $id))->assertNoContent();
        $this->assertSame(0, AccountExternalRepayment::count());
    }

    public function test_invalid_external_repayments_are_rejected(): void
    {
        $this->postJson(route('api.external-repayments.store', $this->giro), ['repayment_date' => '2026-04-01', 'amount' => 10])
            ->assertJsonValidationErrors('account_id');
        $this->postJson(route('api.external-repayments.store', $this->loan), ['repayment_date' => '2026-04-01', 'amount' => -1])
            ->assertJsonValidationErrors('amount');
        $this->postJson(route('api.external-repayments.store', $this->loan), ['repayment_date' => '2025-04-01', 'amount' => 10])
            ->assertJsonValidationErrors('repayment_date');
        $this->postJson(route('api.external-repayments.store', $this->loan), ['amount' => 10])->assertJsonValidationErrors('repayment_date');
    }

    public function test_foreign_external_repayments_are_inaccessible(): void
    {
        $repayment = $this->loan->externalRepayments()->create(['repayment_date' => '2026-04-01', 'amount' => 10]);
        $this->apiUser();

        $this->putJson(route('api.external-repayments.update', $repayment), ['repayment_date' => '2026-04-01', 'amount' => 5])->assertForbidden();
        $this->deleteJson(route('api.external-repayments.destroy', $repayment))->assertForbidden();
        $this->postJson(route('api.external-repayments.store', $this->loan), ['repayment_date' => '2026-04-01', 'amount' => 5])->assertForbidden();
        $this->get(route('api.external-repayments.file.show', $repayment))->assertForbidden();
    }

    // --- Berichte ----------------------------------------------------------------------------

    public function test_reports_name_the_account_type_and_the_repayments(): void
    {
        $this->loan->externalRepayments()->create(['repayment_date' => '2026-04-01', 'amount' => 100]);

        $this->getJson(route('api.reports.account-overview', [$this->managementGroup, 'year' => 2026]))
            ->assertOk()->assertJsonPath('rows.1.account.type', Account::TYPE_LOAN)->assertJsonPath('typeTotals.1.label', 'Kredit');
        $this->getJson(route('api.reports.annual-statement', [$this->managementGroup, 'year' => 2026]))
            ->assertOk()->assertJsonPath('repayments.rows.1.amount', 100)->assertJsonPath('accounts.externalRepayments', 100);
    }
}
