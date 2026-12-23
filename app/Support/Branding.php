<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Logo-Dateien der Anwendung (config/branding.php): das quadratische App-Icon, das
 * auch als Favicon dient, und die Wortmarken für helle und dunkle Hintergründe.
 */
final class Branding
{
    /**
     * Favicon als Rastergrafik für Programme ohne SVG-Unterstützung, relativ zu public/.
     * Fest, weil Browser es ohne Verweis unter genau dieser Adresse abfragen.
     */
    public const FAVICON_ICO = 'favicon.ico';

    /**
     * Icon für "Zum Home-Bildschirm" auf iPhone und iPad, relativ zu public/. Fest, weil
     * Safari es ohne Verweis unter genau dieser Adresse abfragt.
     */
    public const TOUCH_ICON = 'apple-touch-icon.png';

    public const APP_ICON = 'app_icon';

    public const LOGO_LIGHT = 'logo_light';

    public const LOGO_DARK = 'logo_dark';

    private const VARIANTS = [self::APP_ICON, self::LOGO_LIGHT, self::LOGO_DARK];

    /** Verzeichnis der Logos, relativ zu public/. */
    public static function directory(): string
    {
        return trim((string) config('branding.directory'), '/');
    }

    /** Pfad einer Logo-Variante relativ zu public/. */
    public static function path(string $variant): string
    {
        if (! in_array($variant, self::VARIANTS, true)) {
            throw new InvalidArgumentException("Unbekannte Logo-Variante: {$variant}");
        }

        return self::directory().'/'.ltrim((string) config("branding.{$variant}"), '/');
    }

    /** Öffentliche Adresse einer Logo-Variante. */
    public static function url(string $variant): string
    {
        return asset(self::path($variant));
    }
}
