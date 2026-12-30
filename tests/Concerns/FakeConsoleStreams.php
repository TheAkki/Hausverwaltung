<?php

// KI-generiert

namespace Tests\Concerns;

use App\Support\ConsoleStreams;

/**
 * Ersatz für die Streams der Konsole: Ein- und Ausgabe im Speicher
 * (backup:export, backup:import, export:python).
 */
final class FakeConsoleStreams extends ConsoleStreams
{
    public bool $outputIsTerminal = false;

    public bool $inputIsTerminal = false;

    /** @var resource */
    private $in;

    /** @var resource */
    private $out;

    /** @var resource */
    private $err;

    public function __construct()
    {
        $this->in = fopen('php://memory', 'w+b');
        $this->out = fopen('php://memory', 'w+b');
        $this->err = fopen('php://memory', 'w+b');
    }

    public function setInput(string $content): void
    {
        $this->in = fopen('php://memory', 'w+b');
        fwrite($this->in, $content);
        rewind($this->in);
    }

    public function input()
    {
        return $this->in;
    }

    public function output()
    {
        return $this->out;
    }

    public function errors()
    {
        return $this->err;
    }

    public function outputIsTerminal(): bool
    {
        return $this->outputIsTerminal;
    }

    public function inputIsTerminal(): bool
    {
        return $this->inputIsTerminal;
    }

    public function outputText(): string
    {
        return (string) stream_get_contents($this->out, -1, 0);
    }

    public function errorText(): string
    {
        return (string) stream_get_contents($this->err, -1, 0);
    }
}
