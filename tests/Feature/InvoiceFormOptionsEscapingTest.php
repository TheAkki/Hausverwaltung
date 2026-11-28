<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoiceIssuerAccount;
use App\Models\ManagementGroup;
use App\Models\User;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Auswahllisten im Rechnungsformular und bei den Kostenzeilen werden per DOM gefüllt
 * (new Option), nicht per innerHTML: Bezeichnungen von Kundenaccounts, Kategorien und
 * Konten sind Benutzereingaben und dürfen nicht als HTML ausgewertet werden (XSS).
 */
class InvoiceFormOptionsEscapingTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private const PAYLOAD = '<img src=x onerror=alert(1)>';

    /** Das frühere, unsichere Muster: Optionen als HTML-Text zusammengesetzt. */
    private const UNSAFE_PATTERN = '`<option value="${o.id}">${o.label}</option>`';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CostCategorySeeder::class);
        $this->user = User::factory()->create();
        $managementGroup = $this->makeManagementGroup($this->user, kontosystem: true);
        $issuer = $this->makeIssuer($this->user);
        InvoiceIssuerAccount::create(['invoice_issuer_id' => $issuer->id, 'customer_number' => '1', 'description' => self::PAYLOAD]);
        CostCategory::create(['name' => self::PAYLOAD, 'user_group_id' => $managementGroup->user_group_id]);
        $managementGroup->accounts()->create(['name' => self::PAYLOAD, 'start_date' => '2026-01-01']);
    }

    // KI-generiert
    public function test_the_create_form_fills_its_selects_without_html(): void
    {
        $response = $this->actingAs($this->user)->get(route('invoices.create'))->assertOk();

        $response->assertDontSee(self::UNSAFE_PATTERN, false);
        $response->assertDontSee(self::PAYLOAD, false);
        $response->assertSee('new Option(o.label, o.id)', false);
    }

    // KI-generiert
    public function test_the_edit_page_with_cost_rows_fills_its_selects_without_html(): void
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => InvoiceIssuerAccount::sole()->invoice_issuer_id, 'amount' => 10, 'invoice_date' => '2026-02-01',
            'periodicity' => 'once', 'costable_type' => 'management_group', 'costable_id' => ManagementGroup::sole()->id,
        ]);

        $response = $this->actingAs($this->user)->get(route('invoices.edit', $invoice))->assertOk();

        $response->assertDontSee(self::UNSAFE_PATTERN, false);
        $response->assertDontSee(self::PAYLOAD, false);
    }
}
