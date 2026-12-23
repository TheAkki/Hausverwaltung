<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\User;
use App\Services\BackupService;
use App\Support\AppVersion;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

/**
 * Softwareversion in den Metadaten des Backups ("app_version" in backup.json) und der
 * Hinweis darauf beim Import – samt Warnung, wenn das Backup von einer neueren Version
 * stammt. Werte aus dem Backup gelten als Eingabe von außen und werden geprüft.
 */
class BackupAppVersionTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_EMAIL = 'verwaltung@hausverwaltung.test';

    /** Höher als jede Version, die das Repository je haben wird. */
    private const FUTURE_VERSION = '999.0.0+20991231T2359Z';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        config(['app.admin_email' => self::ADMIN_EMAIL]);
    }

    /**
     * @return array<string, mixed>
     */
    private function backupJson(string $zipPath): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath));
        $json = json_decode((string) $zip->getFromName(BackupService::DATA_ENTRY), true);
        $zip->close();
        unlink($zipPath);

        return $json;
    }

    private function importWithVersion(mixed $appVersion, bool $withKey = true): string
    {
        $path = tempnam(sys_get_temp_dir(), 'hv-backup-version-test-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $data = ['format' => BackupService::FORMAT, 'version' => BackupService::VERSION, 'type' => 'user', 'profile' => [], 'groups' => []];
        if ($withKey) {
            $data[BackupService::APP_VERSION_KEY] = $appVersion;
        }
        $zip->addFromString(BackupService::DATA_ENTRY, (string) json_encode($data));
        $zip->close();

        try {
            return app(BackupService::class)->import(User::factory()->create(), $path);
        } finally {
            unlink($path);
        }
    }

    public function test_the_user_backup_names_the_software_version(): void
    {
        $json = $this->backupJson(app(BackupService::class)->export(User::factory()->create()));

        $this->assertArrayHasKey(BackupService::APP_VERSION_KEY, $json);
        $this->assertSame(AppVersion::current(), $json[BackupService::APP_VERSION_KEY]);
        // Das Datenformat bleibt davon unberührt.
        $this->assertSame(BackupService::VERSION, $json['version']);
    }

    public function test_the_full_backup_names_the_software_version(): void
    {
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);

        $json = $this->backupJson(app(BackupService::class)->exportFull($admin));

        $this->assertSame(AppVersion::current(), $json[BackupService::APP_VERSION_KEY]);
    }

    public function test_the_api_backup_names_the_software_version(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('Backup', ['export'])->plainTextToken;

        $response = $this->withToken($token)->get(route('api.backup.export'))->assertOk()->assertDownload();

        $this->assertSame(AppVersion::current(), $this->backupJson($response->getFile()->getPathname())[BackupService::APP_VERSION_KEY]);
    }

    public function test_the_import_names_the_version_of_the_backup(): void
    {
        $summary = $this->importWithVersion(AppVersion::current());

        $this->assertStringContainsString(__('Erstellt mit Version :version.', ['version' => AppVersion::current()]), $summary);
        $this->assertStringNotContainsString('Warnung', $summary);
    }

    public function test_the_import_warns_about_a_backup_from_a_newer_version(): void
    {
        $summary = $this->importWithVersion(self::FUTURE_VERSION);

        $this->assertStringContainsString(self::FUTURE_VERSION, $summary);
        $this->assertStringContainsString(__('Warnung: Das Backup stammt von einer neueren Version als dieser (:current). Angaben, die diese Version nicht kennt, wurden nicht übernommen.', [
            'current' => AppVersion::current(),
        ]), $summary);
    }

    public function test_a_backup_from_a_build_without_tag_gives_no_warning(): void
    {
        $summary = $this->importWithVersion('0.0.0-ga1b2c3d+20991231T2359Z');

        $this->assertStringContainsString('0.0.0-ga1b2c3d+20991231T2359Z', $summary);
        $this->assertStringNotContainsString('Warnung', $summary);
    }

    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function backupsWithoutUsableVersion(): array
    {
        return [
            'älteres Backup ohne Feld' => [null, false],
            'unbekannt (null)' => [null, true],
            'Zahl' => [123, true],
            'Liste' => [['1.0.0'], true],
            'keine Versionsnummer' => ['neueste', true],
            'Markup' => ['<b>9.9.9</b>', true],
            'zu lang' => ['1.0.0-'.str_repeat('x', 80), true],
        ];
    }

    #[DataProvider('backupsWithoutUsableVersion')]
    public function test_a_missing_or_invalid_version_is_ignored(mixed $appVersion, bool $withKey): void
    {
        $summary = $this->importWithVersion($appVersion, $withKey);

        $this->assertSame(__(':groups Gruppe(n) importiert.', ['groups' => 0]), $summary);
    }
}
