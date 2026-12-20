<?php

namespace App\Support;

/**
 * Macht aus einer Adresse einen Pfad ab der Wurzel ("/invoices?page=2"): Schema,
 * Benutzer, Host und Port fallen weg. Der Browser ergänzt sie selbst aus der Adresse,
 * mit der die Seite aufgerufen wurde – so funktionieren dieselben Links über
 * "hostname:9090", über die IP-Adresse und hinter einem HTTPS-Reverse-Proxy.
 *
 * Mehrere Schrägstriche oder Backslashes am Anfang werden zu einem: "//evil.example"
 * oder "/\evil.example" würde der Browser sonst als fremden Host lesen.
 */
final class RelativeUrl
{
    public const ROOT = '/';

    private const LEADING_SLASHES = '#^[/\\\\]+#';

    public static function of(string $url): string
    {
        $parts = parse_url(trim($url));

        if ($parts === false) {
            return self::ROOT;
        }

        $path = preg_replace(self::LEADING_SLASHES, self::ROOT, $parts['path'] ?? '');
        $path = str_starts_with((string) $path, self::ROOT) ? $path : self::ROOT.$path;
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';
        $fragment = isset($parts['fragment']) ? '#'.$parts['fragment'] : '';

        return $path.$query.$fragment;
    }
}
