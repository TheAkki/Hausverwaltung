<?php

/*
 * Betragsfelder der Weboberfläche (App\Support\MoneyInput, NormalizeMoneyInput).
 */
return [
    // Formularfelder, deren Eingabe im deutschen Format ("1.234,56 €") vor der
    // Validierung in eine Zahl ("1234.56") umgewandelt wird. Punkt-Notation, "*" steht
    // für einen beliebigen Index (z. B. Zeilen einer Aufteilung). Gilt nur für Web-
    // Routen; die REST-API erwartet weiterhin JSON-Zahlen.
    'input_fields' => [
        'amount',
        'acquisition_cost',
        'depreciation_rate',
        'amount_min',
        'amount_max',
        'effective_amount',
        'initial_balance',
        'balance',
        'cold_rent',
        'deposit_amount',
        'rent_amount',
        'utility_advance_payment',
        'allocations.*.amount',
        'occurrences.*.amount',
    ],
];
