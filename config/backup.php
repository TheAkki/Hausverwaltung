<?php

/*
 * Verschlüsseltes Backup (Konzept.md "## Backup-Konzept", "### Verschlüsseltes Backup").
 */
return [
    // Mindestlänge des Backup-Passworts. AES-ZIP leitet den Schlüssel nur mit
    // PBKDF2-SHA1 und 1000 Runden ab – ein langes Passwort ist der eigentliche Schutz.
    // Ein kleinerer Wert als password_min_length_floor wird auf diese Grenze angehoben.
    'password_min_length' => env('BACKUP_PASSWORD_MIN_LENGTH', 20),
    'password_min_length_floor' => 12,
    // Obergrenze gegen übergroße Eingaben.
    'password_max_length' => 256,

    // Ein Backup-Passwort nur über HTTPS (oder von diesem Rechner aus, 127.0.0.1/::1)
    // annehmen. false nur, wenn der Weg anders geschützt ist, z. B. im Heimnetz.
    'require_https' => env('BACKUP_ENCRYPTION_REQUIRE_HTTPS', true),

    // Importe je Benutzer und Minute (Web und API); mindestens 1.
    'import_attempts_per_minute' => env('BACKUP_IMPORT_ATTEMPTS_PER_MINUTE', 10),
];
