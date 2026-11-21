<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Die Migration belegt den Schalter für vorhandene Rechnungen wie für neue vor:
 * Rechnungen an einem Mietvertrag werden über die Betriebskostenabrechnung verrechnet.
 */
class SettledViaBillingMigrationTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_11_22_000001_add_settled_via_billing_to_invoices.php';

    // KI-generiert
    public function test_existing_lease_invoices_get_the_switch(): void
    {
        $user = User::factory()->create();
        $lease = $this->makeLease($user);
        $managementGroup = $lease->rentalUnit->managementUnit->managementGroup;
        $issuer = $this->makeIssuer($user);
        $create = fn (object $costable) => Invoice::create([
            'invoice_issuer_id' => $issuer->id, 'amount' => 10, 'invoice_date' => '2026-01-01', 'periodicity' => 'once',
            'costable_type' => $costable->getMorphClass(), 'costable_id' => $costable->getKey(),
        ])->id;
        $leaseInvoice = $create($lease);
        $groupInvoice = $create($managementGroup);

        $migration = require base_path(self::MIGRATION);
        $migration->down();
        $migration->up();

        $this->assertTrue((bool) DB::table('invoices')->where('id', $leaseInvoice)->value('settled_via_billing'));
        $this->assertFalse((bool) DB::table('invoices')->where('id', $groupInvoice)->value('settled_via_billing'));
    }
}
