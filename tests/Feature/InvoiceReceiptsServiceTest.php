<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\User;
use App\Services\InvoiceReceipts;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * InvoiceReceipts: gemeinsame Beleglogik für Web, API und Seeder.
 */
class InvoiceReceiptsServiceTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private Invoice $invoice;

    private InvoiceReceipts $receipts;

    /** @var list<string> angelegte Testdateien außerhalb der Disk */
    private array $localFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $user = User::factory()->create();
        $managementGroup = $this->makeManagementGroup($user);
        $this->invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($user)->id, 'amount' => 10, 'invoice_date' => '2026-01-01', 'periodicity' => 'once',
            'costable_type' => $managementGroup->getMorphClass(), 'costable_id' => $managementGroup->id,
        ]);
        $this->receipts = app(InvoiceReceipts::class);
    }

    private function localFile(string $name, string $contents = '%PDF-1.4'): string
    {
        $path = sys_get_temp_dir().'/hv-receipt-test-'.uniqid().'/'.$name;
        mkdir(dirname($path));
        file_put_contents($path, $contents);
        $this->localFiles[] = $path;

        return $path;
    }

    protected function tearDown(): void
    {
        foreach ($this->localFiles as $path) {
            @unlink($path);
            @rmdir(dirname($path));
        }

        parent::tearDown();
    }

    // KI-generiert
    public function test_attaching_the_same_file_name_from_disk_again_keeps_the_existing_receipt(): void
    {
        $first = $this->receipts->attachPath($this->invoice, $this->localFile('rechnung.pdf'));
        $again = $this->receipts->attachPath($this->invoice, $this->localFile('rechnung.pdf', '%PDF-anders'));
        $other = $this->receipts->attachPath($this->invoice, $this->localFile('gutschrift.pdf'));

        $this->assertTrue($first->is($again));
        $this->assertFalse($first->is($other));
        $this->assertCount(2, FileStorage::disk()->allFiles());
    }

    // KI-generiert
    public function test_a_file_from_disk_with_a_forbidden_type_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Der Beleg "notiz.txt" hat keinen erlaubten Dateityp');

        $this->receipts->attachPath($this->invoice, $this->localFile('notiz.txt', 'Text'));
    }

    // KI-generiert
    public function test_a_request_without_files_or_removals_changes_nothing(): void
    {
        $this->receipts->attach($this->invoice, UploadedFile::fake()->create('a.pdf', 1), 'a.pdf');

        $this->receipts->applyRequest(Request::create('/', 'PUT'), $this->invoice);
        $this->receipts->applyRequest(Request::create('/', 'PUT', [InvoiceReceipts::FIELD_REMOVE => []]), $this->invoice);

        $this->assertSame(['a.pdf'], $this->invoice->receipts()->pluck('original_name')->all());
    }

    // KI-generiert
    public function test_remove_all_deletes_every_receipt_and_its_file(): void
    {
        $a = $this->receipts->attach($this->invoice, UploadedFile::fake()->create('a.pdf', 1), 'a.pdf');
        $b = $this->receipts->attach($this->invoice, UploadedFile::fake()->create('b.pdf', 1), 'b.pdf');

        $this->receipts->removeAll($this->invoice);

        $this->assertSame(0, $this->invoice->receipts()->count());
        FileStorage::disk()->assertMissing([$a->file_path, $b->file_path]);
    }

    // KI-generiert
    public function test_the_json_of_a_receipt_shows_only_id_and_name(): void
    {
        $receipt = $this->receipts->attach($this->invoice, UploadedFile::fake()->create('a.pdf', 1), 'a.pdf');

        $this->assertEqualsCanonicalizing(['id' => $receipt->id, 'original_name' => 'a.pdf'], $receipt->toArray());
        $this->assertArrayNotHasKey('file_path', $receipt->toArray());
    }
}
