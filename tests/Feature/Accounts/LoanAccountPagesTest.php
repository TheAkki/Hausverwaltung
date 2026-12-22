<?php

// KI-generiert

namespace Tests\Feature\Accounts;

use App\Models\Account;
use App\Models\AccountExternalRepayment;
use App\Models\CostCategory;
use App\Models\Group;
use App\Models\Invoice;
use App\Models\User;
use App\Services\RecordReceipt;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Weboberfläche für Kredite (Konzept.md "### Kontosystem"): Kontoart im Kontoformular,
 * externe Sondertilgungen auf der Feinübersicht eines Kredits, Darlehenskonto im
 * Rechnungsformular und das Merkmal "Tilgung" der Kategorien.
 */
class LoanAccountPagesTest extends TestCase
{
    use AccountFixtures, LoanFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->makeKontosystem();
    }

    private function viewer(): User
    {
        $viewer = User::factory()->create();
        Group::find($this->managementGroup->user_group_id)->users()->attach($viewer->id, ['role' => 'viewer']);

        return $viewer;
    }

    private function receipt(): UploadedFile
    {
        return UploadedFile::fake()->create('zuschuss.pdf', 1, 'application/pdf');
    }

    // --- Kontoart -------------------------------------------------------------------------

    public function test_an_account_is_created_and_edited_with_its_type(): void
    {
        $this->actingAs($this->owner)->get(route('accounts.create', ['management_group_id' => $this->managementGroup->id]))
            ->assertOk()->assertSee('name="type"', false)->assertSee('Kredit');

        $this->actingAs($this->owner)->post(route('accounts.store'), [
            'management_group_id' => $this->managementGroup->id, 'name' => 'Darlehen', 'type' => Account::TYPE_LOAN,
            'start_date' => self::START, 'initial_balance' => '-5000',
        ])->assertRedirect();
        $account = Account::where('name', 'Darlehen')->sole();
        $this->assertSame(Account::TYPE_LOAN, $account->type);

        $this->actingAs($this->owner)->get(route('accounts.edit', $account))->assertOk()->assertSee('value="loan" selected', false);
        $this->actingAs($this->owner)->put(route('accounts.update', $account), [
            'name' => 'Darlehen', 'type' => Account::TYPE_CONTRIBUTION, 'start_date' => self::START,
        ])->assertRedirect();
        $this->assertSame(Account::TYPE_CONTRIBUTION, $account->fresh()->type);
    }

    public function test_an_update_without_type_keeps_it_and_an_unknown_type_is_rejected(): void
    {
        $loan = $this->makeLoan();

        $this->actingAs($this->owner)->put(route('accounts.update', $loan), ['name' => 'Neu', 'start_date' => self::START])->assertRedirect();
        $this->assertSame([Account::TYPE_LOAN, 'Neu'], [$loan->fresh()->type, $loan->fresh()->name]);

        $this->actingAs($this->owner)->put(route('accounts.update', $loan), ['name' => 'Neu', 'type' => 'sparbuch', 'start_date' => self::START])
            ->assertSessionHasErrors('type');
    }

    public function test_changing_the_type_of_a_referenced_loan_is_a_validation_error(): void
    {
        $loan = $this->makeLoan();
        $loan->externalRepayments()->create(['repayment_date' => '2026-02-01', 'amount' => 10]);

        $this->actingAs($this->owner)->put(route('accounts.update', $loan), ['name' => 'Darlehen', 'type' => Account::TYPE_BANK, 'start_date' => self::START])
            ->assertSessionHasErrors('type');
    }

    public function test_the_management_group_lists_the_account_type(): void
    {
        $loan = $this->makeLoan();

        $this->actingAs($this->owner)->get(route('management-groups.show', $this->managementGroup))
            ->assertOk()->assertSee('data-account-type="'.$loan->id.'"', false)->assertSee('Kredit');
    }

    // --- Externe Sondertilgungen ------------------------------------------------------------

    public function test_only_a_loan_shows_the_external_repayments(): void
    {
        $giro = $this->makeAccount('Giro');
        $loan = $this->makeLoan();

        $this->actingAs($this->owner)->get(route('accounts.show', $giro))->assertOk()->assertDontSee('data-external-repayments', false);
        $this->actingAs($this->owner)->get(route('accounts.show', $loan))->assertOk()
            ->assertSee('data-external-repayments', false)->assertSee('Noch keine externen Sondertilgungen.')
            ->assertSee(route('external-repayments.store', $loan), false);
    }

    public function test_an_external_repayment_is_created_with_receipt_edited_and_deleted(): void
    {
        $loan = $this->makeLoan();

        $this->actingAs($this->owner)->post(route('external-repayments.store', $loan), [
            'repayment_date' => '2026-03-15', 'amount' => '1.250,50', 'comment' => 'Zuschuss', 'file' => $this->receipt(),
        ])->assertRedirect(route('accounts.show', $loan));
        $repayment = AccountExternalRepayment::sole();
        $this->assertSame(['2026-03-15', '1250.50', 'Zuschuss', 'zuschuss.pdf'], [
            $repayment->repayment_date->toDateString(), $repayment->amount, $repayment->comment, $repayment->file_original_name,
        ]);

        $this->actingAs($this->owner)->get(route('accounts.show', ['account' => $loan, 'from' => '2026-01-01', 'to' => '2026-12-31']))
            ->assertOk()->assertSee('Sondertilgung (extern)')->assertSee(route('external-repayments.edit', $repayment), false)
            ->assertSee(route('files.external-repayment', $repayment), false);
        $this->actingAs($this->owner)->get(route('external-repayments.edit', $repayment))->assertOk()->assertSee('Zuschuss');
        $this->actingAs($this->owner)->get(route('files.external-repayment', $repayment))->assertOk();

        $this->actingAs($this->owner)->put(route('external-repayments.update', $repayment), [
            'repayment_date' => '2026-03-16', 'amount' => '100', 'comment' => '', RecordReceipt::FIELD_REMOVE => '1',
        ])->assertRedirect(route('accounts.show', $loan));
        $repayment->refresh();
        $this->assertSame(['2026-03-16', '100.00', null, null], [$repayment->repayment_date->toDateString(), $repayment->amount, $repayment->comment, $repayment->file_path]);

        $this->actingAs($this->owner)->post(route('external-repayments.file.store', $repayment), ['file' => $this->receipt()])->assertRedirect();
        $path = $repayment->fresh()->file_path;
        Storage::disk(FileStorage::diskName())->assertExists($path);
        $this->actingAs($this->owner)->delete(route('external-repayments.file.destroy', $repayment))->assertRedirect();
        Storage::disk(FileStorage::diskName())->assertMissing($path);

        $this->actingAs($this->owner)->post(route('external-repayments.file.store', $repayment), ['file' => $this->receipt()]);
        $path = $repayment->fresh()->file_path;
        $this->actingAs($this->owner)->delete(route('external-repayments.destroy', $repayment))->assertRedirect(route('accounts.show', $loan));
        $this->assertSame(0, AccountExternalRepayment::count());
        Storage::disk(FileStorage::diskName())->assertMissing($path);
    }

    public function test_invalid_external_repayments_are_rejected(): void
    {
        $giro = $this->makeAccount('Giro');
        $loan = $this->makeLoan();

        $this->actingAs($this->owner)->post(route('external-repayments.store', $giro), ['repayment_date' => '2026-03-15', 'amount' => '10'])
            ->assertSessionHasErrors('account_id');
        $this->actingAs($this->owner)->post(route('external-repayments.store', $loan), ['repayment_date' => '2026-03-15', 'amount' => '0'])
            ->assertSessionHasErrors('amount');
        $this->actingAs($this->owner)->post(route('external-repayments.store', $loan), ['repayment_date' => '2025-03-15', 'amount' => '10'])
            ->assertSessionHasErrors('repayment_date');
        $this->assertSame(0, AccountExternalRepayment::count());
    }

    public function test_viewers_see_but_cannot_change_external_repayments(): void
    {
        $loan = $this->makeLoan();
        $repayment = $loan->externalRepayments()->create(['repayment_date' => '2026-02-01', 'amount' => 10]);
        app(RecordReceipt::class)->attach($repayment, $this->receipt(), 'zuschuss.pdf');
        $viewer = $this->viewer();

        $this->actingAs($viewer)->get(route('accounts.show', $loan))->assertOk()
            ->assertSee('data-external-repayments', false)->assertDontSee(route('external-repayments.store', $loan), false);
        $this->actingAs($viewer)->get(route('files.external-repayment', $repayment))->assertOk();
        $this->actingAs($viewer)->post(route('external-repayments.store', $loan), ['repayment_date' => '2026-03-15', 'amount' => '10'])->assertForbidden();
        $this->actingAs($viewer)->get(route('external-repayments.edit', $repayment))->assertForbidden();
        $this->actingAs($viewer)->delete(route('external-repayments.file.destroy', $repayment))->assertForbidden();
        $this->actingAs($viewer)->post(route('external-repayments.file.store', $repayment), ['file' => $this->receipt()])->assertForbidden();
    }

    public function test_strangers_and_groups_without_kontosystem_get_no_access(): void
    {
        $loan = $this->makeLoan();
        $repayment = $loan->externalRepayments()->create(['repayment_date' => '2026-02-01', 'amount' => 10]);
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->get(route('external-repayments.edit', $repayment))->assertForbidden();
        $this->actingAs($stranger)->put(route('external-repayments.update', $repayment), ['repayment_date' => '2026-02-01', 'amount' => '5'])->assertForbidden();
        $this->actingAs($stranger)->delete(route('external-repayments.destroy', $repayment))->assertForbidden();
        $this->actingAs($stranger)->get(route('files.external-repayment', $repayment))->assertForbidden();

        $this->managementGroup->update(['kontosystem_enabled' => false]);
        $this->actingAs($this->owner)->get(route('external-repayments.edit', $repayment))->assertNotFound();
        $this->actingAs($this->owner)->post(route('external-repayments.store', $loan), ['repayment_date' => '2026-03-15', 'amount' => '10'])->assertNotFound();
    }

    // --- Darlehenskonto im Rechnungsformular -------------------------------------------------

    public function test_the_invoice_form_offers_the_loans_of_each_management_group(): void
    {
        $loan = $this->makeLoan('Hauskredit');

        $this->actingAs($this->owner)->get(route('invoices.create', ['costable' => 'management_group:'.$this->managementGroup->id]))
            ->assertOk()->assertSee('name="loan_account_id"', false)->assertSee('Hauskredit');
    }

    public function test_the_invoice_form_has_no_loan_select_without_loans(): void
    {
        $this->makeAccount('Giro');

        $this->actingAs($this->owner)->get(route('invoices.create'))->assertOk()->assertDontSee('name="loan_account_id"', false);
    }

    public function test_an_invoice_is_created_and_updated_with_its_loan_account(): void
    {
        $loan = $this->makeLoan();
        $other = $this->makeLoan('Zweitkredit');
        $category = $this->category(self::REPAYMENT, true);
        $interval = $this->managementGroup->billingIntervals()->first();

        $this->actingAs($this->owner)->post(route('invoices.store'), [
            'invoice_issuer_id' => $this->loanInvoice($this->makeAccount('Giro'), null, 1.0, 1.0)->invoice_issuer_id,
            'invoice_date' => self::START, 'amount' => '100', 'periodicity' => Invoice::PERIODICITY_ONCE,
            'costable' => 'management_group:'.$this->managementGroup->id, 'billing_interval_id' => $interval->id,
            'cost_category_id' => $category->id, 'description' => 'Rate', 'loan_account_id' => $loan->id,
        ])->assertRedirect();
        $invoice = Invoice::where('description', 'Rate')->sole();
        $this->assertSame($loan->id, $invoice->loan_account_id);

        $this->actingAs($this->owner)->get(route('invoices.edit', $invoice))->assertOk()
            ->assertSee('value="'.$loan->id.'" selected', false)->assertSee('Zweitkredit');

        $update = ['invoice_issuer_id' => $invoice->invoice_issuer_id, 'amount' => '100', 'invoice_date' => self::START];
        $this->actingAs($this->owner)->put(route('invoices.update', $invoice), [...$update, 'loan_account_id' => $other->id])->assertRedirect();
        $this->assertSame($other->id, $invoice->fresh()->loan_account_id);

        $this->actingAs($this->owner)->put(route('invoices.update', $invoice), $update)->assertRedirect();
        $this->assertSame($other->id, $invoice->fresh()->loan_account_id);

        $this->actingAs($this->owner)->put(route('invoices.update', $invoice), [...$update, 'loan_account_id' => ''])->assertRedirect();
        $this->assertNull($invoice->fresh()->loan_account_id);

        $this->actingAs($this->owner)->put(route('invoices.update', $invoice), [...$update, 'loan_account_id' => $this->makeAccount('Kasse')->id])
            ->assertSessionHasErrors('loan_account_id');
    }

    public function test_the_edit_form_keeps_a_stored_loan_account_of_a_disabled_kontosystem(): void
    {
        $loan = $this->makeLoan('Altkredit');
        $invoice = $this->loanInvoice($this->makeAccount('Giro'), $loan, 1.0, 1.0);
        $this->managementGroup->update(['kontosystem_enabled' => false]);

        $this->actingAs($this->owner)->get(route('invoices.edit', $invoice))->assertOk()
            ->assertSee('value="'.$loan->id.'" selected', false)->assertSee('Altkredit');
    }

    // --- Merkmal "Tilgung" einer Kategorie -----------------------------------------------------

    public function test_a_category_is_created_and_toggled_as_loan_repayment(): void
    {
        $groupId = $this->managementGroup->user_group_id;

        $this->actingAs($this->owner)->get(route('cost-categories.create'))->assertOk()->assertSee('name="is_loan_repayment"', false);
        $this->actingAs($this->owner)->post(route('cost-categories.store'), [
            'user_group_id' => $groupId, 'name' => 'Sondertilgung', 'is_relevant_for_billing' => '0', 'is_tax_relevant' => '0', 'is_loan_repayment' => '1',
        ])->assertRedirect();
        $category = CostCategory::where('name', 'Sondertilgung')->sole();
        $this->assertTrue($category->is_loan_repayment);

        $this->actingAs($this->owner)->get(route('cost-categories.index'))->assertOk()->assertSee('data-loan-repayment="'.$category->id.'"', false);

        // Die Schalter der übrigen Merkmale senden "Tilgung" nicht mit – es bleibt.
        $this->actingAs($this->owner)->patch(route('cost-categories.update', $category), ['is_relevant_for_billing' => '1', 'is_tax_relevant' => '0'])->assertRedirect();
        $this->assertTrue($category->fresh()->is_loan_repayment);

        $this->actingAs($this->owner)->patch(route('cost-categories.update', $category), [
            'is_relevant_for_billing' => '1', 'is_tax_relevant' => '0', 'is_loan_repayment' => '0',
        ])->assertRedirect();
        $this->assertFalse($category->fresh()->is_loan_repayment);
    }
}
