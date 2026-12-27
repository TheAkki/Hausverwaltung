<?php

namespace Tests\Feature\Backup;

use App\Models\InvoiceReceipt;
use App\Models\User;
use App\Services\Backup\BackupArchive;
use App\Services\Backup\BackupRunException;
use App\Services\Backup\BackupStorage;
use App\Services\BackupEncryption;
use App\Services\BackupService;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BackupRunFixtures;
use Tests\TestCase;
use ZipArchive;

// KI-generiert
class BackupArchiveTest extends TestCase
{
    use BackupRunFixtures, RefreshDatabase;

    private const PASSWORD = 'ein-langes-backup-passwort';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBackupRuns();
    }

    /**
     * Ein Benutzer-Backup mit einer Rechnung, deren Belege $files sind (Eintrag => Inhalt).
     *
     * @param  array<string, string>  $files
     */
    private function archive(User $user, array $files = [], ?string $password = null): string
    {
        $path = $this->backupDirectory.DIRECTORY_SEPARATOR.'test-'.bin2hex(random_bytes(4)).'.zip';
        @mkdir($this->backupDirectory, 0700, true);
        $issuerRef = 1;
        $data = [
            'format' => BackupArchive::FORMAT, 'version' => BackupService::VERSION, 'type' => 'user', 'profile' => [],
            'exported_by' => $user->email,
            'groups' => [[
                'name' => 'Archivgruppe', 'owner_email' => $user->email, 'personal' => false, 'members' => [],
                'invoice_issuers' => [['ref' => $issuerRef, 'name' => 'Steller', 'street' => 'W', 'postal_code' => '1', 'city' => 'O']],
                'management_groups' => [[
                    'ref' => 1, 'description' => 'VG',
                    'invoices' => [[
                        'ref' => 1, 'issuer_ref' => $issuerRef, 'amount' => 5, 'invoice_date' => '2026-01-01', 'description' => 'R',
                        'files' => array_map(fn (string $entry) => ['path' => substr($entry, strlen('files/')), 'original_name' => basename($entry)], array_keys($files)),
                    ]],
                ]],
            ]],
        ];

        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString(BackupArchive::DATA_ENTRY, (string) json_encode($data));

        foreach ($files as $entry => $content) {
            $zip->addFromString($entry, $content);
        }

        if ($password !== null) {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $zip->setEncryptionIndex($index, ZipArchive::EM_AES_256, $password);
            }
        }

        $zip->close();

        return $path;
    }

    private function open(string $path, ?string $password = null): BackupArchive
    {
        return BackupArchive::open($path, $password, app(BackupEncryption::class), app(BackupStorage::class));
    }

    public function test_only_allowed_file_types_are_extracted(): void
    {
        $user = User::factory()->create();
        $path = $this->archive($user, ['files/invoices/a.pdf' => '%PDF-a', 'files/invoices/b.php' => '<?php echo 1;']);

        app(BackupService::class)->import($user, $path);

        $this->assertSame(['pdf'], InvoiceReceipt::pluck('file_path')->map(fn ($file) => pathinfo($file, PATHINFO_EXTENSION))->all());
        $this->assertCount(1, FileStorage::disk()->allFiles());
    }

    public function test_entries_leaving_their_folder_are_ignored(): void
    {
        $archive = $this->open($this->archive(User::factory()->create(), ['files/../evil.pdf' => 'x', 'files/ok.pdf' => 'y']));

        $this->assertSame(['files/ok.pdf' => 1], $archive->fileEntries());
        $archive->close();
    }

    public function test_a_too_large_data_entry_is_rejected_before_reading(): void
    {
        config(['backup.max_data_megabytes' => 0.0001]);

        try {
            $this->open($this->archive(User::factory()->create()));
            $this->fail('Ein zu großer Dateneintrag muss abgelehnt werden.');
        } catch (BackupRunException $exception) {
            $this->assertSame(BackupRunException::TOO_LARGE, $exception->status);
        }
    }

    public function test_files_larger_than_the_limit_are_rejected(): void
    {
        config(['backup.max_megabytes' => 0.001]);

        $this->expectException(BackupRunException::class);
        $this->expectExceptionMessage('Das Backup ist größer als');

        $this->open($this->archive(User::factory()->create(), ['files/big.pdf' => str_repeat('x', 2048)]));
    }

    public function test_an_extracted_file_must_have_the_size_from_the_archive(): void
    {
        $archive = $this->open($this->archive(User::factory()->create(), ['files/a.pdf' => 'zwölf Zeichen']));
        $target = $this->backupDirectory.DIRECTORY_SEPARATOR.'ausgepackt';

        try {
            $archive->extract('files/a.pdf', 3, $target);
            $this->fail('Eine abweichende Größe muss abbrechen.');
        } catch (BackupRunException $exception) {
            $this->assertStringContainsString('beschädigt', $exception->getMessage());
            $this->assertFileDoesNotExist($target);
        } finally {
            $archive->close();
        }
    }

    public function test_a_missing_entry_cannot_be_extracted(): void
    {
        $archive = $this->open($this->archive(User::factory()->create()));

        $this->expectExceptionMessage('ist nicht lesbar');

        try {
            $archive->extract('files/fehlt.pdf', 1, $this->backupDirectory.DIRECTORY_SEPARATOR.'x');
        } finally {
            $archive->close();
        }
    }

    public function test_an_encrypted_archive_needs_the_right_password(): void
    {
        $path = $this->archive(User::factory()->create(), ['files/a.pdf' => '%PDF'], self::PASSWORD);

        foreach ([null => 'Bitte gib das Passwort an', 'ein-ganz-falsches-passwort' => 'Passwort für das Backup ist falsch'] as $password => $message) {
            try {
                $this->open($path, $password === '' ? null : $password);
                $this->fail('Ohne richtiges Passwort darf das Archiv nicht aufgehen.');
            } catch (BackupRunException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
                $this->assertSame(BackupRunException::REASON_PASSWORD, $exception->reason);
            }
        }

        $archive = $this->open($path, self::PASSWORD);
        $this->assertTrue($archive->isEncrypted());
        $this->assertSame(4, $archive->fileBytes());
        $archive->close();
    }

    public function test_broken_archives_get_a_clear_message(): void
    {
        $notZip = $this->backupDirectory.DIRECTORY_SEPARATOR.'kein.zip';
        @mkdir($this->backupDirectory, 0700, true);
        file_put_contents($notZip, 'kein zip');

        $cases = [
            'Die Datei ist kein lesbares ZIP-Archiv.' => $notZip,
            'Im Archiv fehlt eine gültige backup.json.' => $this->zipWith(['andere.json' => '{}']),
            'Die Datei ist kein Backup dieser Anwendung.' => $this->zipWith([BackupArchive::DATA_ENTRY => '{"format":"fremd"}']),
        ];

        foreach ($cases as $message => $path) {
            try {
                $this->open($path);
                $this->fail($message);
            } catch (BackupRunException $exception) {
                $this->assertSame($message, $exception->getMessage());
            }
        }
    }

    public function test_a_management_group_entry_must_be_valid_json(): void
    {
        $path = $this->zipWith([
            BackupArchive::DATA_ENTRY => json_encode(['format' => BackupArchive::FORMAT, 'groups' => [[
                'management_group_entries' => [BackupArchive::MANAGEMENT_GROUPS_FOLDER.'1.json', BackupArchive::MANAGEMENT_GROUPS_FOLDER.'../x.json', 'anderswo.json'],
            ]]]),
            BackupArchive::MANAGEMENT_GROUPS_FOLDER.'1.json' => 'kein json',
        ]);
        $archive = $this->open($path);

        try {
            $this->expectExceptionMessage('ist kein gültiges JSON');
            iterator_to_array($archive->managementGroups($archive->data()['groups'][0]));
        } finally {
            $archive->close();
        }
    }

    public function test_a_missing_management_group_entry_is_reported(): void
    {
        $path = $this->zipWith([
            BackupArchive::DATA_ENTRY => json_encode(['format' => BackupArchive::FORMAT, 'groups' => [[
                'management_group_entries' => [BackupArchive::MANAGEMENT_GROUPS_FOLDER.'fehlt.json'],
            ]]]),
        ]);
        $archive = $this->open($path);

        try {
            $this->expectExceptionMessage('Im Archiv fehlt der Eintrag');
            iterator_to_array($archive->managementGroups($archive->data()['groups'][0]));
        } finally {
            $archive->close();
        }
    }

    public function test_group_identities_are_recognised(): void
    {
        $with = $this->open($this->zipWith([BackupArchive::DATA_ENTRY => json_encode(['format' => BackupArchive::FORMAT, 'groups' => [['uuid' => 'a']]])]));
        $without = $this->open($this->zipWith([BackupArchive::DATA_ENTRY => json_encode(['format' => BackupArchive::FORMAT, 'groups' => [['uuid' => ''], 'kaputt']])]));

        $this->assertTrue($with->hasGroupIdentities());
        $this->assertFalse($without->hasGroupIdentities());
        $this->assertFalse($without->isFull());
        $with->close();
        $without->close();
    }

    /**
     * @param  array<string, string>  $entries
     */
    private function zipWith(array $entries): string
    {
        @mkdir($this->backupDirectory, 0700, true);
        $path = $this->backupDirectory.DIRECTORY_SEPARATOR.'zip-'.bin2hex(random_bytes(4)).'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();

        return $path;
    }
}
