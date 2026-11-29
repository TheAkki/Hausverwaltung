<?php

// KI-generiert

namespace Tests\Unit;

use App\Services\BillingTemplateRenderer;
use Tests\TestCase;

/**
 * Bilder im PDF (Kopf-, Fuß- und weitere Vorlagenbilder kommen als Data-URI): Der
 * Renderer reicht sie über Mpdf::$imageVars weiter (PdfImageVars). Das PDF enthält sie
 * weiterhin – in Kopfzeile, Inhalt, Fußzeile und auch mit "Inhaltsbeginn"
 * (ContentStart), für den eine Probeseite mit derselben Kopfzeile gerendert wird.
 */
class BillingTemplateRendererImagesTest extends TestCase
{
    /** Ein 2×1-PNG (schwarz, rot), mit GD erzeugt. */
    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAIAAAB7QOjdAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAD0lEQVQImWNgYGD4z8AAAAMEAQDuugDQAAAAAElFTkSuQmCC';

    private function img(): string
    {
        return '<img src="data:image/png;base64,'.self::PNG_BASE64.'" style="width: 20mm">';
    }

    private function imageCount(string $pdf): int
    {
        return preg_match_all('~/Subtype\s*/Image~', $pdf);
    }

    // KI-generiert
    public function test_an_image_in_the_header_appears_once_in_the_pdf(): void
    {
        $pdf = (new BillingTemplateRenderer)->renderPdf('<html><body><p>Text</p></body></html>', '<div>'.$this->img().'</div>', null, []);

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertSame(1, $this->imageCount($pdf));
        $this->assertStringNotContainsString('data:image/', $pdf);
    }

    // KI-generiert
    public function test_the_same_image_in_header_content_and_footer_is_embedded_once(): void
    {
        $pdf = (new BillingTemplateRenderer)->renderPdf(
            '<html><body><p>'.$this->img().'</p></body></html>',
            '<div>'.$this->img().'</div>',
            '<div>'.$this->img().'</div>',
            []
        );

        $this->assertSame(1, $this->imageCount($pdf));
    }

    // KI-generiert
    public function test_the_header_image_is_also_available_for_the_content_start_probe(): void
    {
        $pdf = (new BillingTemplateRenderer)->renderPdf(
            '<html><body><div data-content-start="80"></div><p>Text</p></body></html>',
            '<div>'.$this->img().'</div>',
            null,
            []
        );

        $this->assertSame(1, $this->imageCount($pdf));
    }

    // KI-generiert
    public function test_a_css_background_image_is_embedded(): void
    {
        $pdf = (new BillingTemplateRenderer)->renderPdf(
            '<html><body><div class="logo">Logo</div></body></html>',
            null,
            null,
            ['logo' => 'data:image/png;base64,'.self::PNG_BASE64],
            '.logo { background-image: url("{{ $logo }}"); width: 20mm; height: 10mm; }'
        );

        $this->assertSame(1, $this->imageCount($pdf));
    }
}
