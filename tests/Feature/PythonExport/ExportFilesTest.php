<?php

// KI-generiert

namespace Tests\Feature\PythonExport;

use App\Services\PythonExport\ExportFiles;
use App\Support\FileStorage;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ExportFilesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
    }

    private function stored(string $path, string $content): string
    {
        FileStorage::disk()->put($path, $content);

        return $path;
    }

    public function test_a_file_keeps_its_original_name_and_is_stored_once(): void
    {
        $files = new ExportFiles;
        $path = $this->stored('invoices/abc123.pdf', 'Beleg');

        $this->assertSame('belege/scan.pdf', $files->add(ExportFiles::RECEIPTS, $path, 'scan.pdf'));
        $this->assertSame('belege/scan.pdf', $files->add(ExportFiles::RECEIPTS, $path, 'scan.pdf'));

        $this->assertSame(['belege/scan.pdf' => FileStorage::disk()->path($path)], $files->entries());
    }

    public function test_another_file_with_the_same_name_goes_to_a_numbered_folder(): void
    {
        $files = new ExportFiles;
        $first = $this->stored('a.pdf', 'eins');
        $second = $this->stored('b.pdf', 'zwei');
        $third = $this->stored('c.pdf', 'drei');

        $this->assertSame('belege/scan.pdf', $files->add(ExportFiles::RECEIPTS, $first, 'scan.pdf'));
        $this->assertSame('belege/2/scan.pdf', $files->add(ExportFiles::RECEIPTS, $second, 'scan.pdf'));
        $this->assertSame('belege/3/scan.pdf', $files->add(ExportFiles::RECEIPTS, $third, 'scan.pdf'));
        $this->assertSame('dokumente/scan.pdf', $files->add(ExportFiles::DOCUMENTS, $second, 'scan.pdf'));
    }

    public function test_missing_files_are_listed_and_empty_paths_ignored(): void
    {
        $files = new ExportFiles;

        $this->assertNull($files->add(ExportFiles::RECEIPTS, 'fehlt.pdf', 'fehlt.pdf'));
        $this->assertNull($files->add(ExportFiles::RECEIPTS, null, 'x.pdf'));
        $this->assertNull($files->add(ExportFiles::RECEIPTS, '', 'x.pdf'));

        $this->assertSame(['fehlt.pdf'], $files->missing());
        $this->assertSame([], $files->entries());
    }

    public function test_without_original_name_the_stored_name_is_used(): void
    {
        $files = new ExportFiles;
        $path = $this->stored('templates/kopf.png', 'Bild');

        $this->assertSame('dateien/kopf.png', $files->add(ExportFiles::TEMPLATE_FILES, $path, null));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function names(): array
    {
        return [
            'Pfad wird abgeschnitten' => ['../../etc/passwd', '', 'passwd'],
            'Windows-Pfad' => ['C:\\Users\\x\\scan.pdf', '', 'scan.pdf'],
            'Steuerzeichen' => ["sc\x00an\n.pdf", '', 'scan.pdf'],
            'Punkte' => ['..', 'speicher/datei.pdf', 'datei.pdf'],
            'leer' => ['', '', 'datei'],
            'ungültiges UTF-8' => ["\xFF\xFE.pdf", 'x/ersatz.pdf', 'ersatz.pdf'],
            'Umlaute bleiben' => ['Größe.pdf', '', 'Größe.pdf'],
        ];
    }

    #[DataProvider('names')]
    public function test_names_are_made_safe_for_unpacking(string $original, string $storagePath, string $expected): void
    {
        $this->assertSame($expected, ExportFiles::safeName($original, $storagePath));
    }

    public function test_long_names_are_cut_without_breaking_a_character(): void
    {
        $name = ExportFiles::safeName(str_repeat('ä', 150).'.pdf');

        $this->assertLessThanOrEqual(200, strlen($name));
        $this->assertTrue(mb_check_encoding($name, 'UTF-8'));
    }
}
