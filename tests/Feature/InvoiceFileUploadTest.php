<?php

namespace Tests\Feature;

use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\InvoiceReceipts;
use App\Support\FileStorage;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class InvoiceFileUploadTest extends TestCase
{
    use RefreshDatabase;

    // KI-generiert
    public function test_several_files_can_be_attached_when_creating_an_invoice(): void
    {
        Storage::fake(FileStorage::diskName());
        $this->seed(CostCategorySeeder::class);

        $user = User::factory()->create();
        $group = $user->groups()->first();

        $managementGroup = ManagementGroup::create(['description' => 'MG', 'user_group_id' => $group->id]);
        $managementUnit = $managementGroup->managementUnits()->create([
            'street' => 'Teststr 1', 'postal_code' => '11111', 'city' => 'Teststadt',
        ]);
        $billingInterval = $managementGroup->billingIntervals()->first();
        $issuer = InvoiceIssuer::create(['user_group_id' => $group->id, 'name' => 'Stadtwerke', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $category = CostCategory::first();

        $response = $this->actingAs($user)->post('/invoices', [
            'invoice_issuer_id' => $issuer->id,
            'invoice_date' => '2026-06-15',
            'amount' => 150,
            'periodicity' => 'once',
            'costable' => "management_unit:{$managementUnit->id}",
            'billing_interval_id' => $billingInterval->id,
            'cost_category_id' => $category->id,
            InvoiceReceipts::FIELD_FILES => [
                UploadedFile::fake()->create('rechnung.pdf', 50, 'application/pdf'),
                UploadedFile::fake()->create('gutschrift.pdf', 20, 'application/pdf'),
            ],
        ]);

        $invoice = Invoice::first();
        $response->assertRedirect(route('invoices.show', $invoice));

        $this->assertSame(['rechnung.pdf', 'gutschrift.pdf'], $invoice->receipts->pluck('original_name')->all());
        $invoice->receipts->each(fn ($receipt) => FileStorage::disk()->assertExists($receipt->file_path));
    }

    // KI-generiert
    public function test_uploading_on_edit_adds_a_receipt_and_ticked_ones_are_removed(): void
    {
        Storage::fake(FileStorage::diskName());
        [$user, $issuer, $invoice] = $this->invoiceWithReceipt();
        $old = $invoice->receipts()->sole();

        $this->update($user, $issuer, $invoice, [InvoiceReceipts::FIELD_FILES => [UploadedFile::fake()->create('neu.pdf', 10, 'application/pdf')]]);

        $this->assertSame(['alt.pdf', 'neu.pdf'], $invoice->receipts()->pluck('original_name')->all());
        FileStorage::disk()->assertExists($old->file_path);

        $this->update($user, $issuer, $invoice, [InvoiceReceipts::FIELD_REMOVE => [$old->id]]);

        $this->assertSame(['neu.pdf'], $invoice->receipts()->pluck('original_name')->all());
        FileStorage::disk()->assertMissing($old->file_path);
    }

    // KI-generiert
    public function test_receipts_of_another_invoice_cannot_be_removed_through_this_one(): void
    {
        Storage::fake(FileStorage::diskName());
        [$user, $issuer, $invoice] = $this->invoiceWithReceipt();
        [, , $other] = $this->invoiceWithReceipt($user);
        $foreign = $other->receipts()->sole();

        $this->update($user, $issuer, $invoice, [InvoiceReceipts::FIELD_REMOVE => [$foreign->id]]);

        $this->assertModelExists($foreign);
        FileStorage::disk()->assertExists($foreign->file_path);
    }

    // KI-generiert
    public function test_too_many_files_at_once_and_invalid_types_are_rejected(): void
    {
        Storage::fake(FileStorage::diskName());
        [$user, $issuer, $invoice] = $this->invoiceWithReceipt();
        $tooMany = array_map(
            fn ($i) => UploadedFile::fake()->create("b{$i}.pdf", 1, 'application/pdf'),
            range(1, InvoiceReceipts::MAX_FILES_PER_UPLOAD + 1),
        );

        $this->update($user, $issuer, $invoice, [InvoiceReceipts::FIELD_FILES => $tooMany])
            ->assertSessionHasErrors(InvoiceReceipts::FIELD_FILES);
        $this->update($user, $issuer, $invoice, [InvoiceReceipts::FIELD_FILES => [UploadedFile::fake()->create('x.exe', 1)]])
            ->assertSessionHasErrors(InvoiceReceipts::FIELD_FILES.'.0');
        $this->update($user, $issuer, $invoice, [InvoiceReceipts::FIELD_REMOVE => ['abc']])
            ->assertSessionHasErrors(InvoiceReceipts::FIELD_REMOVE.'.0');

        $this->assertSame(['alt.pdf'], $invoice->receipts()->pluck('original_name')->all());
    }

    // KI-generiert
    public function test_deleting_an_invoice_removes_all_its_receipt_files(): void
    {
        Storage::fake(FileStorage::diskName());
        [$user, , $invoice] = $this->invoiceWithReceipt();
        $second = app(InvoiceReceipts::class)->attach($invoice, UploadedFile::fake()->create('zwei.pdf', 1), 'zwei.pdf');
        $paths = $invoice->receipts()->pluck('file_path')->all();

        $this->actingAs($user)->delete(route('invoices.destroy', $invoice));

        $this->assertModelMissing($second);
        foreach ($paths as $path) {
            FileStorage::disk()->assertMissing($path);
        }
    }

    /**
     * @return array{0: User, 1: InvoiceIssuer, 2: Invoice}
     */
    private function invoiceWithReceipt(?User $user = null): array
    {
        $user ??= User::factory()->create();
        $group = $user->groups()->first();
        $managementGroup = ManagementGroup::create(['description' => 'Beleg Gruppe', 'user_group_id' => $group->id]);
        $issuer = InvoiceIssuer::create(['user_group_id' => $group->id, 'name' => 'Stadtwerke', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);

        $invoice = Invoice::create([
            'invoice_issuer_id' => $issuer->id,
            'costable_type' => $managementGroup->getMorphClass(),
            'costable_id' => $managementGroup->id,
            'invoice_date' => '2026-06-15',
            'amount' => 150,
            'periodicity' => 'once',
        ]);
        app(InvoiceReceipts::class)->attach($invoice, UploadedFile::fake()->create('alt.pdf', 10), 'alt.pdf');

        return [$user, $issuer, $invoice];
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function update(User $user, InvoiceIssuer $issuer, Invoice $invoice, array $fields): TestResponse
    {
        return $this->actingAs($user)->put(route('invoices.update', $invoice), [
            'invoice_issuer_id' => $issuer->id,
            'invoice_date' => '2026-06-15',
            'amount' => 150,
            ...$fields,
        ]);
    }
}
