<?php

// KI-generiert

namespace Tests\Feature\Accounts;

use App\Models\Account;
use App\Models\Cost;
use App\Models\CostCategory;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\RentPayment;
use App\Models\Tenant;
use App\Models\User;

/**
 * Testdaten für das Kontensystem: eine Verwaltungsgruppe mit aktivem Kontensystem,
 * Konten, gebuchte Ausgaben und Mietzahlungen.
 */
trait AccountFixtures
{
    protected const START = '2026-01-01';

    protected User $owner;

    protected ManagementGroup $managementGroup;

    protected function makeKontosystem(bool $enabled = true): ManagementGroup
    {
        $this->owner = User::factory()->create();

        return $this->managementGroup = ManagementGroup::create([
            'description' => 'Haus mit Konten',
            'user_group_id' => $this->owner->groups()->first()->id,
            'kontosystem_enabled' => $enabled,
        ]);
    }

    /**
     * Verwaltungsgruppe mit Kontensystem eines anderen Benutzers.
     */
    protected function foreignManagementGroup(): ManagementGroup
    {
        return ManagementGroup::create([
            'description' => 'Fremdes Haus',
            'user_group_id' => User::factory()->create()->groups()->first()->id,
            'kontosystem_enabled' => true,
        ]);
    }

    protected function makeAccount(string $name, float $initial = 0.0, ?string $start = self::START, ?ManagementGroup $managementGroup = null): Account
    {
        return ($managementGroup ?? $this->managementGroup)->accounts()->create([
            'name' => $name, 'initial_balance' => $initial, 'start_date' => $start,
        ]);
    }

    protected function bookedCost(Account $account, float $amount, ?string $bookingDate): Cost
    {
        $cost = $this->managementGroup->costs()->create([
            'billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id,
            'cost_category_id' => CostCategory::firstOrCreate(['name' => 'Sonstiges'], ['is_relevant_for_billing' => false])->id,
            'amount' => $amount,
            'period_date' => self::START,
            'booking_date' => $bookingDate,
        ]);
        $cost->accounts()->attach($account->id, ['amount' => $amount]);

        return $cost;
    }

    protected function makeLease(): Lease
    {
        $unit = $this->managementGroup->managementUnits()->create(['street' => 'Weg 1', 'postal_code' => '1', 'city' => 'Ort']);
        $rentalUnit = $unit->rentalUnits()->create(['type' => 'Wohnung', 'is_relevant_for_billing' => true]);
        $lease = Lease::create([
            'rental_unit_id' => $rentalUnit->id, 'start_date' => self::START, 'rent_adjustment_type' => 'fixed', 'cold_rent' => 500,
        ]);
        $lease->tenants()->attach(Tenant::create([
            'user_group_id' => $this->managementGroup->user_group_id, 'first_name' => 'Erika', 'last_name' => 'Muster',
            'street' => 'Weg 1', 'postal_code' => '1', 'city' => 'Ort',
        ])->id);

        return $lease;
    }

    protected function bookedRent(Account $account, float $amount, ?string $bookingDate, string $period = '2026-02-01'): RentPayment
    {
        $payment = $this->makeLease()->leaseIntervals()->first()->rentPayments()->updateOrCreate(
            ['period_date' => $period],
            ['amount' => $amount, 'booking_date' => $bookingDate],
        );
        $payment->accounts()->sync([$account->id => ['amount' => $amount]]);

        return $payment;
    }
}
