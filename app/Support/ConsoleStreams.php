<?php

namespace App\Support;

/**
 * Standardeingabe, -ausgabe und -fehlerausgabe für Befehle, die Daten durchreichen
 * (php artisan backup:export --output=-, backup:import -). Eine Stelle, damit Tests
 * eigene Streams einsetzen können (app()->instance(ConsoleStreams::class, …)).
 */
class ConsoleStreams
{
    private const STDIN = 'php://stdin';

    private const STDOUT = 'php://stdout';

    private const STDERR = 'php://stderr';

    /** @var array<string, resource> */
    private array $opened = [];

    /** @return resource */
    public function input()
    {
        return $this->open(self::STDIN, 'rb');
    }

    /** @return resource */
    public function output()
    {
        return $this->open(self::STDOUT, 'wb');
    }

    /** @return resource */
    public function errors()
    {
        return $this->open(self::STDERR, 'wb');
    }

    /** Ob die Ausgabe ein Terminal ist (dorthin gehört kein ZIP). */
    public function outputIsTerminal(): bool
    {
        return stream_isatty($this->output());
    }

    /** Ob die Eingabe ein Terminal ist (dann kommt kein ZIP). */
    public function inputIsTerminal(): bool
    {
        return stream_isatty($this->input());
    }

    /** @return resource */
    private function open(string $name, string $mode)
    {
        return $this->opened[$name] ??= fopen($name, $mode);
    }
}
