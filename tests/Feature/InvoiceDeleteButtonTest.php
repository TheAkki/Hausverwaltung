<?php

// KI-generiert

namespace Tests\Feature;

use App\Enums\GroupRole;
use App\Models\FixedAsset;
use App\Models\Group;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\InvoiceReceipt;
use App\Models\User;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Accounts\AccountFixtures;
use Tests\TestCase;

/**
 * Knopf "Rechnung löschen" auf der Rechnungsseite: nur mit Schreibrecht sichtbar und
 * erlaubt; löscht die Rechnung samt Kostenzeilen, Zahlungen und Belegen, ein Anlagegut
 * mit der Rechnung als Beleg bleibt (ohne Beleg) erhalten.
 */
class InvoiceDeleteButtonTest extends TestCase
{
    use AccountFixtures, RefreshDatabase;

    private const RECEIPT_PATH = 'invoices/beleg.pdf';

    private InvoicePayment $payment;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->makeKontosystem();
        $this->payment = $this->bookedCost($this->makeAccount('Girokonto'), 250, '2026-01-15');
        $this->invoice = $this->payment->invoice;
        FileStorage::disk()->put(self::RECEIPT_PATH, 'PDF');
        $this->invoice->receipts()->create(['file_path' => self::RECEIPT_PATH, 'original_name' => 'beleg.pdf']);
    }

    // KI-generiert
    public function test_the_owner_sees_the_delete_button(): void
    {
        $this->actingAs($this->owner)->get(route('invoices.show', $this->invoice))
            ->assertOk()
            ->assertSee('data-invoice-delete', false)
            ->assertSee('action="'.route('invoices.destroy', $this->invoice).'"', false)
            ->assertSee('Rechnung löschen');
    }

    // KI-generiert
    public function test_deleting_removes_costs_payments_and_receipts_but_keeps_the_asset(): void
    {
        $asset = FixedAsset::create([
            'management_group_id' => $this->managementGroup->id, 'invoice_id' => $this->invoice->id,
            'type' => FixedAsset::TYPE_MOVABLE, 'description' => 'Gerät', 'acquisition_date' => '2026-01-01',
            'acquisition_cost' => 250, 'useful_life_years' => 5,
        ]);

        $this->actingAs($this->owner)->delete(route('invoices.destroy', $this->invoice))
            ->assertRedirect(route('invoices.index'));

        $this->assertModelMissing($this->invoice);
        $this->assertModelMissing($this->payment);
        $this->assertSame(0, $this->invoice->costs()->count());
        $this->assertSame(0, InvoiceReceipt::where('invoice_id', $this->invoice->id)->count());
        FileStorage::disk()->assertMissing(self::RECEIPT_PATH);
        $this->assertNull($asset->fresh()->invoice_id);
    }

    // KI-generiert
    public function test_a_viewer_neither_sees_the_button_nor_may_delete(): void
    {
        $viewer = User::factory()->create();
        Group::find($this->managementGroup->user_group_id)->users()->attach($viewer->id, ['role' => GroupRole::Viewer->value]);

        $this->actingAs($viewer)->get(route('invoices.show', $this->invoice))
            ->assertOk()
            ->assertDontSee('data-invoice-delete', false);

        $this->actingAs($viewer)->delete(route('invoices.destroy', $this->invoice))->assertForbidden();

        $this->assertModelExists($this->invoice);
        FileStorage::disk()->assertExists(self::RECEIPT_PATH);
    }

    // KI-generiert
    public function test_an_outsider_may_not_delete(): void
    {
        $this->actingAs(User::factory()->create())->delete(route('invoices.destroy', $this->invoice))->assertForbidden();

        $this->assertModelExists($this->invoice);
        $this->assertModelExists($this->payment);
    }
}
