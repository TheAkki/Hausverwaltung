<?php

// KI-generiert

namespace Tests\Unit;

use App\Services\BillingTemplateRenderer;
use App\Support\AppVersion;
use Tests\TestCase;

/**
 * Metadaten des PDF-Exports: Das Feld Creator nennt die Software samt Version des
 * Builds (Datei VERSION), damit sich eine Abrechnung ihrer Erzeugung zuordnen lässt.
 */
class BillingTemplateRendererCreatorTest extends TestCase
{
    /** mPDF schreibt Textfelder des Info-Verzeichnisses als UTF-16BE mit BOM. */
    private const UTF16_BOM = "\xFE\xFF";

    private function pdfString(string $text): string
    {
        return self::UTF16_BOM.mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
    }

    public function test_the_pdf_creator_names_product_and_version(): void
    {
        config(['about.product' => 'Beispielprodukt']);

        $pdf = (new BillingTemplateRenderer)->renderPdf('<html><body><p>Text</p></body></html>', null, null, []);

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertNotNull(AppVersion::current());
        $this->assertStringContainsString('/Creator ('.$this->pdfString('Beispielprodukt '.AppVersion::current()).')', $pdf);
    }
}
