<?php

// KI-generiert

namespace Tests\Feature\Accounts;

use App\Models\Account;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\InvoicePayment;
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

    /**
     * KI-generiert: Rechnung mit einer Kostenzeile über $amount; mit $paymentDate bezahlt
     * vom $account (Konzept.md "#### Zahlungen"). Liefert die Zahlung, ohne Datum null.
     */
    protected function bookedCost(Account $account, float $amount, ?string $paymentDate): ?InvoicePayment
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => InvoiceIssuer::firstOrCreate(
                ['name' => 'Versorger', 'user_group_id' => $this->managementGroup->user_group_id],
                ['street' => 'A', 'postal_code' => '1', 'city' => 'B'],
            )->id,
            'costable_type' => $this->managementGroup->getMorphClass(),
            'costable_id' => $this->managementGroup->id,
            'invoice_date' => self::START,
            'amount' => $amount,
            'periodicity' => Invoice::PERIODICITY_ONCE,
        ]);
        $invoice->costs()->create([
            'costable_type' => $this->managementGroup->getMorphClass(),
            'costable_id' => $this->managementGroup->id,
            'billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id,
            'cost_category_id' => CostCategory::firstOrCreate(['name' => 'Sonstiges'], ['is_relevant_for_billing' => false])->id,
            'amount' => $amount,
            'period_date' => self::START,
        ]);

        return $paymentDate === null ? null : $invoice->payments()->create([
            'period_date' => self::START, 'payment_date' => $paymentDate, 'amount' => $amount, 'account_id' => $account->id,
        ]);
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
