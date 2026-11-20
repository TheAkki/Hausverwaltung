<?php

/*
| Sprachen der Oberfläche für die Sprachauswahl in der Menüleiste: Anzeigename in der
| jeweiligen Sprache und Flagge (Datei unter public/). Welche Sprachen erlaubt sind,
| bestimmt App\Http\Middleware\SetLocale::SUPPORTED_LOCALES; jede davon braucht hier
| einen Eintrag (siehe LanguageSwitcherTest).
*/

return [
    'languages' => [
        'de' => ['name' => 'Deutsch', 'flag' => 'images/flags/de.svg'],
        'en' => ['name' => 'English', 'flag' => 'images/flags/gb.svg'],
    ],
];
