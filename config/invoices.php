<?php

/*
 * Rechnungen und Serien (Konzept.md "### Rechnung", "#### Serie").
 */
return [
    // Prognosehorizont: Unbefristete wiederkehrende Rechnungen und Serien werden bis zum
    // Ende des Jahres prognostiziert, das so viele Jahre nach dem aktuellen liegt.
    // Werte außerhalb von min/max werden auf die Grenze gesetzt (OccurrenceSchedule).
    'forecast_horizon_years' => env('INVOICE_FORECAST_HORIZON_YEARS', 1),
    'forecast_horizon_years_min' => 0,
    // Obergrenze, damit eine Fehleingabe nicht Tausende Prognosezeilen erzeugt.
    'forecast_horizon_years_max' => 10,
];
