<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\ManagementGroup;
use App\Models\RentPayment;
use App\Models\User;
use App\Services\BackupService;
use App\Services\Tags\RecordTags;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\TagFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * Backup-Export ohne Abfrage je Datensatz: Tags und Termine der Rechnungen sowie die
 * Konten der Mietzahlungen werden mitgeladen. Mehr Rechnungen dürfen nicht mehr
 * Abfragen auf diese Tabellen bedeuten – und der Inhalt bleibt in derselben Reihenfolge.
 */
class BackupExportQueriesTest extends TestCase
{
    use RefreshDatabase;
    use TagFixtures;

    private User $user;

    private ManagementGroup $managementGroup;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->user = User::factory()->create();
        $this->managementGroup = $this->managementGroupOf($this->user);
    }

    private function manualInvoice(string $description): Invoice
    {
        $invoice = $this->invoiceIn($this->managementGroup, $description);
        $invoice->update(['periodicity' => 'manual']);
        $invoice->occurrences()->create(['occurrence_date' => '2026-03-01', 'amount' => 30]);
        $invoice->occurrences()->create(['occurrence_date' => '2026-02-01', 'amount' => 20]);
        app(RecordTags::class)->sync($invoice, ['Wasser', 'AA']);

        return $invoice;
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, int>} Daten, Abfragen je Tabelle
     */
    private function export(): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $path = app(BackupService::class)->export($this->user->fresh());
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $zip = new ZipArchive;
        $zip->open($path);
        $data = json_decode((string) $zip->getFromName('backup.json'), true);
        $zip->close();
        @unlink($path);

        $counts = [];
        foreach (['invoice_tag', 'invoice_occurrences', 'account_rent_payment'] as $table) {
            $counts[$table] = collect($queries)->filter(fn (array $query) => str_contains($query['query'], '"'.$table.'"'))->count();
        }

        return [$data, $counts];
    }

    // KI-generiert
    public function test_more_invoices_do_not_mean_more_queries_for_tags_and_occurrences(): void
    {
        $this->manualInvoice('Erste');
        [, $few] = $this->export();

        foreach (range(1, 4) as $number) {
            $this->manualInvoice('Weitere '.$number);
        }
        [$data, $many] = $this->export();

        $this->assertSame($few['invoice_tag'], $many['invoice_tag']);
        $this->assertSame($few['invoice_occurrences'], $many['invoice_occurrences']);
        $this->assertCount(5, $data['groups'][0]['management_groups'][0]['invoices']);
    }

    // KI-generiert
    public function test_tags_and_occurrences_keep_their_order(): void
    {
        $this->manualInvoice('Reihenfolge');

        [$data] = $this->export();
        $invoice = $data['groups'][0]['management_groups'][0]['invoices'][0];

        $this->assertSame(['AA', 'Wasser'], $invoice['tags']);
        // Nach Id, also in der Reihenfolge des Anlegens.
        $this->assertSame(['2026-03-01', '2026-02-01'], array_column($invoice['occurrences'], 'occurrence_date'));
    }

    // KI-generiert
    public function test_accounts_of_rent_payments_are_loaded_with_the_payments(): void
    {
        $this->managementGroup->update(['kontosystem_enabled' => true]);
        $account = $this->managementGroup->accounts()->create(['name' => 'Giro', 'initial_balance' => 0, 'is_default' => true]);
        $interval = $this->leaseIn($this->managementGroup)->leaseIntervals()->firstOrFail();
        foreach (['2026-01-01', '2026-02-01', '2026-03-01'] as $month) {
            $payment = RentPayment::firstOrCreate(['lease_interval_id' => $interval->id, 'period_date' => $month], ['amount' => 500]);
            $payment->accounts()->syncWithoutDetaching([$account->id => ['amount' => 500]]);
        }

        [$data, $counts] = $this->export();
        $payments = $data['groups'][0]['management_groups'][0]['management_units'][0]['rental_units'][0]['leases'][0]['intervals'][0]['rent_payments'];

        $this->assertSame(1, $counts['account_rent_payment']);
        $this->assertNotEmpty($payments);
        foreach ($payments as $payment) {
            $this->assertCount(1, $payment['accounts']);
            $this->assertSame($account->id, $payment['accounts'][0]['ref']);
            $this->assertEquals(500, $payment['accounts'][0]['amount']);
        }
    }
}
