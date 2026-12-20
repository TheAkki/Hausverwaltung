<?php

// KI-generiert

namespace Tests\Unit;

use App\Services\BackupEncryption;
use Tests\TestCase;
use ZipArchive;

/**
 * BackupEncryption: AES-256-Einträge schreiben, verschlüsselte Archive erkennen und
 * mit dem Passwort öffnen, Passwortregeln aus config/backup.php.
 */
class BackupEncryptionTest extends TestCase
{
    private const PASSWORD = 'ein-langes-test-passwort-123';

    private const ENTRY = 'daten.txt';

    private const CONTENT = 'Inhalt';

    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    private function archive(?string $password): string
    {
        $path = tempnam(sys_get_temp_dir(), 'hv-enc-test-');
        $this->paths[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString(self::ENTRY, self::CONTENT);

        if ($password !== null) {
            (new BackupEncryption)->protect($zip, self::ENTRY, $password);
        }

        $zip->close();

        return $path;
    }

    private function open(string $path): ZipArchive
    {
        $zip = new ZipArchive;
        $zip->open($path);

        return $zip;
    }

    public function test_a_protected_entry_is_aes_256_encrypted_and_readable_only_with_the_password(): void
    {
        $zip = $this->open($this->archive(self::PASSWORD));
        $encryption = new BackupEncryption;

        $this->assertSame(ZipArchive::EM_AES_256, $zip->statName(self::ENTRY)['encryption_method']);
        $this->assertTrue($encryption->isEncrypted($zip));
        $this->assertFalse($zip->getFromName(self::ENTRY));

        $this->assertTrue($encryption->unlock($zip, self::PASSWORD));
        $this->assertSame(self::CONTENT, $zip->getFromName(self::ENTRY));
        $zip->close();
    }

    public function test_a_wrong_password_does_not_open_the_entry(): void
    {
        $zip = $this->open($this->archive(self::PASSWORD));

        (new BackupEncryption)->unlock($zip, 'falsches-passwort-fuer-den-test');

        $this->assertFalse($zip->getFromName(self::ENTRY));
        $zip->close();
    }

    public function test_an_encrypted_archive_without_password_is_rejected(): void
    {
        $zip = $this->open($this->archive(self::PASSWORD));

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage(__('Das Backup ist verschlüsselt. Bitte gib das Passwort an.'));
            (new BackupEncryption)->unlock($zip, '');
        } finally {
            $zip->close();
        }
    }

    public function test_an_unencrypted_archive_needs_no_password_and_ignores_one(): void
    {
        $zip = $this->open($this->archive(null));
        $encryption = new BackupEncryption;

        $this->assertFalse($encryption->isEncrypted($zip));
        $this->assertFalse($encryption->unlock($zip, null));
        $this->assertFalse($encryption->unlock($zip, self::PASSWORD));
        $this->assertSame(self::CONTENT, $zip->getFromName(self::ENTRY));
        $zip->close();
    }

    public function test_an_unknown_method_is_refused(): void
    {
        $zip = new ZipArchive;
        $path = tempnam(sys_get_temp_dir(), 'hv-enc-test-');
        $this->paths[] = $path;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString(self::ENTRY, self::CONTENT);

        $this->expectException(\InvalidArgumentException::class);
        (new BackupEncryption)->protect($zip, self::ENTRY, self::PASSWORD, 'zipcrypto');
    }

    public function test_a_library_without_aes_is_reported(): void
    {
        $zip = new ZipArchive;
        $path = tempnam(sys_get_temp_dir(), 'hv-enc-test-');
        $this->paths[] = $path;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString(self::ENTRY, self::CONTENT);
        $withoutAes = new class extends BackupEncryption
        {
            protected function librarySupports(int $code): bool
            {
                return false;
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(__('Diese Installation kann keine verschlüsselten Backups schreiben (libzip ohne AES).'));
        $withoutAes->protect($zip, self::ENTRY, self::PASSWORD);
    }

    public function test_protecting_a_missing_entry_fails_loudly(): void
    {
        $zip = new ZipArchive;
        $path = tempnam(sys_get_temp_dir(), 'hv-enc-test-');
        $this->paths[] = $path;
        $zip->open($path, ZipArchive::OVERWRITE);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(__('Das Backup konnte nicht verschlüsselt werden.'));
        (new BackupEncryption)->protect($zip, 'gibt-es-nicht.txt', self::PASSWORD);
    }

    public function test_the_methods_list_names_aes_256(): void
    {
        $this->assertSame([BackupEncryption::METHOD_AES_256], (new BackupEncryption)->methods());
    }

    public function test_the_minimum_length_comes_from_the_config_but_never_falls_below_the_floor(): void
    {
        $encryption = new BackupEncryption;

        config(['backup.password_min_length' => 30, 'backup.password_min_length_floor' => 12, 'backup.password_max_length' => 99]);
        $this->assertSame(30, $encryption->minimumPasswordLength());
        $this->assertSame(['string', 'min:30', 'max:99'], $encryption->passwordRules());

        config(['backup.password_min_length' => 3]);
        $this->assertSame(12, $encryption->minimumPasswordLength());
    }
}
