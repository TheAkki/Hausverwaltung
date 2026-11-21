<?php

namespace App\Exceptions;

/**
 * Der Schalter "Wird über die Betriebskostenabrechnung verrechnet" ist für die
 * Zuordnung der Rechnung nicht erlaubt (nur an einem Mietvertrag, siehe
 * Invoice::allowsSettlingViaBilling()).
 *
 * Eine RuntimeException, damit Seeder und Backup-Import mit dieser Meldung abbrechen;
 * in Web und API wird sie in bootstrap/app.php zu einem Validierungsfehler am Feld $field.
 */
class SettlementNotAllowedException extends \RuntimeException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
