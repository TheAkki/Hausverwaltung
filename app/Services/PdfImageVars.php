<?php

namespace App\Services;

/**
 * Eingebettete Bilder für mPDF (BillingTemplateRenderer::renderPdf()): ersetzt
 * "data:image/…;base64,…" im HTML durch Verweise "var:<Name>" auf Mpdf::$imageVars.
 *
 * mPDF durchsucht das HTML mehrfach mit regulären Ausdrücken; ein Kopfbild von einigen
 * hundert KB als Data-URI kostete so je PDF rund eine Viertelsekunde, über imageVars nur
 * wenige Millisekunden – das PDF ist dasselbe. Gleiche Bilder bekommen denselben Namen.
 */
final class PdfImageVars
{
    /**
     * Ein eingebettetes Bild (so liefert BillingTemplate::imageVariables() Kopf-, Fuß-
     * und weitere Bilder). Nur bis zu einem Anführungszeichen oder einer schließenden
     * Klammer – ein Data-URI mit Zeilenumbrüchen o. Ä. bleibt unverändert.
     */
    private const DATA_URI_IMAGE = '~data:image/[a-z0-9.+-]+;base64,([A-Za-z0-9+/=]+)(?=["\')])~i';

    /** Erkennungsmerkmal, ohne das kein regulärer Ausdruck laufen muss. */
    private const DATA_URI_MARKER = 'data:image/';

    /** Präfix, unter dem mPDF ein Bild in Mpdf::$imageVars sucht. */
    public const VAR_PREFIX = 'var:';

    private const NAME_PREFIX = 'image_';

    /**
     * @param  array<string, string>  $images  Name => Bilddaten, wird ergänzt
     */
    public static function extract(string $html, array &$images): string
    {
        if (! str_contains($html, self::DATA_URI_MARKER)) {
            return $html;
        }

        $replaced = preg_replace_callback(self::DATA_URI_IMAGE, function (array $match) use (&$images) {
            $bytes = base64_decode($match[1], true);

            if ($bytes === false) {
                return $match[0];
            }

            $name = self::NAME_PREFIX.md5($match[1]);
            $images[$name] = $bytes;

            return self::VAR_PREFIX.$name;
        }, $html);

        // Fehler der Regex-Engine (z. B. Grenzen bei sehr großen Bildern): unverändert
        // lassen – mPDF liest den Data-URI dann wie bisher selbst.
        return $replaced ?? $html;
    }
}
