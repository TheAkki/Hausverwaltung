<?php

namespace App\Services\InvoiceSeries;

/**
 * Teilzahlungen, die fachlich nicht zur Rechnung passen – z. B. mehr als der
 * Rechnungsbetrag oder eine Kategorie, die die Rechnung nicht hat.
 */
final class InvalidPaymentException extends \InvalidArgumentException {}
