#!/bin/sh
# Start des Containers (läuft als www-data, nie als root): Version melden,
# Einstellungen prüfen, nginx-Port und Backups festlegen, Schlüssel und Datenbank vorbereiten,
# Migrationen ausführen, Caches aufbauen. Die Funktionen stehen in entrypoint-functions.sh.
set -eu

HV_LIB_DIR="${HV_LIB_DIR:-/usr/local/lib/hausverwaltung}"
# shellcheck source=docker/entrypoint-functions.sh
. "$HV_LIB_DIR/entrypoint-functions.sh"

cd "$APP_DIR"

announce_version
require_non_root
require_admin_email
require_writable_storage
validate_port
prepare_nginx
prepare_storage
prepare_backups
configure_trusted_proxies
check_configuration
ensure_app_key
configure_database
wait_for_database

php artisan migrate --force --no-interaction
seed_reference_data
# Speichert die Konfiguration samt der oben exportierten Werte (APP_KEY,
# TRUSTED_PROXIES …) im Cache; PHP-FPM liest sie von dort.
php artisan optimize --no-interaction

exec "$@"
