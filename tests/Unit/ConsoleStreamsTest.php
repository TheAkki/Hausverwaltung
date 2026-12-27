<?php

// KI-generiert

namespace Tests\Unit;

use App\Support\ConsoleStreams;
use PHPUnit\Framework\TestCase;

class ConsoleStreamsTest extends TestCase
{
    public function test_the_standard_streams_are_opened_once_and_checked_for_a_terminal(): void
    {
        $streams = new ConsoleStreams;

        $this->assertIsResource($streams->input());
        $this->assertIsResource($streams->output());
        $this->assertIsResource($streams->errors());
        $this->assertSame($streams->output(), $streams->output());
        $this->assertSame(stream_isatty($streams->output()), $streams->outputIsTerminal());
        $this->assertSame(stream_isatty($streams->input()), $streams->inputIsTerminal());
    }
}
