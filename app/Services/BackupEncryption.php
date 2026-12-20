<?php

namespace App\Services;

use ZipArchive;

/**
 * Verschlüsselung der Backup-ZIPs mit einem Passwort (Konzept.md "### Verschlüsseltes
 * Backup"): AES-256 nach WinZip-Standard, also auch mit 7-Zip lesbar. Das unsichere
 * ZipCrypto wird nie geschrieben. Eine Logik für Web, API und den Import.
 */
class BackupEncryption
{
    /** Wert des Parameters "encryption" für AES-256. */
    public const METHOD_AES_256 = 'aes-256';

    /** Unterstützte Verfahren: Parameterwert => libzip-Konstante. */
    private const METHODS = [self::METHOD_AES_256 => ZipArchive::EM_AES_256];

    /**
     * @return list<string>
     */
    public function methods(): array
    {
        return array_keys(self::METHODS);
    }

    public function minimumPasswordLength(): int
    {
        return max((int) config('backup.password_min_length_floor'), (int) config('backup.password_min_length'));
    }

    public function maximumPasswordLength(): int
    {
        return (int) config('backup.password_max_length');
    }

    /**
     * Validierungsregeln für ein Backup-Passwort.
     *
     * @return list<string>
     */
    public function passwordRules(): array
    {
        return ['string', 'min:'.$this->minimumPasswordLength(), 'max:'.$this->maximumPasswordLength()];
    }

    /**
     * Verschlüsselt einen Eintrag des Archivs beim Schließen mit dem Passwort.
     */
    public function protect(ZipArchive $zip, string $entry, string $password, string $method = self::METHOD_AES_256): void
    {
        $code = $this->supportedMethod($method);

        if (! $zip->setEncryptionName($entry, $code, $password)) {
            throw new \RuntimeException(__('Das Backup konnte nicht verschlüsselt werden.'));
        }
    }

    /**
     * Ob irgendein Eintrag des Archivs verschlüsselt ist.
     */
    public function isEncrypted(ZipArchive $zip): bool
    {
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);

            if ($stat !== false && ($stat['encryption_method'] ?? ZipArchive::EM_NONE) !== ZipArchive::EM_NONE) {
                return true;
            }
        }

        return false;
    }

    /**
     * Bereitet das Lesen eines Archivs vor: Ist es verschlüsselt, braucht es das
     * Passwort. Ob es stimmt, zeigt erst das Lesen eines Eintrags. Liefert, ob das
     * Archiv verschlüsselt ist; ein Passwort zu einem unverschlüsselten stört nicht.
     */
    public function unlock(ZipArchive $zip, ?string $password): bool
    {
        if (! $this->isEncrypted($zip)) {
            return false;
        }

        if ($password === null || $password === '') {
            throw new \RuntimeException(__('Das Backup ist verschlüsselt. Bitte gib das Passwort an.'));
        }

        $zip->setPassword($password);

        return true;
    }

    private function supportedMethod(string $method): int
    {
        $code = self::METHODS[$method] ?? null;

        if ($code === null) {
            throw new \InvalidArgumentException("Unbekanntes Verschlüsselungsverfahren: {$method}");
        }

        if (! $this->librarySupports($code)) {
            throw new \RuntimeException(__('Diese Installation kann keine verschlüsselten Backups schreiben (libzip ohne AES).'));
        }

        return $code;
    }

    /**
     * Ob das installierte libzip das Verfahren schreiben kann (ohne OpenSSL/GnuTLS nicht).
     */
    protected function librarySupports(int $code): bool
    {
        return ZipArchive::isEncryptionMethodSupported($code);
    }
}
