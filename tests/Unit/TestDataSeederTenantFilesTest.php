<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\Tenant;
use App\Support\FileStorage;
use Database\Seeders\TestDataSeeder;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * "Dateien" eines Mieters in den Seed-Daten (Konzept.md "## Testdaten", Mieter-*):
 * Liste oder einzelner Pfad, relativ zur Seed-Datei – wie beim Mietvertrag.
 */
class TestDataSeederTenantFilesTest extends TestDataSeederTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
    }

    /**
     * @param  string  $dateien  YAML-Zeile(n) unter dem Mieter, bereits eingerückt
     */
    private function seedWith(string $dateien = ''): void
    {
        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Datei User"
            Passwort: "geheim123"

            Mieter-1:
                Vorname: "Erika"
                Name: "Muster"
                Straße: "A"
                PLZ: 1
                Ort: "B"
        {$dateien}
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    private function file(string $name, string $contents = '%PDF-1.4'): void
    {
        file_put_contents($this->fixturePath($name), $contents);
    }

    /**
     * @return list<string>
     */
    private function documentNames(): array
    {
        return Tenant::sole()->documents()->orderBy('id')->pluck('original_name')->all();
    }

    // KI-generiert
    public function test_every_listed_file_becomes_a_tenant_document(): void
    {
        $this->file('ausweis.pdf', '%PDF-ausweis');
        $this->file('schufa.png', 'PNG');

        $this->seedWith(<<<'YAML'
                Dateien:
                    - ausweis.pdf
                    - schufa.png
        YAML);

        $this->assertSame(['ausweis.pdf', 'schufa.png'], $this->documentNames());
        $document = Tenant::sole()->documents()->first();
        $this->assertSame('%PDF-ausweis', FileStorage::disk()->get($document->file_path));
        $this->assertStringStartsWith(FileStorage::directory(FileStorage::TENANT_DOCUMENTS).'/', $document->file_path);
    }

    // KI-generiert
    public function test_a_single_path_without_a_list_is_one_document(): void
    {
        $this->file('ausweis.pdf');

        $this->seedWith('        Dateien: ausweis.pdf');

        $this->assertSame(['ausweis.pdf'], $this->documentNames());
    }

    // KI-generiert
    public function test_seeding_again_does_not_duplicate_documents_and_adds_new_ones(): void
    {
        $this->file('a.pdf');
        $this->file('b.pdf');
        $this->seedWith('        Dateien: [a.pdf]');

        $this->seedWith('        Dateien: [a.pdf, b.pdf]');

        $this->assertSame(['a.pdf', 'b.pdf'], $this->documentNames());
        $this->assertCount(2, FileStorage::disk()->allFiles());
    }

    // KI-generiert
    public function test_a_tenant_without_files_has_no_documents(): void
    {
        $this->seedWith();

        $this->assertSame([], $this->documentNames());
    }

    // KI-generiert
    public function test_a_missing_file_aborts_with_the_tenant_in_the_message(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Mieter "Erika Muster", Dateien: Referenzierte Datei nicht gefunden: "fehlt.pdf"');

        $this->seedWith('        Dateien: [fehlt.pdf]');
    }

    // KI-generiert
    public function test_a_forbidden_type_is_rejected(): void
    {
        $this->file('skript.sh', 'echo');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Das Dokument "skript.sh" hat keinen erlaubten Dateityp');

        $this->seedWith('        Dateien: [skript.sh]');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidDateien(): array
    {
        return [
            'leere Liste' => ['        Dateien: []'],
            'leerer Eintrag' => ['        Dateien: [""]'],
            'Zahl in der Liste' => ['        Dateien: [42]'],
            'Zuordnung statt Liste' => ['        Dateien: { ausweis: a.pdf }'],
            'Zahl statt Pfad' => ['        Dateien: 42'],
        ];
    }

    // KI-generiert
    #[DataProvider('invalidDateien')]
    public function test_an_invalid_dateien_entry_aborts_the_seed(string $dateien): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/^Mieter "Erika Muster": "Dateien" (muss eine Liste von Pfaden sein|enthält einen leeren oder ungültigen Pfad)/');

        $this->seedWith($dateien);
    }
}
