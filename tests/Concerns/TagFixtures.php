<?php

// KI-generiert

namespace Tests\Concerns;

use App\Models\Group;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\SettlementClaim;
use App\Models\User;

/**
 * Gemeinsame Testdaten für die Tag-Tests: eine Verwaltungsgruppe mit Mietvertrag, eine
 * Rechnung und eine Forderung in der persönlichen Gruppe eines Benutzers.
 */
trait TagFixtures
{
    protected function managementGroupOf(User $user, ?Group $group = null): ManagementGroup
    {
        return ManagementGroup::create(['description' => 'Tag-Verwaltung', 'user_group_id' => ($group ?? $user->groups()->first())->id]);
    }

    protected function invoiceIn(ManagementGroup $managementGroup, string $description = 'Wasser'): Invoice
    {
        $issuer = InvoiceIssuer::create([
            'user_group_id' => $managementGroup->user_group_id, 'name' => 'Stadtwerke', 'street' => 'A', 'postal_code' => '1', 'city' => 'B',
        ]);

        return Invoice::create([
            'invoice_issuer_id' => $issuer->id, 'amount' => 100, 'invoice_date' => '2026-01-01', 'periodicity' => 'once',
            'description' => $description,
            'costable_type' => $managementGroup->getMorphClass(), 'costable_id' => $managementGroup->id,
        ]);
    }

    protected function leaseIn(ManagementGroup $managementGroup): Lease
    {
        $unit = $managementGroup->managementUnits()->create(['street' => 'Tagweg 1', 'postal_code' => '1', 'city' => 'C']);
        $rentalUnit = $unit->rentalUnits()->create(['type' => 'Wohnung', 'is_relevant_for_billing' => true]);

        return Lease::create(['rental_unit_id' => $rentalUnit->id, 'start_date' => '2026-01-01', 'rent_adjustment_type' => 'fixed', 'cold_rent' => 500]);
    }

    protected function claimOf(Lease $lease): SettlementClaim
    {
        return SettlementClaim::create([
            'lease_id' => $lease->id,
            'billing_interval_id' => $lease->rentalUnit->managementUnit->managementGroup->billingIntervals()->first()->id,
            'date' => '2026-03-01', 'amount' => 120.5,
        ]);
    }

    protected function memberOf(Group $group, string $role): User
    {
        $user = User::factory()->create();
        $group->users()->attach($user->id, ['role' => $role]);

        return $user;
    }
}
