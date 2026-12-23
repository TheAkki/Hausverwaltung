<?php

/*
 * Logo und Favicon der Anwendung.
 *
 * Alle Dateien liegen unter public/ im Verzeichnis "directory". Das App-Icon ist
 * quadratisch und dient als Favicon und als Logo in der Navigation; die beiden
 * Wortmarken zeigen Icon und Schriftzug für helle bzw. dunkle Hintergründe.
 * Im Verzeichnis liegt außerdem eine rote Variante des App-Icons
 * (hausverwaltung-app-icon-rot.svg) als Alternative.
 *
 * public/favicon.ico und public/apple-touch-icon.png sind Rastergrafiken des
 * App-Icons für Programme, die kein SVG lesen. Nach einem Wechsel des App-Icons
 * erzeugt "php artisan branding:icons" sie neu (braucht Inkscape und ImageMagick).
 */
return [
    'directory' => 'images/logo',

    'app_icon' => 'hausverwaltung-app-icon-blau.svg',

    'logo_light' => 'hausverwaltung-logo-hell.svg',

    'logo_dark' => 'Hausverwaltung-Logo-dunkel-blau.svg',

    // Werkzeuge für php artisan branding:icons.
    'inkscape' => env('BRANDING_INKSCAPE', 'inkscape'),

    'imagemagick' => env('BRANDING_IMAGEMAGICK', 'convert'),

    // Kantenlängen in Pixeln, die favicon.ico enthält (ICO erlaubt höchstens 256).
    'favicon_sizes' => [16, 32, 48],

    // Kantenlänge des Icons für "Zum Home-Bildschirm" auf iPhone und iPad.
    'touch_icon_size' => 180,

    'timeout_seconds' => 60,

    'work_directory' => storage_path('framework/branding-icons'),
];
