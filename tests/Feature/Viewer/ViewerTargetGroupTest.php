<?php

// KI-generiert

namespace Tests\Feature\Viewer;

use App\Enums\GroupRole;
use App\Http\Requests\CopyTenantRequest;
use App\Http\Requests\MoveTenantRequest;
use App\Models\BillingTemplate;
use App\Models\InvoiceIssuer;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ViewerFixtures;
use Tests\TestCase;

/**
 * Eine Viewer-Gruppe ist nie Ziel einer Änderung (Konzept.md "### Benutzergruppen"):
 * Formulare bieten sie nicht an, Verschieben und Kopieren dorthin scheitern. Lesen aus
 * ihr – Vorlage duplizieren, Rechnungssteller in eine eigene Gruppe kopieren – bleibt
 * möglich, die Kopie landet in einer eigenen Gruppe.
 */
class ViewerTargetGroupTest extends TestCase
{
    use RefreshDatabase;
    use ViewerFixtures;

    private ManagementGroup $ownManagementGroup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createViewerFixtures();
        $this->ownManagementGroup = ManagementGroup::create(['description' => 'Eigene Verwaltung', 'user_group_id' => $this->viewer->personalGroup()->id]);
    }

    public function test_a_viewer_cannot_move_his_management_group_into_the_viewer_group(): void
    {
        $this->actingAs($this->viewer)->put(route('management-groups.update', $this->ownManagementGroup), [
            'description' => 'Eigene Verwaltung', 'user_group_id' => $this->sharedGroup->id,
        ])->assertForbidden();

        Sanctum::actingAs($this->viewer, ['*']);
        $this->putJson(route('api.management-groups.update', $this->ownManagementGroup), [
            'description' => 'Eigene Verwaltung', 'user_group_id' => $this->sharedGroup->id,
        ])->assertForbidden();

        $this->assertSame($this->viewer->personalGroup()->id, $this->ownManagementGroup->fresh()->user_group_id);
    }

    public function test_the_forms_offer_only_groups_the_user_may_write(): void
    {
        foreach (['tenants.create', 'invoice-issuers.create', 'management-groups.create', 'cost-categories.create', 'billing-templates.create'] as $route) {
            $this->actingAs($this->viewer)->get(route($route))
                ->assertOk()
                ->assertSee('>'.e($this->viewer->personalGroup()->name).'</option>', false)
                ->assertDontSee('>Gemeinsam</option>', false);

            // Gegenprobe: Die Besitzerin darf in der Gruppe schreiben und bekommt sie angeboten.
            $this->actingAs($this->owner)->get(route($route))->assertOk()->assertSee('>Gemeinsam</option>', false);
        }
    }

    public function test_the_invoice_form_offers_only_assignments_of_writable_groups(): void
    {
        $this->actingAs($this->viewer)->get(route('invoices.create'))
            ->assertOk()
            ->assertSee('management_group:'.$this->ownManagementGroup->id, false)
            ->assertDontSee('management_group:'.$this->records['managementGroup']->id, false);
    }

    public function test_a_viewer_cannot_open_create_or_edit_forms_of_the_viewer_group(): void
    {
        $r = $this->records;
        $forbidden = [
            route('management-groups.edit', $r['managementGroup']),
            route('management-units.create', ['management_group_id' => $r['managementGroup']->id]),
            route('rental-units.create', ['management_unit_id' => $r['managementUnit']->id]),
            route('leases.create', ['rental_unit_id' => $r['vacantUnit']->id]),
            route('lease-intervals.create', ['lease_id' => $r['lease']->id]),
            route('lease-intervals.edit', $r['leaseInterval']),
            route('billing-intervals.create', ['management_group_id' => $r['managementGroup']->id]),
            route('maintenance-contracts.create', ['management_group_id' => $r['managementGroup']->id]),
            route('maintenance-contracts.edit', $r['maintenanceContract']),
            route('invoice-issuer-accounts.create', ['invoice_issuer_id' => $r['invoiceIssuer']->id]),
            route('invoices.create', ['lease_id' => $r['lease']->id]),
            route('accounts.create', ['management_group_id' => $r['managementGroup']->id]),
        ];

        foreach ($forbidden as $url) {
            $this->actingAs($this->viewer)->get($url)->assertForbidden();
        }

        $this->actingAs($this->owner)->get(route('management-units.create', ['management_group_id' => $r['managementGroup']->id]))->assertOk();
    }

    public function test_an_issuer_cannot_be_copied_into_the_viewer_group_but_out_of_it(): void
    {
        $ownIssuer = InvoiceIssuer::create([
            'user_group_id' => $this->viewer->personalGroup()->id, 'name' => 'Eigene Bank', 'street' => 'A', 'postal_code' => '1', 'city' => 'B',
        ]);

        $this->actingAs($this->viewer)->post(route('invoice-issuers.copy', $ownIssuer), ['user_group_id' => $this->sharedGroup->id])
            ->assertSessionHasErrors('user_group_id');
        $this->assertSame(0, InvoiceIssuer::where('user_group_id', $this->sharedGroup->id)->where('name', 'Eigene Bank')->count());

        $this->actingAs($this->viewer)->post(route('invoice-issuers.copy', $this->records['invoiceIssuer']), ['user_group_id' => $this->viewer->personalGroup()->id])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, InvoiceIssuer::where('user_group_id', $this->viewer->personalGroup()->id)->where('name', 'Stadtwerke')->count());
    }

    // KI-generiert
    public function test_a_tenant_cannot_be_copied_or_moved_into_the_viewer_group_but_copied_out_of_it(): void
    {
        $ownTenant = Tenant::create([
            'user_group_id' => $this->viewer->personalGroup()->id, 'last_name' => 'Eigen', 'street' => 'A', 'postal_code' => '1', 'city' => 'B',
        ]);

        $this->actingAs($this->viewer)->post(route('tenants.copy', $ownTenant), ['user_group_id' => $this->sharedGroup->id])
            ->assertSessionHasErrorsIn(CopyTenantRequest::ERROR_BAG, 'user_group_id');
        $this->actingAs($this->viewer)->post(route('tenants.move', $ownTenant), ['user_group_id' => $this->sharedGroup->id])
            ->assertSessionHasErrorsIn(MoveTenantRequest::ERROR_BAG, 'user_group_id');
        $this->actingAs($this->viewer)->post(route('tenants.move', $this->records['tenant']), ['user_group_id' => $this->viewer->personalGroup()->id])
            ->assertForbidden();
        $this->assertSame(0, Tenant::where('user_group_id', $this->sharedGroup->id)->where('last_name', 'Eigen')->count());

        $this->actingAs($this->viewer)->post(route('tenants.copy', $this->records['tenant']), ['user_group_id' => $this->viewer->personalGroup()->id])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, Tenant::where('user_group_id', $this->viewer->personalGroup()->id)->where('last_name', $this->records['tenant']->last_name)->count());

        $this->actingAs($this->viewer)->get(route('tenants.show', $this->records['tenant']))->assertOk()
            ->assertDontSee('data-move-form', false)->assertSee('data-copy-form', false);
    }

    public function test_the_issuer_page_offers_only_writable_copy_targets(): void
    {
        $ownIssuer = InvoiceIssuer::create([
            'user_group_id' => $this->viewer->personalGroup()->id, 'name' => 'Eigene Bank', 'street' => 'A', 'postal_code' => '1', 'city' => 'B',
        ]);

        $this->actingAs($this->viewer)->get(route('invoice-issuers.show', $ownIssuer))
            ->assertOk()
            ->assertDontSee('data-copy-form', false);
    }

    public function test_duplicating_a_template_of_the_viewer_group_copies_it_into_an_own_group(): void
    {
        $this->actingAs($this->viewer)->post(route('billing-templates.duplicate', $this->records['billingTemplate']))->assertRedirect();

        $copy = BillingTemplate::where('name', 'like', 'Gemeinsame Vorlage%')->whereKeyNot($this->records['billingTemplate']->id)->firstOrFail();
        $this->assertSame($this->viewer->personalGroup()->id, $copy->user_group_id);
    }

    public function test_without_any_writable_group_a_template_cannot_be_duplicated(): void
    {
        $this->viewer->personalGroup()->users()->updateExistingPivot($this->viewer->id, ['role' => GroupRole::Viewer->value]);
        $count = BillingTemplate::count();

        $this->actingAs($this->viewer->fresh())->post(route('billing-templates.duplicate', $this->records['billingTemplate']))->assertForbidden();

        $this->assertSame($count, BillingTemplate::count());
    }

    public function test_a_tenant_of_the_viewer_group_cannot_be_added_to_an_own_lease(): void
    {
        $unit = $this->ownManagementGroup->managementUnits()->create(['street' => 'Eigenweg 1', 'postal_code' => '1', 'city' => 'C']);
        $rentalUnit = $unit->rentalUnits()->create(['type' => 'Wohnung', 'is_relevant_for_billing' => true]);
        $start = $this->ownManagementGroup->billingIntervals()->firstOrFail()->start_date->toDateString();

        $this->actingAs($this->viewer)->post(route('leases.store'), [
            'rental_unit_id' => $rentalUnit->id, 'start_date' => $start, 'rent_adjustment_type' => 'fixed', 'cold_rent' => 300,
            'assignment_mode' => 'tenants', 'tenant_ids' => [$this->records['tenant']->id],
        ])->assertSessionHasErrors('tenant_ids.0');

        $this->assertSame(0, Lease::where('rental_unit_id', $rentalUnit->id)->count());
    }
}
