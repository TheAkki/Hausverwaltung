<?php

namespace App\Support;

use App\Services\BackupEncryption;
use Illuminate\Support\Facades\Validator;

/**
 * Liest das Backup-Passwort für Artisan aus einer Datei (z. B. einem Docker-Secret unter
 * /run/secrets), nie aus der Befehlszeile: Die stünde in der Prozessliste und der
 * Shell-History. Ein Zeilenende am Schluss gehört nicht zum Passwort.
 */
class BackupPasswordFile
{
    private const FIELD = 'password_file';

    public function __construct(private readonly BackupEncryption $encryption) {}

    /**
     * @throws \RuntimeException wenn die Datei fehlt, leer ist oder das Passwort die Regeln verletzt
     */
    public function read(string $path): string
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new \RuntimeException(__('Die Passwortdatei :path ist nicht lesbar.', ['path' => $path]));
        }

        $password = rtrim((string) file_get_contents($path), "\r\n");

        if ($password === '') {
            throw new \RuntimeException(__('Die Passwortdatei :path ist leer.', ['path' => $path]));
        }

        $validator = Validator::make([self::FIELD => $password], [self::FIELD => $this->encryption->passwordRules()], [], [self::FIELD => __('Backup-Passwort')]);

        if ($validator->fails()) {
            throw new \RuntimeException(implode(' ', $validator->errors()->all()));
        }

        return $password;
    }
}
