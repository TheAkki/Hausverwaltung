<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Group;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\RentalUnit;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Dialog „Neuer Mietvertrag“ (Konzept.md "### Detailbild Mieteinheit"): abgelaufene
 * Mietverträge stehen nicht mehr zur Referenz, und die Mieterauswahl kennt je
 * Mieteinheit die Gruppe, deren Mieter zugewiesen werden können.
 */
class LeaseCreateOptionsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private RentalUnit $flat;

    private RentalUnit $garage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->flat = $this->rentalUnitIn($this->user->personalGroup(), true);
        $this->garage = $this->flat->managementUnit->rentalUnits()->create(['type' => 'Garage', 'is_relevant_for_billing' => false]);
    }

    private function rentalUnitIn(Group $group, bool $relevant): RentalUnit
    {
        $managementGroup = ManagementGroup::create(['description' => 'MG '.$group->id, 'user_group_id' => $group->id]);
        $managementUnit = $managementGroup->managementUnits()->create(['street' => 'A', 'postal_code' => '1', 'city' => 'B']);

        return $managementUnit->rentalUnits()->create(['type' => 'Wohnung', 'is_relevant_for_billing' => $relevant]);
    }

    private function leaseOf(RentalUnit $rentalUnit, string $start, ?string $end): Lease
    {
        return $rentalUnit->leases()->create([
            'start_date' => $start, 'end_date' => $end, 'rent_adjustment_type' => 'fixed', 'cold_rent' => 500,
        ]);
    }

    private function tenantIn(Group $group, string $lastName): Tenant
    {
        return Tenant::create([
            'user_group_id' => $group->id, 'last_name' => $lastName, 'street' => 'A', 'postal_code' => '1', 'city' => 'B',
        ]);
    }

    /**
     * @return array{expired: Lease, running: Lease, endsLater: Lease}
     */
    private function leasesOfTheFlat(): array
    {
        $flatTwo = $this->flat->managementUnit->rentalUnits()->create(['type' => 'Wohnung 2', 'is_relevant_for_billing' => true]);
        $flatThree = $this->flat->managementUnit->rentalUnits()->create(['type' => 'Wohnung 3', 'is_relevant_for_billing' => true]);

        return [
            'expired' => $this->leaseOf($this->flat, now()->subYears(2)->toDateString(), now()->subMonth()->toDateString()),
            'running' => $this->leaseOf($flatTwo, now()->subYear()->toDateString(), null),
            'endsLater' => $this->leaseOf($flatThree, now()->subYear()->toDateString(), now()->addYear()->toDateString()),
        ];
    }

    public function test_the_rental_unit_scope_offers_no_expired_lease_for_reference(): void
    {
        $leases = $this->leasesOfTheFlat();

        $offered = $this->actingAs($this->user)->get(route('leases.create', ['rental_unit_id' => $this->garage->id]))
            ->assertOk()->viewData('referenceableLeases');

        $this->assertEqualsCanonicalizing([$leases['running']->id, $leases['endsLater']->id], $offered->pluck('id')->all());
        $this->assertSame([0, 1], $offered->keys()->all());
    }

    public function test_the_management_unit_and_global_scopes_offer_no_expired_lease_for_reference(): void
    {
        $leases = $this->leasesOfTheFlat();

        foreach ([['management_unit_id' => $this->flat->management_unit_id], []] as $query) {
            $byRentalUnit = $this->actingAs($this->user)->get(route('leases.create', $query))
                ->assertOk()->viewData('referenceableLeasesByRentalUnit');

            $this->assertEqualsCanonicalizing(
                [$leases['running']->id, $leases['endsLater']->id],
                array_column($byRentalUnit[$this->garage->id], 'id'),
            );
        }
    }

    public function test_an_expired_lease_can_still_be_referenced_by_a_submitted_form(): void
    {
        // Die Validierung bleibt unverändert, damit API und Seeder Altdaten anlegen können.
        $expired = $this->leaseOf($this->flat, now()->subYears(2)->toDateString(), now()->subMonth()->toDateString());

        $this->actingAs($this->user)->post(route('leases.store'), [
            'rental_unit_id' => $this->garage->id, 'assignment_mode' => 'reference', 'coupled_to_lease_id' => $expired->id,
            'start_date' => now()->subYears(2)->toDateString(), 'end_date' => now()->subMonths(2)->toDateString(),
            'rent_adjustment_type' => 'fixed', 'cold_rent' => 30,
        ])->assertSessionHasNoErrors();

        $this->assertSame($expired->id, Lease::where('rental_unit_id', $this->garage->id)->sole()->coupled_to_lease_id);
    }

    public function test_the_global_scope_tells_the_tenant_filter_which_group_fits_each_rental_unit(): void
    {
        $shared = Group::create(['name' => 'Gemeinsam', 'owner_id' => $this->user->id]);
        $shared->users()->attach($this->user->id, ['role' => 'admin']);
        $sharedUnit = $this->rentalUnitIn($shared, true);
        $own = $this->tenantIn($this->user->personalGroup(), 'Eigen');
        $other = $this->tenantIn($shared, 'Gemeinsam');

        $response = $this->actingAs($this->user)->get(route('leases.create'))->assertOk();

        $map = $response->viewData('tenantGroupByRentalUnit');
        $this->assertSame($this->user->personalGroup()->id, $map[$this->flat->id]);
        $this->assertSame($shared->id, $map[$sharedUnit->id]);
        $this->assertEqualsCanonicalizing([$own->id, $other->id], $response->viewData('tenants')->pluck('id')->all());
        $response->assertSee('data-tenant-filter-for="rental_unit_id"', false)
            ->assertSee('data-tenant-group-map="'.e(json_encode((object) $map)).'"', false)
            ->assertSee('data-user-group-id="'.$shared->id.'"', false);
    }

    public function test_the_management_unit_scope_sends_the_group_map_and_only_fitting_tenants(): void
    {
        $shared = Group::create(['name' => 'Gemeinsam', 'owner_id' => $this->user->id]);
        $shared->users()->attach($this->user->id, ['role' => 'admin']);
        $own = $this->tenantIn($this->user->personalGroup(), 'Eigen');
        $this->tenantIn($shared, 'Gemeinsam');

        $response = $this->actingAs($this->user)->get(route('leases.create', ['management_unit_id' => $this->flat->management_unit_id]))->assertOk();

        $this->assertSame(
            [$this->flat->id => $this->user->personalGroup()->id, $this->garage->id => $this->user->personalGroup()->id],
            $response->viewData('tenantGroupByRentalUnit'),
        );
        $this->assertSame([$own->id], $response->viewData('tenants')->pluck('id')->all());
    }

    public function test_the_rental_unit_scope_needs_no_tenant_filter(): void
    {
        $this->actingAs($this->user)->get(route('leases.create', ['rental_unit_id' => $this->flat->id]))
            ->assertOk()->assertDontSee('data-tenant-group-map', false);
    }
}
