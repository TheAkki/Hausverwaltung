<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\BackupService;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * Backup (ab Version 3): Alle Belege einer Rechnung stehen unter "files" und kommen
 * beim Import wieder an die Rechnung; ältere Backups mit einem Beleg unter "file"
 * bleiben importierbar, kaputte Einträge werden übersprungen.
 */
class BackupInvoiceReceiptsTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private const DESCRIPTION = 'Rechnung mit Belegen';

    private User $user;

    private ManagementGroup $managementGroup;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->user = User::factory()->create();
        $this->managementGroup = $this->makeManagementGroup($this->user);

        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => 10, 'invoice_date' => '2026-01-01',
            'periodicity' => 'once', 'description' => self::DESCRIPTION,
            'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
        ]);
        FileStorage::disk()->put('invoices/a.pdf', '%PDF-a');
        FileStorage::disk()->put('invoices/b.pdf', '%PDF-b');
        $invoice->receipts()->create(['file_path' => 'invoices/a.pdf', 'original_name' => 'Rechnung.pdf']);
        $invoice->receipts()->create(['file_path' => 'invoices/b.pdf', 'original_name' => 'Gutschrift.pdf']);
        $invoice->receipts()->create(['file_path' => 'invoices/weg.pdf', 'original_name' => 'Fehlt.pdf']);
    }

    /**
     * Exportiert, ändert den Rechnungseintrag in backup.json mit $change und importiert.
     */
    private function exportChangeAndImport(?callable $change = null): Invoice
    {
        $path = app(BackupService::class)->export($this->user->fresh());

        if ($change !== null) {
            $zip = new ZipArchive;
            $zip->open($path);
            $data = json_decode((string) $zip->getFromName('backup.json'), true);
            $data['groups'][0]['management_groups'][0]['invoices'][0] = $change($data['groups'][0]['management_groups'][0]['invoices'][0]);
            $zip->addFromString('backup.json', (string) json_encode($data));
            $zip->close();
        }

        try {
            app(BackupService::class)->import($this->user->fresh(), $path);
        } finally {
            unlink($path);
        }

        return Invoice::where('description', self::DESCRIPTION)->whereKeyNot(Invoice::min('id'))->sole();
    }

    // KI-generiert
    public function test_all_receipts_survive_export_and_import_in_order(): void
    {
        $copy = $this->exportChangeAndImport();

        $receipts = $copy->receipts;
        $this->assertSame(['Rechnung.pdf', 'Gutschrift.pdf'], $receipts->pluck('original_name')->all(), 'ein Beleg ohne Datei entfällt');
        $this->assertSame('%PDF-b', FileStorage::disk()->get($receipts[1]->file_path));
        $this->assertNotSame('invoices/b.pdf', $receipts[1]->file_path);
    }

    // KI-generiert
    public function test_an_older_backup_with_a_single_file_entry_is_imported(): void
    {
        $copy = $this->exportChangeAndImport(function (array $invoice) {
            $invoice['file'] = $invoice['files'][1];
            unset($invoice['files']);

            return $invoice;
        });

        $this->assertSame(['Gutschrift.pdf'], $copy->receipts->pluck('original_name')->all());
        $this->assertSame('%PDF-b', FileStorage::disk()->get($copy->receipts->sole()->file_path));
    }

    // KI-generiert
    public function test_an_older_backup_without_a_file_imports_the_invoice_without_receipts(): void
    {
        $copy = $this->exportChangeAndImport(function (array $invoice) {
            unset($invoice['files']);
            $invoice['file'] = null;

            return $invoice;
        });

        $this->assertCount(0, $copy->receipts);
    }

    // KI-generiert
    public function test_malformed_receipt_entries_are_skipped(): void
    {
        $copy = $this->exportChangeAndImport(function (array $invoice) {
            $invoice['files'] = [
                'kein Eintrag',
                ['original_name' => 'ohne-pfad.pdf'],
                ['path' => ['kein', 'Text'], 'original_name' => 'pfad-als-liste.pdf'],
                ['path' => 'invoices/nicht-im-archiv.pdf', 'original_name' => 'x.pdf'],
                [...$invoice['files'][0], 'original_name' => ['kein', 'Text']],
            ];

            return $invoice;
        });

        $receipt = $copy->receipts->sole();
        $this->assertNull($receipt->original_name);
        $this->assertSame(basename($receipt->file_path), $receipt->displayName());
        $this->assertSame('%PDF-a', FileStorage::disk()->get($receipt->file_path));
    }

    // KI-generiert
    public function test_files_are_stored_uncompressed_and_the_data_is_compressed(): void
    {
        $path = app(BackupService::class)->export($this->user->fresh());
        $zip = new ZipArchive;
        $zip->open($path);

        try {
            $this->assertSame(ZipArchive::CM_DEFLATE, $zip->statName('backup.json')['comp_method']);
            foreach (['files/invoices/a.pdf', 'files/invoices/b.pdf'] as $entry) {
                $this->assertSame(ZipArchive::CM_STORE, $zip->statName($entry)['comp_method'], $entry);
            }
            $this->assertSame('%PDF-a', $zip->getFromName('files/invoices/a.pdf'));
        } finally {
            $zip->close();
            unlink($path);
        }
    }
}
