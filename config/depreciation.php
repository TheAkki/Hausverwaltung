<?php

/*
 * Abschreibungen (AfA) der Anlagegüter (Konzept.md "#### Abschreibungen (AfA)",
 * App\Services\Depreciation).
 */
return [
    // GWG-Grenze: Ein bewegliches Anlagegut mit Anschaffungskosten bis zu diesem Betrag
    // ist ein geringwertiges Wirtschaftsgut und darf sofort abgezogen werden. Die
    // Anwendung weist nur darauf hin. Gesetzlich 800 € netto; wer ohne Vorsteuerabzug
    // Bruttobeträge erfasst, kann den Bruttowert eintragen.
    'low_value_threshold' => (float) env('DEPRECIATION_LOW_VALUE_THRESHOLD', 800),

    // Längste erlaubte Nutzungsdauer in Jahren; der kleinste AfA-Satz ergibt sich daraus
    // (100 % / längste Nutzungsdauer), damit kein Abschreibungsplan endlos wird.
    'max_useful_life_years' => (int) env('DEPRECIATION_MAX_USEFUL_LIFE_YEARS', 100),
];
