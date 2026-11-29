<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Validates that a value is a structurally valid IBAN, including the ISO 7064
 * MOD 97-10 checksum (the two digits after the country code). Leerzeichen (z. B. die
 * übliche Schreibweise in 4er-Blöcken) zählen bei der Länge nicht mit.
 */
class ValidIban implements ValidationRule
{
    /** Höchstlänge einer IBAN ohne Leerzeichen (ISO 13616). */
    public const MAX_LENGTH = 34;

    /** Höchstlänge der Eingabe samt Leerzeichen (Breite der Datenbankspalte). */
    public const MAX_INPUT_LENGTH = 255;

    /** Ländercode, zwei Prüfziffern, 11–30 alphanumerische Zeichen (Kontoangabe). */
    private const FORMAT = '/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/';

    /** Rest, den eine gültige IBAN bei MOD 97-10 ergibt. */
    private const VALID_REMAINDER = 1;

    private const MODULUS = 97;

    /** Zahlenwert von "A" im Prüfsummenverfahren (A=10 … Z=35). */
    private const LETTER_OFFSET = 10;

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $problem = self::problem((string) $value);

        if ($problem !== null) {
            $fail($problem);
        }
    }

    /**
     * Fehlermeldung für eine ungültige IBAN oder null, wenn sie gültig ist – für
     * Aufrufer ohne Validator (Seeder, Backup-Import), damit überall dieselbe Regel gilt.
     */
    public static function problem(string $value): ?string
    {
        if (mb_strlen($value) > self::MAX_INPUT_LENGTH) {
            return 'Die Eingabe für die IBAN ist zu lang.';
        }

        $iban = strtoupper(str_replace(' ', '', $value));

        if (strlen($iban) > self::MAX_LENGTH) {
            return sprintf('Die IBAN darf ohne Leerzeichen höchstens %d Zeichen haben.', self::MAX_LENGTH);
        }

        if (! preg_match(self::FORMAT, $iban)) {
            return 'Die IBAN hat kein gültiges Format.';
        }

        return self::checksumMatches($iban) ? null : 'Die IBAN-Prüfsumme ist ungültig.';
    }

    /**
     * ISO 7064 MOD 97-10: die ersten vier Zeichen ans Ende, Buchstaben in Zahlen
     * umwandeln, der Rest der Division durch 97 muss 1 sein.
     */
    private static function checksumMatches(string $iban): bool
    {
        $rearranged = substr($iban, 4).substr($iban, 0, 4);

        $remainder = 0;
        foreach (str_split($rearranged) as $char) {
            $digits = ctype_alpha($char) ? (string) (ord($char) - ord('A') + self::LETTER_OFFSET) : $char;

            foreach (str_split($digits) as $digit) {
                $remainder = ($remainder * 10 + (int) $digit) % self::MODULUS;
            }
        }

        return $remainder === self::VALID_REMAINDER;
    }
}
