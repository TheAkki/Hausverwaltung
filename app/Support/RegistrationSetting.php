<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Prüft die Einstellung HV_REGISTRATION_ENABLED: ob sich jeder über /register selbst
 * ein Konto anlegen darf. Abgeschaltet legt nur noch der Administrator neue Benutzer an
 * (Benutzerverwaltung im Web und POST /api/users, siehe UserPolicy).
 *
 * Nicht gesetzt oder leer bedeutet "erlaubt" (bisheriges Verhalten). Ein Wert, der
 * kein eindeutiger Wahrheitswert ist, fällt beim Start auf – sonst würde ein Tippfehler
 * wie "flase" die Registrierung unbemerkt offen lassen.
 */
final class RegistrationSetting
{
    public const ENVIRONMENT_VARIABLE = 'HV_REGISTRATION_ENABLED';

    public const DEFAULT_ENABLED = true;

    private const TRUE_VALUES = ['true', '1', 'yes', 'on'];

    private const FALSE_VALUES = ['false', '0', 'no', 'off'];

    /**
     * Wandelt den Wert aus der Umgebung (env() liefert "true"/"false" schon als bool)
     * in einen Wahrheitswert.
     *
     * @throws InvalidArgumentException bei einem unbekannten Wert
     */
    public static function enabled(bool|int|string|null $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        $normalized = strtolower(trim((string) $value));

        if ($normalized === '') {
            return self::DEFAULT_ENABLED;
        }

        if (in_array($normalized, self::TRUE_VALUES, true)) {
            return true;
        }

        if (in_array($normalized, self::FALSE_VALUES, true)) {
            return false;
        }

        throw new InvalidArgumentException(
            self::ENVIRONMENT_VARIABLE.' muss true oder false sein, nicht: '.$value
        );
    }
}
