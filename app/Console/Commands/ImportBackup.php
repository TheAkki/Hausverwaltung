<?php

namespace App\Console\Commands;

use App\Models\BackupRun;
use App\Models\User;
use App\Services\Backup\BackupRunException;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\BackupRuns;
use App\Services\Backup\BackupStorage;
use App\Support\BackupPasswordFile;
use App\Support\ConsoleStreams;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Backup auf dem Server einspielen (Konzept.md "#### Backup auf dem Server"), ohne
 * Weboberfläche und ohne Grenzen des Webservers – auch auf einem frisch aufgesetzten
 * Server. Ein Benutzer-Backup braucht --user, ein Gesamt-Backup nicht.
 *
 *   docker compose exec -T app php artisan backup:import --replace --force - < backup.zip
 *
 * Mit "-" kommt das Archiv von der Standardeingabe; es wird dazu ins Arbeitsverzeichnis
 * geschrieben (nie in den Arbeitsspeicher) und danach gelöscht. Wartet, bis der Import
 * fertig ist, und meldet das Ergebnis über den Exit-Code.
 */
#[Signature('backup:import
    {file : Backup-ZIP; "-" liest es von der Standardeingabe}
    {--user= : E-Mail-Adresse des Kontos, in das ein Benutzer-Backup kommt}
    {--replace : Den vorhandenen Stand ersetzen statt hinzuzufügen}
    {--force : Beim Ersetzen nicht nachfragen}
    {--confirm-duplicate : Ein schon einmal hinzugefügtes Backup trotzdem noch einmal hinzufügen}
    {--password-file= : Datei mit dem Passwort eines verschlüsselten Backups}')]
#[Description('Spielt ein Backup ein (hinzufügen oder mit --replace ersetzen) und wartet, bis es fertig ist')]
class ImportBackup extends Command
{
    public const STDIN = '-';

    public function handle(BackupRuns $runs, BackupRunner $runner, BackupStorage $storage, BackupPasswordFile $passwordFile, ConsoleStreams $streams): int
    {
        $file = (string) $this->argument('file');
        $copy = null;

        try {
            $user = $this->user();
            $replace = (bool) $this->option('replace');

            if ($replace && ! $this->confirmed()) {
                $this->say($streams, __('Abgebrochen, nichts geändert. Mit --force ohne Rückfrage ersetzen.'));

                return self::FAILURE;
            }

            $password = $this->option('password-file') ? $passwordFile->read((string) $this->option('password-file')) : null;
            $path = $file === self::STDIN ? $copy = $this->copyInput($storage, $streams) : $this->existingFile($file);
            $mode = $replace ? BackupRun::MODE_REPLACE : BackupRun::MODE_MERGE;
            $run = $runs->startServerImport($user, $path, $mode, $password, (bool) $this->option('confirm-duplicate'));
            $run = $runner->run($run, $password);
        } catch (BackupRunException $exception) {
            $hint = $exception->reason === BackupRunException::REASON_DUPLICATE ? ' '.__('(--confirm-duplicate fügt es trotzdem hinzu)') : '';

            return $this->failWith($streams, $exception->getMessage().$hint);
        } catch (\RuntimeException $exception) {
            return $this->failWith($streams, $exception->getMessage());
        } finally {
            if ($copy !== null) {
                @unlink($copy);
            }
        }

        if ($run->status !== BackupRun::STATUS_DONE) {
            return $this->failWith($streams, (string) $run->message);
        }

        $this->say($streams, (string) $run->message);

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

    private function confirmed(): bool
    {
        if ($this->option('force')) {
            return true;
        }

        return $this->input->isInteractive()
            && $this->confirm(__('Den vorhandenen Stand durch das Backup ersetzen? Ersetzte Daten sind danach endgültig weg.'));
    }

    private function existingFile(string $file): string
    {
        $path = realpath($file);

        if ($path === false || ! is_file($path)) {
            throw new \RuntimeException(__('Datei nicht gefunden: :path', ['path' => $file]));
        }

        return $path;
    }

    /**
     * Schreibt die Standardeingabe ins Arbeitsverzeichnis – höchstens so viel wie das
     * größte erlaubte Backup.
     */
    private function copyInput(BackupStorage $storage, ConsoleStreams $streams): string
    {
        if ($streams->inputIsTerminal()) {
            throw new \RuntimeException(__('Auf der Standardeingabe kommt kein Backup. Leite die Datei um: … - < backup.zip'));
        }

        $path = $storage->prepare($storage->workPath('stdin-'.Str::uuid().'.zip'));
        $target = fopen($path, 'wb');
        $copied = stream_copy_to_stream($streams->input(), $target, $storage->maxBytes() + 1);
        fclose($target);

        if ($copied > $storage->maxBytes()) {
            @unlink($path);
            throw new \RuntimeException(__('Das Backup ist größer als :max MB.', ['max' => $storage->megabytes($storage->maxBytes())]));
        }

        return $path;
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
