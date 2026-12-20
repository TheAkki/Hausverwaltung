<?php

namespace App\Support;

use InvalidArgumentException;
use LogicException;

/**
 * Absolute Links für E-Mails ("Passwort zurücksetzen"). Die Weboberfläche nutzt nur
 * relative Links (siehe RelativeUrlGenerator); ein Mailprogramm kennt aber keine
 * Adresse, an die es "/reset-password/…" anhängen könnte.
 *
 * Die Adresse kommt aus APP_URL und nie aus der Anfrage: Sonst könnte ein Angreifer
 * mit einem gefälschten Host-Header einen Reset für ein fremdes Konto auslösen und
 * den Link samt Token auf seinen eigenen Server lenken.
 *
 * APP_URL ist optional. Ohne sie gibt es kein "Passwort vergessen"
 * (siehe EnsurePasswordResetAvailable); Passwörter setzt dann der Administrator zurück.
 */
final class MailUrl
{
    public const ENVIRONMENT_VARIABLE = 'APP_URL';

    public const CONFIG_KEY = 'app.mail_url';

    private const SCHEMES = ['http', 'https'];

    private const FORBIDDEN_PARTS = [
        'user' => 'darf keinen Benutzer enthalten',
        'pass' => 'darf kein Passwort enthalten',
        'query' => 'darf keine Query (?…) enthalten',
        'fragment' => 'darf kein Fragment (#…) enthalten',
    ];

    /**
     * Prüft den Wert aus der Umgebung und liefert "schema://host[:port]" in Kleinschrift
     * des Schemas, ohne abschließenden Schrägstrich – oder null, wenn er nicht gesetzt ist.
     *
     * @throws InvalidArgumentException bei einer unbrauchbaren Adresse
     */
    public static function fromEnvironment(bool|string|null $value): ?string
    {
        if (is_bool($value)) {
            self::fail((string) $value, 'ist keine Adresse');
        }

        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        $parts = parse_url($value);

        if ($parts === false || ! isset($parts['host']) || $parts['host'] === '') {
            self::fail($value, 'ist keine Adresse wie https://hausverwaltung.example.org');
        }

        $scheme = strtolower($parts['scheme'] ?? '');

        if (! in_array($scheme, self::SCHEMES, true)) {
            self::fail($value, 'muss mit http:// oder https:// beginnen');
        }

        foreach (self::FORBIDDEN_PARTS as $part => $reason) {
            if (isset($parts[$part])) {
                self::fail($value, $reason);
            }
        }

        if (trim($parts['path'] ?? '', '/') !== '') {
            self::fail($value, 'darf keinen Pfad enthalten');
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return $scheme.'://'.$parts['host'].$port;
    }

    /**
     * Ob Links in E-Mails gebildet werden können (APP_URL gesetzt).
     */
    public static function available(): bool
    {
        return is_string(config(self::CONFIG_KEY)) && config(self::CONFIG_KEY) !== '';
    }

    /**
     * Macht aus einem Link der App ("/reset-password/…") eine absolute Adresse für E-Mails.
     *
     * @throws LogicException wenn APP_URL nicht gesetzt ist
     */
    public static function to(string $url): string
    {
        if (! self::available()) {
            throw new LogicException(
                self::ENVIRONMENT_VARIABLE.' fehlt: Links in E-Mails brauchen die Adresse der App.'
            );
        }

        return config(self::CONFIG_KEY).RelativeUrl::of($url);
    }

    private static function fail(string $value, string $reason): never
    {
        throw new InvalidArgumentException(self::ENVIRONMENT_VARIABLE.': "'.$value.'" '.$reason.'.');
    }
}
