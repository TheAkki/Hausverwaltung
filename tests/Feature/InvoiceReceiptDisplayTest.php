<?php

// KI-generiert

namespace Tests\Feature;

use App\Http\Controllers\FileDownloadController;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\ManagementGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Die Belege einer Rechnung stehen auf der Detailseite deutlich sichtbar, je Beleg mit
 * "Öffnen" (neuer Tab) und "Herunterladen" (Original-Dateiname); ohne Beleg ein
 * Hinweis mit Link zum Hochladen. Die Bearbeitungsseite zeigt vorhandene Belege genauso
 * deutlich, je Beleg mit "Entfernen", und nimmt mehrere neue Dateien an; das Datum in
 * der Rechnungsliste eines Mietvertrags führt zur Detailseite.
 */
class InvoiceReceiptDisplayTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    /**
     * @param  array<string, ?string>  $receipts  Speicherpfad => Originalname
     */
    private function invoice(array $receipts = []): Invoice
    {
        $group = $this->user->groups()->first();
        $managementGroup = ManagementGroup::create(['description' => 'MG', 'user_group_id' => $group->id]);
        $issuer = InvoiceIssuer::create(['user_group_id' => $group->id, 'name' => 'Versicherung', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);

        $invoice = Invoice::create([
            'invoice_issuer_id' => $issuer->id,
            'costable_type' => $managementGroup->getMorphClass(),
            'costable_id' => $managementGroup->id,
            'invoice_date' => '2026-01-01',
            'amount' => 100,
            'periodicity' => 'once',
        ]);

        foreach ($receipts as $path => $originalName) {
            $invoice->receipts()->create(['file_path' => $path, 'original_name' => $originalName]);
        }

        return $invoice;
    }

    // KI-generiert
    public function test_an_attached_receipt_can_be_opened_and_downloaded(): void
    {
        $invoice = $this->invoice(['invoices/abc.pdf' => 'Rechnung Concordia.pdf']);
        $receipt = $invoice->receipts()->sole();
        $openUrl = route('files.invoice-receipt', [$receipt, FileDownloadController::INLINE => 1]);

        // Links auf die geschützte Download-Route, nicht auf /storage (KI-generiert).
        $this->actingAs($this->user)->get(route('invoices.show', $invoice))
            ->assertOk()
            ->assertSee('data-receipt', false)
            ->assertSee('Rechnung Concordia.pdf')
            ->assertSee('href="'.e($openUrl).'" target="_blank" rel="noopener"', false)
            ->assertSee('href="'.route('files.invoice-receipt', $receipt).'"', false)
            ->assertDontSee('/storage/invoices', false)
            ->assertSee('Öffnen')
            ->assertSee('Herunterladen')
            ->assertDontSee('data-receipt-remove', false)
            ->assertDontSee('Kein Beleg hinterlegt.');
    }

    // KI-generiert
    public function test_several_receipts_are_listed_each_with_its_own_links(): void
    {
        $invoice = $this->invoice(['invoices/a.pdf' => 'Rechnung.pdf', 'invoices/b.pdf' => 'Gutschrift.pdf']);
        [$first, $second] = $invoice->receipts->all();

        $this->actingAs($this->user)->get(route('invoices.show', $invoice))
            ->assertOk()
            ->assertSee('Belege (2)')
            ->assertSeeInOrder(['Rechnung.pdf', 'Gutschrift.pdf'])
            ->assertSee('href="'.route('files.invoice-receipt', $first).'"', false)
            ->assertSee('href="'.route('files.invoice-receipt', $second).'"', false);
    }

    // KI-generiert
    public function test_without_original_name_the_stored_file_name_is_shown(): void
    {
        $invoice = $this->invoice(['invoices/abc.pdf' => null]);

        $this->actingAs($this->user)->get(route('invoices.show', $invoice))
            ->assertOk()
            ->assertSee('abc.pdf');
    }

    // KI-generiert
    public function test_without_receipt_a_hint_links_to_the_upload(): void
    {
        $invoice = $this->invoice();

        $this->actingAs($this->user)->get(route('invoices.show', $invoice))
            ->assertOk()
            ->assertSee('Kein Beleg hinterlegt.')
            ->assertSee('href="'.route('invoices.edit', $invoice).'"', false)
            ->assertDontSee('Herunterladen');
    }

    // KI-generiert
    public function test_the_receipt_box_is_translated(): void
    {
        $invoice = $this->invoice(['invoices/abc.pdf' => 'beleg.pdf', 'invoices/def.pdf' => 'zwei.pdf']);

        $this->actingAs($this->user)->withSession(['locale' => 'en'])->get(route('invoices.show', $invoice))
            ->assertOk()
            ->assertSee('Receipts (2)')
            ->assertSee('Download');
    }

    // KI-generiert
    public function test_the_edit_page_shows_the_receipt_as_clearly_as_the_detail_page(): void
    {
        $invoice = $this->invoice(['invoices/abc.pdf' => 'Rechnung Concordia.pdf']);
        $receipt = $invoice->receipts()->sole();
        $openUrl = route('files.invoice-receipt', [$receipt, FileDownloadController::INLINE => 1]);

        $this->actingAs($this->user)->get(route('invoices.edit', $invoice))
            ->assertOk()
            ->assertSee('data-receipt', false)
            ->assertSee('Rechnung Concordia.pdf')
            ->assertSee('href="'.e($openUrl).'" target="_blank" rel="noopener"', false)
            ->assertSee('href="'.route('files.invoice-receipt', $receipt).'"', false)
            ->assertSee('Öffnen')
            ->assertSee('Herunterladen')
            ->assertSee('name="remove_receipts[]" value="'.$receipt->id.'"', false)
            ->assertSee('Neu hochgeladene Dateien kommen als weitere Belege hinzu.')
            ->assertSee('id="files" name="files[]" type="file" multiple', false);
    }

    // KI-generiert
    public function test_the_edit_page_without_receipt_offers_only_the_upload_field(): void
    {
        $invoice = $this->invoice();

        $this->actingAs($this->user)->get(route('invoices.edit', $invoice))
            ->assertOk()
            ->assertSee('id="files"', false)
            ->assertDontSee('data-receipt', false)
            ->assertDontSee('data-receipt-add-hint', false)
            ->assertDontSee('Kein Beleg hinterlegt.');
    }

    // KI-generiert
    public function test_the_create_page_shows_no_receipt_box(): void
    {
        $this->actingAs($this->user)->get(route('invoices.create'))
            ->assertOk()
            ->assertSee('id="files" name="files[]" type="file" multiple', false)
            ->assertDontSee('data-receipt', false);
    }

    // KI-generiert
    public function test_the_add_hint_on_the_edit_page_is_translated(): void
    {
        $invoice = $this->invoice(['invoices/abc.pdf' => 'beleg.pdf']);

        $this->actingAs($this->user)->withSession(['locale' => 'en'])->get(route('invoices.edit', $invoice))
            ->assertOk()
            ->assertSee('Newly uploaded files are added as further receipts.')
            ->assertSee('Remove')
            ->assertSee('Download');
    }

    // KI-generiert
    public function test_the_invoice_date_on_the_lease_page_links_to_the_detail_page(): void
    {
        $lease = $this->makeLease($this->user);
        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id,
            'costable_type' => $lease->getMorphClass(),
            'costable_id' => $lease->id,
            'invoice_date' => '2026-02-03',
            'amount' => 50,
            'periodicity' => 'once',
        ]);

        $this->actingAs($this->user)->get(route('leases.show', $lease))
            ->assertOk()
            ->assertSee('<a href="'.route('invoices.show', $invoice).'" class="hover:underline">03.02.2026</a>', false)
            ->assertDontSee('href="'.route('invoices.edit', $invoice).'"', false);
    }
}
