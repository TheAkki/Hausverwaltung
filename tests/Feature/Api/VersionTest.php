<?php

// KI-generiert

namespace Tests\Feature\Api;

use App\Models\User;
use App\Support\AppVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Software Version auslesen" (Konzept.md "## API"): GET /api/version liefert den
 * Inhalt der Datei VERSION; eine fehlende oder unsinnige Datei ergibt null.
 */
class VersionTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = tempnam(sys_get_temp_dir(), 'hv-version-');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function versionOf(string $content): ?string
    {
        file_put_contents($this->file, $content);

        return AppVersion::current($this->file);
    }

    public function test_the_endpoint_returns_the_version_of_the_version_file(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')->getJson(route('api.version'))
            ->assertOk()
            ->assertExactJson(['version' => AppVersion::current()]);

        $this->assertNotNull(AppVersion::current(), 'Die Datei VERSION im Projektverzeichnis fehlt oder ist ungültig.');
    }

    public function test_the_version_needs_a_login(): void
    {
        $this->getJson(route('api.version'))->assertUnauthorized();
    }

    public function test_valid_versions_are_read_without_surrounding_whitespace(): void
    {
        $this->assertSame('1.0.0', $this->versionOf("1.0.0\n"));
        $this->assertSame('2.10.3-rc.1', $this->versionOf('  2.10.3-rc.1 '));
        $this->assertSame('1.2.3+build.7', $this->versionOf('1.2.3+build.7'));
    }

    public function test_missing_or_invalid_files_give_no_version(): void
    {
        $this->assertNull(AppVersion::current($this->file.'-fehlt'));
        $this->assertNull(AppVersion::current(sys_get_temp_dir()));
        foreach (['', 'Version 1', '1.0', '<?php echo 1;', '1.0.0'.str_repeat('a', 80), "1.0.0\n2.0.0"] as $content) {
            $this->assertNull($this->versionOf($content), $content);
        }
    }
}
