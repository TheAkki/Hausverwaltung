<?php

namespace App\Console\Commands;

use App\Models\BackupRun;
use App\Models\User;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\BackupRuns;
use App\Services\Backup\BackupStorage;
use App\Support\BackupPasswordFile;
use App\Support\ConsoleStreams;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Backup auf dem Server erstellen (Konzept.md "#### Backup auf dem Server"), ohne
 * Weboberfläche und ohne Grenzen des Webservers. Ohne --user ein Gesamt-Backup.
 *
 *   docker compose exec -T app php artisan backup:export > backup.zip.part && mv backup.zip.part backup.zip
 *   php artisan backup:export --output=/backups/hausverwaltung.zip --password-file=/run/secrets/hv_backup_password
 *
 * Wartet, bis das Backup fertig ist, und meldet das Ergebnis über den Exit-Code. Mit
 * --output erscheint die Datei erst vollständig unter ihrem Namen. Meldungen gehen auf
 * die Fehlerausgabe, damit auf der Standardausgabe nur das ZIP steht.
 */
#[Signature('backup:export
    {--user= : E-Mail-Adresse: Benutzer-Backup dieses Kontos (ohne: Gesamt-Backup)}
    {--output='.self::STDOUT.' : Zieldatei; "-" schreibt das ZIP auf die Standardausgabe}
    {--password-file= : Datei mit dem Passwort; verschlüsselt das Backup mit AES-256}')]
#[Description('Erstellt ein Backup (ohne --user das Gesamt-Backup) und wartet, bis es fertig ist')]
class ExportBackup extends Command
{
    public const STDOUT = '-';

    private const PART_SUFFIX = '.part';

    /** Rechte der Zieldatei: nur ihr Besitzer (das Backup enthält alle Daten). */
    private const FILE_MODE = 0600;

    public function handle(BackupRuns $runs, BackupRunner $runner, BackupStorage $storage, BackupPasswordFile $passwordFile, ConsoleStreams $streams): int
    {
        $output = (string) $this->option('output');

        if ($output === self::STDOUT && $streams->outputIsTerminal()) {
            return $this->failWith($streams, __('Die Standardausgabe ist ein Terminal. Leite sie in eine Datei um oder nutze --output.'));
        }

        try {
            $user = $this->user();
            $password = $this->option('password-file') ? $passwordFile->read((string) $this->option('password-file')) : null;
            $run = $runner->run($runs->startExport($user, $user === null, $password, dispatch: false), $password);
        } catch (\RuntimeException $exception) {
            return $this->failWith($streams, $exception->getMessage());
        }

        if ($run->status !== BackupRun::STATUS_DONE) {
            return $this->failWith($streams, (string) $run->message);
        }

        try {
            $this->deliver($storage->path((string) $run->file_path), $output, $streams);
        } catch (\RuntimeException $exception) {
            return $this->failWith($streams, $exception->getMessage());
        } finally {
            $storage->delete($run->file_path);
            $run->update(['file_path' => null]);
        }

        $this->say($streams, (string) $run->message.($password === null ? ' '.__('(unverschlüsselt)') : ''));

        return self::SUCCESS;
    }

    private function user(): ?User
    {
        $email = $this->option('user');

        if ($email === null || $email === '') {
            return null;
        }

        return User::where('email', strtolower(trim((string) $email)))->first()
            ?? throw new \RuntimeException(__('Kein Konto mit der E-Mail-Adresse :email.', ['email' => $email]));
    }

    /**
     * Kopiert das fertige Archiv auf die Standardausgabe bzw. nach "<ziel>.part" und
     * benennt es erst dann um.
     */
    private function deliver(string $source, string $output, ConsoleStreams $streams): void
    {
        $input = fopen($source, 'rb');

        if ($output === self::STDOUT) {
            stream_copy_to_stream($input, $streams->output());
            fflush($streams->output());
            fclose($input);

            return;
        }

        $part = $output.self::PART_SUFFIX;
        $target = @fopen($part, 'wb');

        if ($target === false) {
            fclose($input);
            throw new \RuntimeException(__('Die Zieldatei :path ist nicht beschreibbar.', ['path' => $output]));
        }

        $copied = stream_copy_to_stream($input, $target);
        fclose($input);
        fclose($target);

        if ($copied !== filesize($source) || ! @rename($part, $output)) {
            @unlink($part);
            throw new \RuntimeException(__('Die Zieldatei :path ist nicht beschreibbar.', ['path' => $output]));
        }

        chmod($output, self::FILE_MODE);
    }

    private function say(ConsoleStreams $streams, string $message): void
    {
        fwrite($streams->errors(), $message.PHP_EOL);
    }

    private function failWith(ConsoleStreams $streams, string $message): int
    {
        $this->say($streams, __('Fehler: :message', ['message' => $message]));

        return self::FAILURE;
    }
}
