<?php

namespace App\Support;

use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Prüft die Einstellung TRUSTED_PROXIES: die Reverse Proxys (IP-Adressen oder Netze in
 * CIDR-Schreibweise, durch Kommas getrennt), deren Angaben X-Forwarded-For und
 * X-Forwarded-Proto die Anwendung glaubt. Nur dann sieht sie hinter einem Proxy die
 * echte IP des Browsers (Login-Sperre, Logs) und erkennt HTTPS.
 *
 * Nicht gesetzt oder leer bedeutet: keinem Proxy vertrauen (bisheriges Verhalten).
 * Bewusst abgelehnt werden "*", "**" und Netze mit Präfix /0: Sie vertrauen jedem
 * Absender, sodass jeder seine IP fälschen und die Login-Sperre umgehen könnte.
 * X-Forwarded-Host und -Port werden nie ausgewertet; die App bildet nur relative Links.
 */
final class TrustedProxySetting
{
    public const ENVIRONMENT_VARIABLE = 'TRUSTED_PROXIES';

    /** Platzhalter, den nur das Docker-Entrypoint durch die Gateway-Adresse ersetzt. */
    public const DOCKER_GATEWAY_PLACEHOLDER = 'docker-gateway';

    /** Die einzigen Proxy-Angaben, die ausgewertet werden. */
    public const TRUSTED_HEADERS = Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO;

    private const SEPARATOR = ',';

    private const PREFIX_SEPARATOR = '/';

    private const WILDCARDS = ['*', '**'];

    private const IPV4_MAX_PREFIX = 32;

    private const IPV6_MAX_PREFIX = 128;

    /**
     * Wandelt den Wert aus der Umgebung in eine Liste geprüfter Adressen bzw. Netze.
     * env() liefert "true"/"false" schon als bool – das ist nie eine Adresse.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException bei einem ungültigen oder unsicheren Eintrag
     */
    public static function proxies(bool|string|null $value): array
    {
        if (is_bool($value)) {
            self::fail(var_export($value, true), 'ist keine IP-Adresse');
        }

        $entries = array_filter(
            array_map(trim(...), explode(self::SEPARATOR, (string) $value)),
            fn (string $entry) => $entry !== '',
        );

        foreach ($entries as $entry) {
            self::validate($entry);
        }

        return array_values($entries);
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function validate(string $entry): void
    {
        if (in_array($entry, self::WILDCARDS, true)) {
            self::fail($entry, 'vertraut jedem Absender – trage die Adresse des Proxys ein');
        }

        if (strtolower($entry) === self::DOCKER_GATEWAY_PLACEHOLDER) {
            self::fail($entry, 'wird nur im Docker-Container durch die Gateway-Adresse ersetzt');
        }

        [$address, $prefix] = array_pad(explode(self::PREFIX_SEPARATOR, $entry, 2), 2, null);

        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            self::fail($entry, 'ist keine IP-Adresse');
        }

        if ($prefix !== null) {
            self::validatePrefix($entry, $address, $prefix);
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function validatePrefix(string $entry, string $address, string $prefix): void
    {
        $maxPrefix = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? self::IPV6_MAX_PREFIX
            : self::IPV4_MAX_PREFIX;

        if (! ctype_digit($prefix) || (int) $prefix > $maxPrefix) {
            self::fail($entry, "hat kein gültiges Präfix (1 bis {$maxPrefix})");
        }

        if ((int) $prefix === 0) {
            self::fail($entry, 'umfasst alle Adressen und vertraut damit jedem Absender');
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function fail(string $entry, string $reason): never
    {
        throw new InvalidArgumentException(self::ENVIRONMENT_VARIABLE.": \"{$entry}\" {$reason}.");
    }
}
