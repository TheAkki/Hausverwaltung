<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\BillingTemplate;
use App\Support\FileStorage;
use Database\Seeders\TestDataSeeder;
use Illuminate\Support\Facades\Storage;

/**
 * Seed-Format der Vorlagen: "Footer-Image" und "Images" (Name: Pfad) neben "Image".
 */
class TestDataSeederTemplateImagesTest extends TestDataSeederTestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function image(string $name): string
    {
        $path = sys_get_temp_dir().'/testdata-seeder-'.uniqid().'-'.$name;
        file_put_contents($path, base64_decode(self::PNG));
        $this->files[] = $path;

        return $path;
    }

    private function seedTemplate(string $templateYaml): void
    {
        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Vorlagenbilder"
            Passwort: "geheim123"

            Group-1:
                Name: "Bildergruppe"
                Groups:
                    - Verwaltungsgruppe-1
                Templates:
                    Template-0:
                        Name: "Mit Bildern"
                        Content: "Inhalt"
        {$templateYaml}

            Verwaltungsgruppe-1:
                Beschreibung: "Bilder-VG"
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    public function test_footer_image_and_named_images_are_uploaded(): void
    {
        $footer = $this->image('fuss.png');
        $logo = $this->image('logo.png');
        $signature = $this->image('unterschrift.png');

        $this->seedTemplate(<<<YAML
                        Footer-Image: {$footer}
                        Images:
                            logo: {$logo}
                            unterschrift: {$signature}
        YAML);

        $template = BillingTemplate::where('name', 'Mit Bildern')->sole();
        FileStorage::disk()->assertExists($template->footer_image_path);
        $this->assertSame(['logo', 'unterschrift'], $template->images()->pluck('name')->all());
        $this->assertSame(basename($signature), $template->images()->where('name', 'unterschrift')->value('original_name'));
    }

    public function test_images_must_be_a_mapping_of_names_to_paths(): void
    {
        $logo = $this->image('logo.png');

        $this->expectExceptionMessage('"Images" muss eine Zuordnung Name: Pfad sein.');
        $this->seedTemplate(<<<YAML
                        Images:
                            - {$logo}
        YAML);
    }

    public function test_an_invalid_image_name_names_template_and_image(): void
    {
        $logo = $this->image('logo.png');

        $this->expectExceptionMessage('Template "Mit Bildern", Bild "Großes Logo"');
        $this->seedTemplate(<<<YAML
                        Images:
                            "Großes Logo": {$logo}
        YAML);
    }

    public function test_a_missing_image_file_is_an_error(): void
    {
        $this->expectExceptionMessage('Referenzierte Datei nicht gefunden');
        $this->seedTemplate(<<<'YAML'
                        Footer-Image: gibt/es/nicht.png
        YAML);
    }
}
