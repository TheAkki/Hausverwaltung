<?php

namespace App\Console\Commands;

use App\Services\OrphanedFiles;
use App\Support\FileStorage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Löscht hochgeladene Dateien, auf die kein Datensatz mehr verweist – z. B. alte Kopien
 * nach "php artisan migrate:fresh --seed" oder nach einem abgebrochenen Import. Welche
 * Spalten auf Dateien verweisen, steht an einer Stelle (OrphanedFiles). Dateien, die
 * jünger als --min-age Minuten sind, bleiben (ein Upload könnte gerade laufen).
 */
#[Signature('files:prune
    {--pretend : Nur anzeigen, welche Dateien gelöscht würden}
    {--force : Ohne Rückfrage löschen}
    {--min-age='.self::DEFAULT_MIN_AGE_MINUTES.' : Nur Dateien, die mindestens so viele Minuten alt sind}')]
#[Description('Löscht hochgeladene Dateien, auf die kein Datensatz mehr verweist')]
class PruneFiles extends Command
{
    /** Standard-Mindestalter in Minuten – schützt Uploads, deren Datensatz noch fehlt. */
    public const DEFAULT_MIN_AGE_MINUTES = 60;

    /** Höchstes erlaubtes Mindestalter (ein Jahr), damit der Wert plausibel bleibt. */
    public const MAX_MIN_AGE_MINUTES = 525600;

    public function handle(): int
    {
        $minAge = $this->minAge();

        if ($minAge === null) {
            $this->error('--min-age muss eine ganze Zahl zwischen 0 und '.self::MAX_MIN_AGE_MINUTES.' sein.');

            return self::FAILURE;
        }

        $files = OrphanedFiles::unreferencedFiles(now()->subMinutes($minAge));

        if ($files === []) {
            $this->info('Keine unbenutzten Dateien gefunden.');

            return self::SUCCESS;
        }

        $this->report($files);

        if ($this->option('pretend')) {
            $this->line('Nichts gelöscht (--pretend).');

            return self::SUCCESS;
        }

        if (! $this->option('force') && (! $this->input->isInteractive() || ! $this->confirm(count($files).' Dateien endgültig löschen?'))) {
            $this->warn('Abgebrochen, nichts gelöscht. Mit --force ohne Rückfrage löschen.');

            return self::SUCCESS;
        }

        foreach ($files as $path) {
            FileStorage::delete($path);
        }

        $this->info(count($files).' Dateien gelöscht.');

        return self::SUCCESS;
    }

    /**
     * Mindestalter aus --min-age; null bei einem ungültigen Wert.
     */
    private function minAge(): ?int
    {
        $value = filter_var($this->option('min-age'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0, 'max_range' => self::MAX_MIN_AGE_MINUTES],
        ]);

        return $value === false ? null : $value;
    }

    /**
     * Anzahl je Verzeichnis; mit -v zusätzlich jeder Pfad.
     *
     * @param  list<string>  $files
     */
    private function report(array $files): void
    {
        $byDirectory = collect($files)->countBy(fn (string $path) => dirname($path))->sortKeys();

        $this->line(count($files).' unbenutzte Dateien:');
        $this->table(['Verzeichnis', 'Dateien'], $byDirectory->map(fn (int $count, string $directory) => [$directory, $count])->values()->all());

        if ($this->output->isVerbose()) {
            foreach ($files as $path) {
                $this->line("  {$path}");
            }
        }
    }
}
