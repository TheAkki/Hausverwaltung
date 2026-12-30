<?php

namespace App\Support;

use RuntimeException;

/**
 * Liefert ein fertiges Archiv aus – auf die Standardausgabe ("-") oder in eine Datei, die
 * erst vollständig unter ihrem Namen erscheint ("<ziel>.part", dann umbenannt) und nur
 * für ihren Besitzer lesbar ist (php artisan backup:export, export:python).
 */
final class ArchiveDelivery
{
    public const STDOUT = '-';

    private const PART_SUFFIX = '.part';

    /** Rechte der Zieldatei: nur ihr Besitzer (das Archiv enthält persönliche Daten). */
    private const FILE_MODE = 0600;

    public function __construct(private readonly ConsoleStreams $streams) {}

    /**
     * Ob die Ausgabe an ein Terminal ginge, wo kein ZIP hingehört.
     */
    public function refusesTerminal(string $output): bool
    {
        return $output === self::STDOUT && $this->streams->outputIsTerminal();
    }

    /**
     * @throws RuntimeException wenn die Zieldatei nicht beschreibbar ist
     */
    public function deliver(string $source, string $output): void
    {
        $input = fopen($source, 'rb');

        if ($input === false) {
            throw new RuntimeException(__('Das Archiv :path ist nicht lesbar.', ['path' => $source]));
        }

        if ($output === self::STDOUT) {
            stream_copy_to_stream($input, $this->streams->output());
            fflush($this->streams->output());
            fclose($input);

            return;
        }

        $this->toFile($input, $source, $output);
    }

    /**
     * @param  resource  $input
     */
    private function toFile($input, string $source, string $output): void
    {
        $part = $output.self::PART_SUFFIX;
        $target = @fopen($part, 'wb');

        if ($target === false) {
            fclose($input);
            throw new RuntimeException(__('Die Zieldatei :path ist nicht beschreibbar.', ['path' => $output]));
        }

        chmod($part, self::FILE_MODE);
        $copied = stream_copy_to_stream($input, $target);
        fclose($input);
        fclose($target);

        if ($copied !== filesize($source) || ! @rename($part, $output)) {
            @unlink($part);
            throw new RuntimeException(__('Die Zieldatei :path ist nicht beschreibbar.', ['path' => $output]));
        }

        chmod($output, self::FILE_MODE);
    }
}
