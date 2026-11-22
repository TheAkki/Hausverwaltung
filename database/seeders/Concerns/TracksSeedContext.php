<?php

namespace Database\Seeders\Concerns;

/**
 * Merkt sich, wo der Seeder gerade ist (Datei, Verwaltungsgruppe), damit eine
 * Fehlermeldung sagt, in welcher Datei und Verwaltungsgruppe der Fehler steckt –
 * etwa bei gleichnamigen "Konto-1" in verschiedenen Dateien.
 *
 * Bricht der Seed mit einer Ausnahme ab, bleiben die Einträge bis zur Fehlerstelle
 * stehen (kein finally), und withSeedContext() hängt sie oben in run() an die Meldung.
 */
trait TracksSeedContext
{
    /** Trenner zwischen den Ebenen in der Meldung. */
    private const SEED_CONTEXT_SEPARATOR = ' › ';

    /** @var list<string> */
    private array $seedContext = [];

    private function enterSeedContext(string $label = ''): void
    {
        $this->seedContext[] = $label;
    }

    /**
     * Ersetzt den innersten Eintrag, z. B. je Durchlauf einer Schleife über Verwaltungsgruppen.
     */
    private function replaceSeedContext(string $label): void
    {
        $this->seedContext[array_key_last($this->seedContext) ?? 0] = $label;
    }

    private function leaveSeedContext(): void
    {
        array_pop($this->seedContext);
    }

    /**
     * Die Ausnahme mit angehängtem Ort ("[Account-1 (Datei „…“) › Verwaltungsgruppe-1 („…“)]").
     */
    private function withSeedContext(\RuntimeException $exception): \RuntimeException
    {
        $context = array_values(array_filter($this->seedContext, fn (string $label) => $label !== ''));
        $this->seedContext = [];

        if ($context === []) {
            return $exception;
        }

        return new \RuntimeException(
            $exception->getMessage().' ['.implode(self::SEED_CONTEXT_SEPARATOR, $context).']',
            previous: $exception,
        );
    }

    /**
     * Pfad relativ zum Projekt, sonst wie angegeben.
     */
    private static function seedFileLabel(string $path): string
    {
        $base = base_path().DIRECTORY_SEPARATOR;

        return '„'.(str_starts_with($path, $base) ? substr($path, strlen($base)) : $path).'“';
    }

    private static function managementGroupLabel(string $vgKey, mixed $description): string
    {
        $description = is_string($description) ? trim($description) : '';

        return "Verwaltungsgruppe-{$vgKey}".($description === '' ? '' : " („{$description}“)");
    }
}
