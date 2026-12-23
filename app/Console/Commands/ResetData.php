<?php

namespace App\Console\Commands;

use App\Services\DataReset\DataReset;
use App\Services\DataReset\DataResetSummary;
use Database\Seeders\BillingTemplateSeeder;
use Database\Seeders\CostCategorySeeder;
use Database\Seeders\TestDataSeeder;
use Database\Seeders\ThemeSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Setzt die Daten zurück, ohne die Benutzer anzufassen: Konten, Passwörter, Anmeldungen
 * und API-Tokens bleiben, alle Fachdaten und gemeinsamen Gruppen werden gelöscht (siehe
 * DataReset). Danach ist die Datenbank leer wie nach "migrate:fresh" – geseedet wird
 * nur mit --seed: dann wie "migrate:fresh --seed" die Referenzdaten und die Seed-Datei,
 * aber ohne AdminUserSeeder; vorhandene Benutzer übernimmt der TestDataSeeder samt
 * Passwort. Zum Schluss entfernt "files:prune" die nun unbenutzten Dateien.
 */
#[Signature('hv:reset-data
    {--seed : Danach Referenzdaten und Seed-Datei einspielen (wie db:seed, ohne Administrator)}
    {--pretend : Nur anzeigen, was gelöscht würde}
    {--force : Ohne Rückfrage löschen}')]
#[Description('Löscht alle Fachdaten und gemeinsamen Gruppen, behält Benutzer, Passwörter und API-Tokens')]
class ResetData extends Command
{
    /**
     * Mindestalter für "files:prune" nach dem Reset: Die Dateien der eben gelöschten
     * Datensätze sind unbenutzt, egal wie alt sie sind.
     */
    public const PRUNE_MIN_AGE_MINUTES = 0;

    /**
     * Seeder für --seed: die von DatabaseSeeder ohne AdminUserSeeder (der bräche ab,
     * weil das Administrator-Konto erhalten bleibt).
     *
     * @var list<class-string>
     */
    public const SEEDERS = [
        CostCategorySeeder::class,
        BillingTemplateSeeder::class,
        ThemeSeeder::class,
        TestDataSeeder::class,
    ];

    public function handle(DataReset $dataReset): int
    {
        if ($this->option('seed') && ! is_file($this->seedFile())) {
            $this->error("Seed-Datei nicht gefunden: {$this->seedFile()} – nichts gelöscht.");

            return self::FAILURE;
        }

        $this->report($dataReset->plan());

        if ($this->option('pretend')) {
            $this->line('Nichts gelöscht (--pretend).');

            return self::SUCCESS;
        }

        if (! $this->option('force')) {
            return $this->askAndReset($dataReset);
        }

        return $this->resetAndSeed($dataReset);
    }

    /**
     * Rückfrage (nur interaktiv), dann zurücksetzen.
     */
    private function askAndReset(DataReset $dataReset): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Ohne Rückfrage nur mit --force – nichts gelöscht.');

            return self::FAILURE;
        }

        if (! $this->confirm("Alle Fachdaten in „{$this->databaseName()}“ ({$this->laravel->environment()}) endgültig löschen? Benutzer bleiben.")) {
            $this->warn('Abgebrochen, nichts gelöscht.');

            return self::SUCCESS;
        }

        return $this->resetAndSeed($dataReset);
    }

    private function resetAndSeed(DataReset $dataReset): int
    {
        try {
            $summary = $dataReset->reset();
        } catch (\Throwable $exception) {
            $this->error('Zurücksetzen fehlgeschlagen, nichts gelöscht: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Gelöscht: {$summary->totalRows()} Datensätze, {$summary->groups} gemeinsame Gruppen, "
            ."{$summary->memberships} Mitgliedschaften. Benutzer, Passwörter und API-Tokens sind erhalten.");

        $seeded = $this->option('seed') ? $this->seed() : $this->hintSeeding();
        $pruned = $this->pruneFiles();

        return $seeded === self::SUCCESS && $pruned === self::SUCCESS ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Die Seeder nacheinander; beim ersten Fehler ist Schluss.
     */
    private function seed(): int
    {
        foreach (self::SEEDERS as $seeder) {
            $failure = $this->runSeeder($seeder);

            if ($failure !== null) {
                $this->error("{$seeder} ist fehlgeschlagen; die Fachdaten sind trotzdem gelöscht. {$failure}");

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    /**
     * Einen Seeder wie "db:seed --class=…" ausführen.
     *
     * @return string|null Fehlermeldung, null bei Erfolg
     */
    private function runSeeder(string $seeder): ?string
    {
        try {
            return $this->call('db:seed', ['--class' => $seeder, '--force' => true]) === self::SUCCESS
                ? null
                : 'db:seed meldet einen Fehler.';
        } catch (\Throwable $exception) {
            return $exception->getMessage();
        }
    }

    private function hintSeeding(): int
    {
        $this->line('Nichts geseedet. Referenzdaten (Standardkategorien, Standardvorlage): '
            .'php artisan db:seed --class=CostCategorySeeder und --class=BillingTemplateSeeder.');

        return self::SUCCESS;
    }

    private function pruneFiles(): int
    {
        return $this->call('files:prune', ['--force' => true, '--min-age' => self::PRUNE_MIN_AGE_MINUTES]);
    }

    private function report(DataResetSummary $summary): void
    {
        if ($summary->isEmpty()) {
            $this->info('Keine Fachdaten vorhanden.');

            return;
        }

        $rows = collect($summary->nonEmptyRows())
            ->map(fn (int $count, string $table) => [$table, $count])
            ->values()
            ->all();

        $this->table(['Tabelle', 'Datensätze'], $rows);
        $this->line("Zu löschen: {$summary->totalRows()} Datensätze, {$summary->groups} gemeinsame Gruppen, "
            ."{$summary->memberships} Mitgliedschaften in persönlichen Gruppen.");
    }

    private function seedFile(): string
    {
        return (string) config('seeding.data_file');
    }

    /** Name bzw. Pfad der Datenbank, damit die Rückfrage zeigt, welche gemeint ist. */
    private function databaseName(): string
    {
        $connection = (string) config('database.default');

        return (string) config("database.connections.{$connection}.database");
    }
}
