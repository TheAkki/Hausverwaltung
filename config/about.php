<?php

/*
| Angaben „Über die Anwendung“: Produktname, Lizenz und Quellcode. Erscheinen in der
| Fußzeile, im Profilabschnitt „Über“, im Creator-Feld der PDFs und (Produktname) in
| der Versionszeile des Containerstarts (docker/entrypoint-functions.sh). Die Version
| selbst steht in der Datei VERSION (App\Support\AppVersion).
*/

return [
    // Name der Software – bewusst nicht APP_NAME, den der Betreiber frei wählt.
    'product' => 'Hausverwaltung',

    'license' => 'GPL-2.0-or-later',

    'license_url' => 'https://www.gnu.org/licenses/old-licenses/gpl-2.0.html',

    // Repository des Quellcodes; ein eigener Fork kann seine Adresse setzen. Leer
    // blendet den Link aus. Nur http(s)-Adressen werden verlinkt.
    'source_url' => env('HV_SOURCE_URL', 'https://github.com/TheAkki/Hausverwaltung'),

    // Pfad einer Commit-Seite unterhalb von source_url (GitHub, GitLab, Gitea).
    'commit_path' => '/commit/',
];
