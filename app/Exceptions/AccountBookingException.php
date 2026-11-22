<?php

namespace App\Exceptions;

/**
 * Eine Buchung verletzt eine Regel des Kontensystems, z. B. liegt sie vor dem
 * Startdatum (der Initialbuchung) des Kontos, oder eine Saldenbuchung kollidiert mit
 * einer anderen (siehe App\Services\Accounts\AccountBookingRules).
 *
 * Eine RuntimeException, damit Seeder und Backup-Import mit dieser Meldung abbrechen;
 * in Web und API wird sie in bootstrap/app.php zu einem Validierungsfehler am Feld $field.
 */
class AccountBookingException extends \RuntimeException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
