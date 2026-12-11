<?php

namespace App\Services;

/**
 * Eine Mietzahlung mit ausdrücklich angegebenem Monat passt nicht zum Mietvertrag:
 * kein gültiger Monat, keine Miete in diesem Monat oder die Miete ist schon gebucht
 * (RentPaymentBooker::bookMonth()). Seeder und API melden das als Fehler, statt die
 * Zahlung still zu übergehen.
 */
final class InvalidRentMonthException extends \InvalidArgumentException {}
