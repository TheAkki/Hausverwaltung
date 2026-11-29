<?php

// KI-generiert

namespace Tests\Feature\Viewer;

use App\Models\BillingTemplate;
use App\Models\Cost;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\SettlementClaim;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ViewerFixtures;
use Tests\TestCase;

/**
 * Gemischte Rechte (Konzept.md "### Benutzergruppen"): Der Benutzer schreibt in seiner
 * eigenen Gruppe und ist in einer anderen nur Viewer. Was er in seiner Gruppe ändern
 * darf, darf trotzdem nicht auf Daten der Viewer-Gruppe zielen – die Prüfung gilt dem
 * Ziel, nicht nur dem Ausgangsdatensatz.
 */
class ViewerCrossGroupTest extends TestCase
{
    use RefreshDatabase;
    use ViewerFixtures;

    private ManagementGroup $own;

    private Invoice $ownInvoice;

    private Tenant $ownTenant;

    private InvoiceIssuer $ownIssuer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createViewerFixtures();

        $personal = $this->viewer->personalGroup();
        $this->own = ManagementGroup::create(['description' => 'Eigene Verwaltung', 'user_group_id' => $personal->id]);
        $this->ownIssuer = InvoiceIssuer::create(['user_group_id' => $personal->id, 'name' => 'Eigene Bank', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $this->ownTenant = Tenant::create(['user_group_id' => $personal->id, 'last_name' => 'Eigen', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $this->ownInvoice = Invoice::create([
            'invoice_issuer_id' => $this->ownIssuer->id, 'amount' => 100, 'invoice_date' => '2026-01-01', 'periodicity' => Invoice::PERIODICITY_ONCE,
            'costable_type' => $this->own->getMorphClass(), 'costable_id' => $this->own->id,
        ]);
    }

    public function test_a_cost_line_of_an_own_invoice_cannot_target_the_viewer_group(): void
    {
        $payload = [
            'invoice_id' => $this->ownInvoice->id, 'costable_type' => 'management_group', 'costable_id' => $this->records['managementGroup']->id,
            'billing_interval_id' => $this->records['billingInterval']->id, 'cost_category_id' => $this->records['costCategory']->id, 'amount' => 5,
        ];

        $this->actingAs($this->viewer)->post(route('costs.store'), $payload)->assertForbidden();
        Sanctum::actingAs($this->viewer, ['*']);
        $this->postJson(route('api.costs.store'), $payload)->assertForbidden();

        $this->assertSame(0, Cost::where('invoice_id', $this->ownInvoice->id)->count());
    }

    public function test_a_lease_with_an_own_tenant_cannot_be_created_in_the_viewer_group(): void
    {
        $payload = [
            'rental_unit_id' => $this->records['vacantUnit']->id, 'start_date' => '2026-01-01', 'rent_adjustment_type' => 'fixed', 'cold_rent' => 300,
            'assignment_mode' => 'tenants', 'tenant_ids' => [$this->ownTenant->id],
        ];

        $this->actingAs($this->viewer)->post(route('leases.store'), $payload)->assertForbidden();
        Sanctum::actingAs($this->viewer, ['*']);
        $this->postJson(route('api.leases.store'), $payload)->assertForbidden();

        $this->assertSame(0, Lease::where('rental_unit_id', $this->records['vacantUnit']->id)->count());
    }

    public function test_an_own_lease_cannot_get_a_tenant_of_the_viewer_group(): void
    {
        $unit = $this->own->managementUnits()->create(['street' => 'Eigenweg 1', 'postal_code' => '1', 'city' => 'C']);
        $rentalUnit = $unit->rentalUnits()->create(['type' => 'Wohnung', 'is_relevant_for_billing' => true]);
        $lease = Lease::create(['rental_unit_id' => $rentalUnit->id, 'start_date' => '2026-01-01', 'rent_adjustment_type' => 'fixed', 'cold_rent' => 300]);
        $lease->tenants()->attach($this->ownTenant->id);
        $update = [
            'rental_unit_id' => $rentalUnit->id, 'start_date' => '2026-01-01', 'rent_adjustment_type' => 'fixed', 'cold_rent' => 300,
            'tenant_ids' => [$this->records['tenant']->id],
        ];

        $this->actingAs($this->viewer)->put(route('leases.update', $lease), $update)->assertSessionHasErrors('tenant_ids.0');
        Sanctum::actingAs($this->viewer, ['*']);
        $this->putJson(route('api.leases.update', $lease), $update)->assertJsonValidationErrors('tenant_ids.0');

        $this->assertSame([$this->ownTenant->id], $lease->tenants()->pluck('tenants.id')->all());
    }

    public function test_a_vacancy_claim_cannot_be_created_in_the_viewer_group(): void
    {
        $payload = ['rental_unit_id' => $this->records['vacantUnit']->id, 'billing_interval_id' => $this->records['billingInterval']->id, 'date' => '2026-03-01', 'amount' => 5];

        $this->actingAs($this->viewer)->post(route('settlement-claims.store'), $payload)->assertForbidden();
        Sanctum::actingAs($this->viewer, ['*']);
        $this->postJson(route('api.settlement-claims.store'), $payload)->assertForbidden();

        $this->assertSame(0, SettlementClaim::where('rental_unit_id', $this->records['vacantUnit']->id)->count());
    }

    public function test_a_recurring_invoice_cannot_be_created_through_the_api_in_the_viewer_group(): void
    {
        Sanctum::actingAs($this->viewer, ['*']);
        $count = Invoice::count();

        $this->postJson(route('api.invoices.store'), [
            'invoice_issuer_id' => $this->records['invoiceIssuer']->id, 'invoice_date' => '2026-01-01', 'periodicity' => 'monthly',
            'amount' => 10, 'recurrence_start' => '2026-01-01', 'recurrence_end' => '2026-06-30',
            'costable' => 'management_group:'.$this->records['managementGroup']->id,
            'allocations' => [['cost_category_id' => $this->records['costCategory']->id, 'amount' => 10]],
        ])->assertForbidden();

        $this->assertSame($count, Invoice::count());
    }

    public function test_own_master_data_cannot_be_moved_into_the_viewer_group(): void
    {
        $contact = ['street' => 'A', 'postal_code' => '1', 'city' => 'B', 'user_group_id' => $this->sharedGroup->id];

        $this->actingAs($this->viewer)->put(route('tenants.update', $this->ownTenant), ['last_name' => 'Eigen', ...$contact])->assertForbidden();
        $this->actingAs($this->viewer)->put(route('invoice-issuers.update', $this->ownIssuer), ['name' => 'Eigene Bank', ...$contact])->assertForbidden();
        Sanctum::actingAs($this->viewer, ['*']);
        $this->putJson(route('api.tenants.update', $this->ownTenant), ['last_name' => 'Eigen', ...$contact])->assertForbidden();
        $this->putJson(route('api.invoice-issuers.update', $this->ownIssuer), ['name' => 'Eigene Bank', ...$contact])->assertForbidden();

        $this->assertSame($this->viewer->personalGroup()->id, $this->ownTenant->fresh()->user_group_id);
        $this->assertSame($this->viewer->personalGroup()->id, $this->ownIssuer->fresh()->user_group_id);
    }

    public function test_the_edit_forms_of_own_records_offer_only_writable_groups(): void
    {
        $template = BillingTemplate::create(['user_group_id' => $this->viewer->personalGroup()->id, 'name' => 'Eigene Vorlage', 'content' => '<p>x</p>']);

        foreach ([
            route('tenants.edit', $this->ownTenant),
            route('invoice-issuers.edit', $this->ownIssuer),
            route('management-groups.edit', $this->own),
            route('billing-templates.edit', $template),
        ] as $url) {
            $this->actingAs($this->viewer)->get($url)
                ->assertOk()
                ->assertSee('>'.e($this->viewer->personalGroup()->name).'</option>', false)
                ->assertDontSee('>Gemeinsam</option>', false);
        }
    }

    public function test_the_lease_form_of_a_viewer_management_unit_is_forbidden(): void
    {
        $this->actingAs($this->viewer)->get(route('leases.create', ['management_unit_id' => $this->records['managementUnit']->id]))->assertForbidden();
    }
}
