<?php

// KI-generiert

namespace Tests\Unit\PythonExport;

use App\Services\PythonExport\PythonCode;
use App\Services\PythonExport\PythonScript;
use PHPUnit\Framework\TestCase;

class PythonScriptTest extends TestCase
{
    public function test_a_short_call_stays_on_one_line_without_empty_arguments(): void
    {
        $script = new PythonScript;

        $script->call('rs1', 'invoice_issuer', [new PythonCode('gp1')], ['name' => 'Stadtwerke', 'iban' => null]);

        $this->assertSame("    rs1 = hv.invoice_issuer(gp1, name='Stadtwerke')", $script->body());
    }

    public function test_kept_null_arguments_are_sent_as_none(): void
    {
        $script = new PythonScript;

        $script->call(null, 'lease_document', [], ['description' => null], keepNull: ['description']);

        $this->assertSame('    hv.lease_document(description=None)', $script->body());
    }

    public function test_a_long_call_has_one_named_argument_per_line(): void
    {
        $script = new PythonScript;

        $script->call('r1', 'invoice', [new PythonCode('rs1'), new PythonCode('vg1')], [
            'description' => str_repeat('Beschreibung ', 8), 'amount' => 45.0,
        ]);

        $this->assertSame(implode("\n", [
            '    r1 = hv.invoice(',
            '        rs1, vg1,',
            "        description='".str_repeat('Beschreibung ', 8)."',",
            '        amount=45.0,',
            '    )',
        ]), $script->body());
    }

    public function test_a_call_without_positional_arguments_breaks_only_named_ones(): void
    {
        $script = new PythonScript;

        $script->call(null, 'tenant', [], ['notes' => str_repeat('n', PythonScript::CALL_LINE_LIMIT)]);

        $this->assertStringStartsWith("    hv.tenant(\n        notes='", $script->body());
    }

    public function test_sections_and_comments_cannot_break_out_of_the_comment(): void
    {
        $script = new PythonScript;
        $this->assertTrue($script->isEmpty());

        $script->section('Stammdaten');
        $script->comment("Notiz\nimport os");
        $script->section('Gruppen');

        $this->assertFalse($script->isEmpty());
        $this->assertSame("    # Stammdaten\n    # Notiz import os\n\n    # Gruppen", $script->body());
    }
}
