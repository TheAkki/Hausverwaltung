<?php

/*
 * Backup (Konzept.md "## Backup-Konzept", "### Verschlüsseltes Backup", "### Große
 * Backups und Wiederherstellen").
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

    // Importe je Benutzer und Minute (Web und API); mindestens 1. Gilt für den Start
    // eines Uploads und das Abschließen, nicht für die einzelnen Teile.
    'import_attempts_per_minute' => env('BACKUP_IMPORT_ATTEMPTS_PER_MINUTE', 10),

    /*
     * Große Backups (BackupRuns): Export und Import laufen im Hintergrund.
     */

    // Hintergrund-Läufe über die Queue. false: ein Backup läuft sofort in der Anfrage
    // (ohne Queue-Worker, dann gelten die Grenzen des Webservers).
    'queue' => env('BACKUP_QUEUE', true),
    // Queue-Verbindung der Läufe (config/queue.php); "sync" führt sie sofort aus.
    'queue_connection' => env('BACKUP_QUEUE_CONNECTION', 'backup'),
    // Name der Queue, auf die nur der Backup-Worker (php artisan backup:work) hört.
    'queue_name' => 'backup',

    // Größtes Backup in MB (Upload und Export).
    'max_megabytes' => env('BACKUP_MAX_MB', 8192),
    // Größe eines Upload-Teils in MB; bleibt unter der Upload-Grenze des Webservers
    // (docker/php/hausverwaltung.ini) und wird auf chunk_megabytes_min…max begrenzt.
    'chunk_megabytes' => env('BACKUP_CHUNK_MB', 8),
    'chunk_megabytes_min' => 1,
    'chunk_megabytes_max' => 32,
    // Größter Dateneintrag (backup.json bzw. eine Verwaltungsgruppe) in MB: Er wird
    // ganz gelesen und dekodiert, braucht also ein Vielfaches im Arbeitsspeicher.
    'max_data_megabytes' => env('BACKUP_MAX_DATA_MB', 64),
    // Speicherplatz in MB, der nach einem Upload oder Import mindestens frei bleibt.
    'disk_reserve_megabytes' => env('BACKUP_DISK_RESERVE_MB', 256),

    // Arbeitsverzeichnis für Uploads, Exporte und das Auspacken – auf dem Datenträger,
    // nie im Arbeitsspeicher (tmpfs). Im Docker-Image ein Teil des storage-Volumes.
    'directory' => env('BACKUP_DIRECTORY', storage_path('app/private/backups')),

    // Wie lange ein fertiger Export herunterladbar bleibt (Stunden).
    'download_ttl_hours' => env('BACKUP_DOWNLOAD_TTL_HOURS', 24),
    // Wie lange ein unvollständiger Upload auf seine Teile wartet (Stunden).
    'upload_ttl_hours' => env('BACKUP_UPLOAD_TTL_HOURS', 24),
    // Höchste Laufzeit eines Exports oder Imports in Sekunden (Queue-Worker); ein
    // länger laufender gilt beim Aufräumen als abgebrochen.
    'max_runtime_seconds' => env('BACKUP_MAX_RUNTIME', 21600),
    // Wie lange Einträge fertiger Läufe in der Liste bleiben (Tage).
    'history_days' => env('BACKUP_HISTORY_DAYS', 30),

    // Fertige Exporte liefert nginx selbst aus (X-Accel-Redirect), ohne sie durch PHP
    // und den Zwischenpuffer von nginx (tmpfs) zu leiten. Nur mit der passenden
    // internen location in docker/nginx/default.conf (im Docker-Image an).
    'sendfile' => env('BACKUP_SENDFILE', false),
    'sendfile_prefix' => '/_backup-downloads/',

    // Abstand in Sekunden, in dem die Weboberfläche den Stand laufender Backups abfragt.
    'status_poll_seconds' => 3,
];
