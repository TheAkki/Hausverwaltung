<?php

namespace App\Services\Payments;

/**
 * Zahlungen, die fachlich nicht zur Rechnung passen – z. B. mehr als der fällige
 * Betrag eines Termins oder eine Rechnung ohne Kostenzeilen.
 */
final class InvalidPaymentException extends \InvalidArgumentException {}
