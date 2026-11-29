<?php

// KI-generiert

namespace Tests\Unit;

use App\Services\PdfImageVars;
use PHPUnit\Framework\TestCase;

/**
 * PdfImageVars: eingebettete Bilder (Data-URIs) werden für mPDF zu Verweisen auf
 * Mpdf::$imageVars – nur dort, wo das sicher geht; alles andere bleibt unverändert.
 */
class PdfImageVarsTest extends TestCase
{
    /** Ein 1×1-PNG. */
    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    // KI-generiert
    public function test_data_uris_in_attributes_and_css_become_image_vars(): void
    {
        $images = [];
        $html = '<img src="data:image/png;base64,'.self::PNG_BASE64.'"><div style="background: url(data:image/png;base64,'.self::PNG_BASE64.')"></div>'
            ."<img src='data:image/jpeg;base64,".base64_encode('jpg')."'>";

        $result = PdfImageVars::extract($html, $images);

        $this->assertStringNotContainsString('data:image/', $result);
        $this->assertSame(3, substr_count($result, PdfImageVars::VAR_PREFIX));
        // Dasselbe Bild zweimal: ein Eintrag.
        $this->assertCount(2, $images);
        $this->assertContains(base64_decode(self::PNG_BASE64), $images);
        $this->assertContains('jpg', $images);
        foreach (array_keys($images) as $name) {
            $this->assertStringContainsString(PdfImageVars::VAR_PREFIX.$name, $result);
        }
    }

    // KI-generiert
    public function test_names_are_shared_across_calls_for_the_same_image(): void
    {
        $images = [];
        $header = PdfImageVars::extract('<img src="data:image/png;base64,'.self::PNG_BASE64.'">', $images);
        $body = PdfImageVars::extract('<p><img src="data:image/png;base64,'.self::PNG_BASE64.'"></p>', $images);

        $this->assertCount(1, $images);
        $this->assertSame($header, substr($body, 3, -4));
    }

    // KI-generiert
    public function test_html_without_data_uris_is_returned_unchanged(): void
    {
        $images = ['vorher' => 'x'];
        $html = '<p>Abrechnung</p><img src="https://example.org/a.png"><a href="data:text/plain;base64,QUJD">x</a>';

        $this->assertSame($html, PdfImageVars::extract($html, $images));
        $this->assertSame(['vorher' => 'x'], $images);
    }

    // KI-generiert
    public function test_uris_that_cannot_be_moved_safely_are_left_alone(): void
    {
        $images = [];
        $cases = [
            // Zeilenumbruch im Base64: würde sonst abgeschnitten.
            '<img src="data:image/png;base64,'.substr(self::PNG_BASE64, 0, 20)."\n".substr(self::PNG_BASE64, 20).'">',
            // Ohne Anführungszeichen oder Klammer danach.
            '<img src=data:image/png;base64,'.self::PNG_BASE64.'>',
            // Kein gültiges Base64.
            '<img src="data:image/png;base64,a">',
        ];

        foreach ($cases as $html) {
            $this->assertSame($html, PdfImageVars::extract($html, $images));
        }
        $this->assertSame([], $images);
    }

    // KI-generiert
    public function test_a_failing_regex_engine_leaves_the_html_unchanged(): void
    {
        $jit = ini_get('pcre.jit');
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $images = [];
            $html = '<img src="data:image/png;base64,'.self::PNG_BASE64.'">';

            $this->assertSame($html, PdfImageVars::extract($html, $images));
            $this->assertSame([], $images);
        } finally {
            ini_set('pcre.jit', (string) $jit);
            ini_set('pcre.backtrack_limit', (string) $limit);
        }
    }
}
