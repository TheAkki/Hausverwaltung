<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Die Migration übernimmt den bisherigen Beleg einer Rechnung (file_path,
 * file_original_name) in invoice_receipts; beim Zurückrollen bleibt der erste Beleg
 * je Rechnung an der Rechnung.
 */
class InvoiceReceiptsMigrationTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_11_28_000001_create_invoice_receipts_table.php';

    // KI-generiert
    public function test_rolling_back_keeps_the_first_receipt_and_migrating_again_moves_it_back(): void
    {
        $user = User::factory()->create();
        $managementGroup = $this->makeManagementGroup($user);
        $create = fn () => Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($user)->id, 'amount' => 10, 'invoice_date' => '2026-01-01', 'periodicity' => 'once',
            'costable_type' => $managementGroup->getMorphClass(), 'costable_id' => $managementGroup->id,
        ]);
        $withTwo = $create();
        $withTwo->receipts()->create(['file_path' => 'invoices/a.pdf', 'original_name' => 'Rechnung.pdf']);
        $withTwo->receipts()->create(['file_path' => 'invoices/b.pdf', 'original_name' => 'Gutschrift.pdf']);
        $without = $create();

        $migration = require base_path(self::MIGRATION);
        $migration->down();

        $this->assertFalse(Schema::hasTable('invoice_receipts'));
        $this->assertSame(
            ['file_path' => 'invoices/a.pdf', 'file_original_name' => 'Rechnung.pdf'],
            (array) DB::table('invoices')->where('id', $withTwo->id)->first(['file_path', 'file_original_name']),
        );
        $this->assertNull(DB::table('invoices')->where('id', $without->id)->value('file_path'));

        $migration->up();

        $this->assertFalse(Schema::hasColumn('invoices', 'file_path'));
        $this->assertSame(['Rechnung.pdf'], $withTwo->receipts()->pluck('original_name')->all());
        $this->assertSame('invoices/a.pdf', $withTwo->receipts()->value('file_path'));
        $this->assertSame(0, $without->receipts()->count());
    }
}
