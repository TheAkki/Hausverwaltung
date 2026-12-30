<?php

// KI-generiert

namespace Tests\Feature\PythonExport;

use App\Models\Invoice;
use App\Models\User;
use App\Services\PythonExport\ExportScope;
use App\Services\PythonExport\PythonExporter;
use App\Support\ConsoleStreams;
use App\Support\FileStorage;
use Database\Seeders\DocumentationDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Concerns\FakeConsoleStreams;
use Tests\TestCase;
use ZipArchive;

/**
 * php artisan export:python mit den anonymen Daten der Dokumentation: ein ZIP mit
 * daten.py (importieren(hv)) und den Dateien, ohne Bezug zum exportierten Konto.
 */
class ExportPythonDataTest extends TestCase
{
    use RefreshDatabase;

    private const DATA_ENTRY = PythonExporter::FOLDER.'/'.PythonExporter::DATA_FILE;

    private FakeConsoleStreams $streams;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->seed(DocumentationDemoSeeder::class);
        $this->streams = new FakeConsoleStreams;
        $this->app->instance(ConsoleStreams::class, $this->streams);
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hv-python-export-test-'.bin2hex(random_bytes(4));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->directory);
        parent::tearDown();
    }

    private function user(): User
    {
        return User::where('email', DocumentationDemoSeeder::EMAIL)->sole();
    }

    /**
     * @return array<string, string> Eintrag => Inhalt
     */
    private function exported(string $scope = ExportScope::ALL): array
    {
        $target = $this->directory.DIRECTORY_SEPARATOR.'export.zip';
        $this->artisan('export:python', ['email' => DocumentationDemoSeeder::EMAIL, '--scope' => $scope, '--output' => $target])
            ->assertSuccessful();

        return $this->entries($target);
    }

    /**
     * @return array<string, string>
     */
    private function entries(string $zipFile): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipFile));
        $entries = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $entries[$name] = (string) $zip->getFromIndex($i);
        }
        $zip->close();

        return $entries;
    }

    public function test_the_zip_holds_an_import_function_for_every_area(): void
    {
        $source = $this->exported()[self::DATA_ENTRY];

        $this->assertStringContainsString("\ndef importieren(hv):\n", $source);
        $this->assertStringContainsString('gp1 = hv.personal_group()', $source);
        $this->assertStringContainsString("gs1 = hv.group('".DocumentationDemoSeeder::SHARED_GROUP."', create=True", $source);

        foreach (['hv.management_group(', 'hv.rental_unit(', 'hv.tenant(', 'hv.lease(', 'hv.invoice(', 'hv.billing_interval('] as $call) {
            $this->assertStringContainsString($call, $source);
        }

        $this->assertStringContainsString('costs=[', $source);
        $this->assertStringContainsString('Exportiert: 2 Gruppe(n)', $this->streams->errorText());
    }

    public function test_the_data_file_does_not_depend_on_the_exported_account(): void
    {
        $user = $this->user();
        $source = $this->exported()[self::DATA_ENTRY];

        $this->assertStringNotContainsString(DocumentationDemoSeeder::EMAIL, $source);
        $this->assertStringNotContainsString("'".$user->personalGroup()->name."'", $source);
        $this->assertDoesNotMatchRegularExpression('/\b\w+_id=/', $source, 'keine Datenbank-IDs');
    }

    public function test_the_data_file_is_valid_python(): void
    {
        $python = (new ExecutableFinder)->find('python3');

        if ($python === null) {
            $this->markTestSkipped('python3 ist nicht installiert.');
        }

        $process = new Process([$python, '-I', '-c', 'import ast, sys; ast.parse(sys.stdin.read())']);
        $process->setInput($this->exported()[self::DATA_ENTRY]);
        $process->run();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
    }

    public function test_the_personal_scope_leaves_out_shared_groups(): void
    {
        $source = $this->exported(ExportScope::PERSONAL)[self::DATA_ENTRY];

        $this->assertStringContainsString('hv.personal_group()', $source);
        $this->assertStringNotContainsString('hv.group(', $source);
        $this->assertStringNotContainsString(DocumentationDemoSeeder::MANAGEMENT_GROUP, $source);
        $this->assertStringContainsString('Exportiert: 1 Gruppe(n)', $this->streams->errorText());
    }

    public function test_receipts_are_packed_and_missing_ones_reported(): void
    {
        $invoices = Invoice::orderBy('id')->take(2)->get();
        FileStorage::disk()->put('invoices/gespeichert.pdf', 'Beleginhalt');
        $invoices[0]->receipts()->create(['file_path' => 'invoices/gespeichert.pdf', 'original_name' => 'beleg.pdf']);
        $invoices[1]->receipts()->create(['file_path' => 'invoices/fehlt.pdf', 'original_name' => 'fehlt.pdf']);

        $entries = $this->exported();

        $this->assertSame('Beleginhalt', $entries[PythonExporter::FOLDER.'/belege/beleg.pdf']);
        $this->assertStringContainsString("file='belege/beleg.pdf'", $entries[self::DATA_ENTRY]);
        $this->assertStringContainsString('# Hinweis: Beleg: Datei "fehlt.pdf" fehlt', $entries[self::DATA_ENTRY]);
        $this->assertStringContainsString('Hinweis: Beleg: Datei "fehlt.pdf" fehlt', $this->streams->errorText());
    }

    public function test_the_target_file_is_readable_only_by_its_owner(): void
    {
        $target = $this->directory.DIRECTORY_SEPARATOR.'export.zip';

        $this->artisan('export:python', ['email' => DocumentationDemoSeeder::EMAIL, '--output' => $target])->assertSuccessful();

        $this->assertSame(0600, fileperms($target) & 0777);
        $this->assertFileDoesNotExist($target.'.part');
    }

    public function test_the_zip_can_go_to_standard_output(): void
    {
        $this->artisan('export:python', ['email' => strtoupper(DocumentationDemoSeeder::EMAIL)])->assertSuccessful();

        $this->assertStringStartsWith("PK\x03\x04", $this->streams->outputText());
    }

    public function test_a_terminal_an_unknown_account_and_an_unknown_scope_are_refused(): void
    {
        $this->streams->outputIsTerminal = true;
        $this->artisan('export:python', ['email' => DocumentationDemoSeeder::EMAIL])->assertFailed();
        $this->assertStringContainsString('Terminal', $this->streams->errorText());

        $this->streams->outputIsTerminal = false;
        $this->artisan('export:python', ['email' => 'niemand@example.org'])->assertFailed();
        $this->assertStringContainsString('Kein Konto mit der E-Mail-Adresse niemand@example.org', $this->streams->errorText());

        $this->artisan('export:python', ['email' => DocumentationDemoSeeder::EMAIL, '--scope' => 'alles'])->assertFailed();
        $this->assertStringContainsString('Unbekannter Umfang "alles"', $this->streams->errorText());
        $this->assertSame('', $this->streams->outputText());
    }

    public function test_an_unwritable_target_is_reported(): void
    {
        $target = $this->directory.DIRECTORY_SEPARATOR.'fehlt'.DIRECTORY_SEPARATOR.'export.zip';

        $this->artisan('export:python', ['email' => DocumentationDemoSeeder::EMAIL, '--output' => $target])->assertFailed();

        $this->assertStringContainsString('ist nicht beschreibbar', $this->streams->errorText());
    }

    public function test_an_account_without_data_gets_an_empty_import_function(): void
    {
        $user = User::factory()->create();
        $target = $this->directory.DIRECTORY_SEPARATOR.'leer.zip';

        app(PythonExporter::class)->export($user, ExportScope::PERSONAL, $target);

        $source = $this->entries($target)[self::DATA_ENTRY];
        $this->assertStringContainsString('gp1 = hv.personal_group()', $source);
        $this->assertStringNotContainsString($user->email, $source);
    }
}
