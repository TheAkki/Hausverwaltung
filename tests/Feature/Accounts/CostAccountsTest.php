<?php

// KI-generiert

namespace Tests\Feature\Accounts;

use App\Exceptions\AccountBookingException;
use App\Exceptions\GroupMismatchException;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Services\Accounts\CostAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CostAccounts: Konto der gebuchten Kostenzeilen einer Rechnung (Defaultkonto, angegebenes
 * Konto, vorhandene Zuordnungen) – gemeinsame Logik von Seeder und REST-API.
 */
class CostAccountsTest extends TestCase
{
    use AccountFixtures, RefreshDatabase;

    private function invoiceWithCost(?string $bookingDate): Invoice
    {
        $this->managementGroup->billingIntervals()->firstOrCreate(['start_date' => self::START, 'end_date' => '2026-12-31']);
        $invoice = Invoice::create([
            'invoice_issuer_id' => InvoiceIssuer::create([
                'user_group_id' => $this->managementGroup->user_group_id, 'name' => 'Bank', 'street' => 'A', 'postal_code' => '1', 'city' => 'B',
            ])->id,
            'costable_type' => $this->managementGroup->getMorphClass(),
            'costable_id' => $this->managementGroup->id,
            'invoice_date' => self::START,
            'amount' => 25,
            'periodicity' => Invoice::PERIODICITY_ONCE,
        ]);
        $cost = $this->bookedCost($this->makeAccount('Hilf'), 25, $bookingDate);
        $cost->accounts()->detach();
        $cost->update(['invoice_id' => $invoice->id]);

        return $invoice;
    }

    // KI-generiert
    public function test_without_a_requested_account_an_existing_assignment_is_kept(): void
    {
        $this->makeKontosystem();
        $giro = $this->makeAccount('Giro');
        $giro->update(['is_default' => true]);
        $cash = $this->makeAccount('Kasse');
        $invoice = $this->invoiceWithCost('2026-02-01');
        $invoice->costs()->sole()->accounts()->attach($cash->id, ['amount' => 25]);

        app(CostAccounts::class)->assignBooked($invoice);

        $this->assertSame(['Kasse'], $invoice->costs()->sole()->accounts()->pluck('name')->all());
    }

    // KI-generiert
    public function test_a_requested_account_replaces_another_one(): void
    {
        $this->makeKontosystem();
        $giro = $this->makeAccount('Giro');
        $cash = $this->makeAccount('Kasse');
        $invoice = $this->invoiceWithCost('2026-02-01');
        $invoice->costs()->sole()->accounts()->attach($cash->id, ['amount' => 25]);

        app(CostAccounts::class)->assignBooked($invoice, $giro);

        $this->assertSame(['Giro'], $invoice->costs()->sole()->accounts()->pluck('name')->all());
    }

    // KI-generiert
    public function test_a_requested_account_is_checked_even_without_booked_costs(): void
    {
        $this->makeKontosystem();
        $invoice = $this->invoiceWithCost(null);
        $foreign = $this->makeAccount('Fremd', managementGroup: $this->foreignManagementGroup());

        $this->expectException(GroupMismatchException::class);

        app(CostAccounts::class)->assignBooked($invoice, $foreign);
    }

    // KI-generiert
    public function test_an_account_without_kontosystem_is_rejected_and_none_is_assigned_otherwise(): void
    {
        $this->makeKontosystem(enabled: false);
        $invoice = $this->invoiceWithCost('2026-02-01');

        app(CostAccounts::class)->assignBooked($invoice);
        $this->assertSame(0, $invoice->costs()->sole()->accounts()->count());

        $this->expectException(AccountBookingException::class);
        app(CostAccounts::class)->assignBooked($invoice, $this->makeAccount('Giro'));
    }

    // KI-generiert
    public function test_the_first_account_serves_as_default_when_none_is_marked(): void
    {
        $this->makeKontosystem();
        $this->makeAccount('Erstes');
        $invoice = $this->invoiceWithCost('2026-02-01');
        $invoice->costs()->sole()->accounts()->detach();
        $invoice->costable->accounts()->where('name', 'Hilf')->delete();

        app(CostAccounts::class)->assignBooked($invoice->fresh());

        $this->assertSame(['Erstes'], $invoice->costs()->sole()->accounts()->pluck('name')->all());
    }
}
