<?php

namespace Tests\Feature\Backup;

use App\Enums\GroupRole;
use App\Models\BackupRun;
use App\Models\Group;
use App\Models\User;
use App\Services\BackupEncryption;
use App\Services\BackupService;
use App\Support\BackupPasswordFile;
use App\Support\ConsoleStreams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BackupJson;
use Tests\Concerns\BackupRunFixtures;
use Tests\TestCase;
use ZipArchive;

// KI-generiert
class BackupCommandsTest extends TestCase
{
    use BackupRunFixtures, RefreshDatabase;

    private const ADMIN_EMAIL = 'admin@example.test';

    private const PASSWORD = 'ein-langes-backup-passwort';

    /** Streams im Speicher; $terminal sagt, ob Ein- bzw. Ausgabe ein Terminal wären. */
    private FakeConsoleStreams $streams;

    protected function setUp(): void
    {
        parent::setUp();
        // Unabhängig von ADMIN_EMAIL in der .env (in der CI leer)
        config(['app.admin_email' => self::ADMIN_EMAIL]);
        $this->setUpBackupRuns();
        @mkdir($this->backupDirectory, 0700, true);
        $this->streams = new FakeConsoleStreams;
        $this->app->instance(ConsoleStreams::class, $this->streams);
    }

    private function target(string $name): string
    {
        return $this->backupDirectory.DIRECTORY_SEPARATOR.$name;
    }

    private function passwordFile(string $content): string
    {
        $path = $this->target('passwort-'.bin2hex(random_bytes(3)));
        file_put_contents($path, $content);

        return $path;
    }

    private function ownGroup(User $user, string $name): Group
    {
        $group = Group::create(['name' => $name, 'owner_id' => $user->id]);
        $group->users()->attach($user->id, ['role' => GroupRole::Admin->value]);

        return $group;
    }

    /** Ein Benutzer-Backup von $user als Datei im Testverzeichnis. */
    private function userBackup(User $user, ?string $password = null): string
    {
        return app(BackupService::class)->export($user, $password, $this->target('quelle-'.bin2hex(random_bytes(3)).'.zip'));
    }

    public function test_export_writes_a_complete_private_full_backup(): void
    {
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);
        $target = $this->target('gesamt.zip');

        $this->artisan('backup:export', ['--output' => $target])->assertSuccessful();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($target));
        $this->assertSame('full', BackupJson::decode($zip)['type']);
        $zip->close();
        $this->assertSame(0600, fileperms($target) & 0777);
        $this->assertFileDoesNotExist($target.'.part');
        $this->assertStringContainsString('(unverschlüsselt)', $this->streams->errorText());
        $this->assertNull(BackupRun::sole()->file_path);
        $this->assertNotNull($admin);
    }

    public function test_export_of_a_user_with_a_password_file_is_encrypted(): void
    {
        $user = User::factory()->create(['email' => 'nutzer@example.org']);
        $target = $this->target('nutzer.zip');

        $this->artisan('backup:export', ['--user' => ' Nutzer@Example.org ', '--output' => $target, '--password-file' => $this->passwordFile(self::PASSWORD."\r\n")])
            ->assertSuccessful();

        $zip = new ZipArchive;
        $zip->open($target);
        $this->assertNotSame(0, $zip->statName('backup.json')['encryption_method']);
        $zip->setPassword(self::PASSWORD);
        $this->assertSame($user->email, BackupJson::decode($zip)['exported_by']);
        $zip->close();
        $this->assertStringNotContainsString('(unverschlüsselt)', $this->streams->errorText());
    }

    public function test_export_to_standard_output(): void
    {
        $user = User::factory()->create();

        $this->artisan('backup:export', ['--user' => $user->email])->assertSuccessful();

        $this->assertStringStartsWith("PK\x03\x04", $this->streams->outputText());
    }

    public function test_export_refuses_a_terminal_and_unknown_accounts(): void
    {
        $this->streams->outputIsTerminal = true;
        $this->artisan('backup:export')->assertFailed();
        $this->assertStringContainsString('Terminal', $this->streams->errorText());

        $this->streams->outputIsTerminal = false;
        $this->artisan('backup:export', ['--user' => 'niemand@example.org'])->assertFailed();
        $this->assertStringContainsString('Kein Konto mit der E-Mail-Adresse niemand@example.org', $this->streams->errorText());
        $this->assertSame(0, BackupRun::count());
    }

    public function test_export_reports_a_target_that_cannot_be_written(): void
    {
        $user = User::factory()->create();
        $target = $this->target('fehlt/backup.zip');

        $this->artisan('backup:export', ['--user' => $user->email, '--output' => $target])->assertFailed();

        $this->assertStringContainsString('ist nicht beschreibbar', $this->streams->errorText());
        $this->assertFileDoesNotExist($target.'.part');
        $this->assertNull(BackupRun::sole()->file_path);
    }

    public function test_export_reports_a_failed_run(): void
    {
        $user = User::factory()->create();
        config(['backup.max_megabytes' => 0.000001]);
        $service = \Mockery::mock(BackupService::class);
        $service->shouldReceive('export')->andThrow(new \RuntimeException('Kaputt'));
        $this->app->instance(BackupService::class, $service);

        $this->artisan('backup:export', ['--user' => $user->email, '--output' => $this->target('x.zip')])->assertFailed();

        $this->assertStringContainsString('Fehler: Kaputt', $this->streams->errorText());
    }

    public function test_a_bad_password_file_stops_the_export(): void
    {
        $user = User::factory()->create();

        foreach (['' => 'ist leer', 'kurz' => 'Backup-Passwort'] as $content => $message) {
            $this->artisan('backup:export', ['--user' => $user->email, '--password-file' => $this->passwordFile((string) $content)])->assertFailed();
            $this->assertStringContainsString($message, $this->streams->errorText());
        }

        $this->artisan('backup:export', ['--user' => $user->email, '--password-file' => $this->target('fehlt')])->assertFailed();
        $this->assertStringContainsString('ist nicht lesbar', $this->streams->errorText());
    }

    public function test_the_password_file_keeps_inner_spaces(): void
    {
        $this->assertSame(' '.self::PASSWORD.' ', app(BackupPasswordFile::class)->read($this->passwordFile(' '.self::PASSWORD." \n")));
    }

    public function test_import_from_a_file_adds_the_groups(): void
    {
        $user = User::factory()->create();
        $this->ownGroup($user, 'Gesichert');
        $backup = $this->userBackup($user, self::PASSWORD);

        $this->artisan('backup:import', ['file' => $backup, '--user' => $user->email, '--password-file' => $this->passwordFile(self::PASSWORD)])
            ->assertSuccessful();

        $this->assertSame(2, Group::where('name', 'Gesichert')->count());
        $this->assertFileExists($backup);
        $this->assertSame(BackupRun::STATUS_DONE, BackupRun::sole()->status);
    }

    public function test_import_from_standard_input_and_duplicates(): void
    {
        $user = User::factory()->create();
        $this->ownGroup($user, 'Gesichert');
        $backup = $this->userBackup($user);

        $this->streams->setInput((string) file_get_contents($backup));
        $this->artisan('backup:import', ['file' => '-', '--user' => $user->email])->assertSuccessful();

        $this->streams->setInput((string) file_get_contents($backup));
        $this->artisan('backup:import', ['file' => '-', '--user' => $user->email])->assertFailed();
        $this->assertStringContainsString('--confirm-duplicate', $this->streams->errorText());

        $this->streams->setInput((string) file_get_contents($backup));
        $this->artisan('backup:import', ['file' => '-', '--user' => $user->email, '--confirm-duplicate' => true])->assertSuccessful();

        $this->assertSame(3, Group::where('name', 'Gesichert')->count());
        $this->assertSame([], glob($this->backupDirectory.'/work/stdin-*') ?: []);
    }

    public function test_replace_asks_first_and_can_be_forced(): void
    {
        $user = User::factory()->create();
        $group = $this->ownGroup($user, 'Gesichert');
        $backup = $this->userBackup($user);
        $group->update(['name' => 'Geändert']);

        $this->artisan('backup:import', ['file' => $backup, '--user' => $user->email, '--replace' => true])
            ->expectsConfirmation('Den vorhandenen Stand durch das Backup ersetzen? Ersetzte Daten sind danach endgültig weg.', 'no')
            ->assertFailed();
        $this->assertSame('Geändert', $group->refresh()->name);

        $this->artisan('backup:import', ['file' => $backup, '--user' => $user->email, '--replace' => true, '--no-interaction' => true])
            ->assertFailed();
        $this->assertStringContainsString('--force', $this->streams->errorText());

        $this->artisan('backup:import', ['file' => $backup, '--user' => $user->email, '--replace' => true, '--force' => true])
            ->assertSuccessful();
        $this->assertSame(1, Group::where('name', 'Gesichert')->count());
        $this->assertSame(0, Group::where('name', 'Geändert')->count());
        $this->assertStringContainsString('Ersetzt: 2, neu: 0', $this->streams->errorText());
    }

    public function test_import_refuses_missing_input(): void
    {
        $user = User::factory()->create();

        $this->artisan('backup:import', ['file' => $this->target('fehlt.zip'), '--user' => $user->email])->assertFailed();
        $this->assertStringContainsString('Datei nicht gefunden', $this->streams->errorText());

        $this->streams->inputIsTerminal = true;
        $this->artisan('backup:import', ['file' => '-', '--user' => $user->email])->assertFailed();
        $this->assertStringContainsString('Standardeingabe', $this->streams->errorText());

        $this->streams->inputIsTerminal = false;
        $this->artisan('backup:import', ['file' => '-', '--user' => 'niemand@example.org'])->assertFailed();
        $this->assertStringContainsString('Kein Konto', $this->streams->errorText());
    }

    public function test_import_refuses_too_large_input_and_reports_failed_runs(): void
    {
        $user = User::factory()->create();
        config(['backup.max_megabytes' => 1 / 1024]);

        $this->streams->setInput(str_repeat('x', 2048));
        $this->artisan('backup:import', ['file' => '-', '--user' => $user->email])->assertFailed();
        $this->assertStringContainsString('größer als', $this->streams->errorText());
        $this->assertSame([], glob($this->backupDirectory.'/work/stdin-*') ?: []);

        $broken = $this->target('kaputt.zip');
        file_put_contents($broken, 'kein zip');
        $this->artisan('backup:import', ['file' => $broken, '--user' => $user->email])->assertFailed();
        $this->assertStringContainsString('kein lesbares ZIP-Archiv', $this->streams->errorText());
    }

    public function test_import_reports_a_failed_run(): void
    {
        $user = User::factory()->create();
        $backup = $this->userBackup($user);
        $service = \Mockery::mock(BackupService::class, [new BackupEncryption])->makePartial();
        $service->shouldReceive('import')->andThrow(new \RuntimeException('Ungültige Daten'));
        $this->app->instance(BackupService::class, $service);

        $this->artisan('backup:import', ['file' => $backup, '--user' => $user->email])->assertFailed();

        $this->assertStringContainsString('Fehler: Ungültige Daten', $this->streams->errorText());
        $this->assertSame(BackupRun::STATUS_FAILED, BackupRun::sole()->status);
    }

    public function test_export_does_not_replace_a_directory(): void
    {
        $user = User::factory()->create();
        $target = $this->target('ordner');
        mkdir($target);

        $this->artisan('backup:export', ['--user' => $user->email, '--output' => $target])->assertFailed();

        $this->assertDirectoryExists($target);
        $this->assertFileDoesNotExist($target.'.part');
    }

    public function test_a_user_backup_needs_an_account(): void
    {
        $backup = $this->userBackup(User::factory()->create());

        $this->artisan('backup:import', ['file' => $backup])->assertFailed();

        $this->assertStringContainsString('braucht das Konto', $this->streams->errorText());
    }
}

/**
 * Ersatz für die Streams der Konsole: Ein- und Ausgabe im Speicher.
 */
class FakeConsoleStreams extends ConsoleStreams
{
    public bool $outputIsTerminal = false;

    public bool $inputIsTerminal = false;

    /** @var resource */
    private $in;

    /** @var resource */
    private $out;

    /** @var resource */
    private $err;

    public function __construct()
    {
        $this->in = fopen('php://memory', 'w+b');
        $this->out = fopen('php://memory', 'w+b');
        $this->err = fopen('php://memory', 'w+b');
    }

    public function setInput(string $content): void
    {
        $this->in = fopen('php://memory', 'w+b');
        fwrite($this->in, $content);
        rewind($this->in);
    }

    public function input()
    {
        return $this->in;
    }

    public function output()
    {
        return $this->out;
    }

    public function errors()
    {
        return $this->err;
    }

    public function outputIsTerminal(): bool
    {
        return $this->outputIsTerminal;
    }

    public function inputIsTerminal(): bool
    {
        return $this->inputIsTerminal;
    }

    public function outputText(): string
    {
        return (string) stream_get_contents($this->out, -1, 0);
    }

    public function errorText(): string
    {
        return (string) stream_get_contents($this->err, -1, 0);
    }
}
