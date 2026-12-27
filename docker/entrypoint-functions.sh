#!/bin/sh
# Funktionen für docker/entrypoint.sh. Eigene Datei, damit sie sich ohne Container
# testen lassen (tests/Unit/DockerEntrypointFunctionsTest.php). Beim Einlesen passiert
# nichts außer dem Festlegen von Konstanten und Funktionen.

APP_DIR="${APP_DIR:-/var/www/html}"
# Ein selbst erzeugter APP_KEY liegt im persistenten storage-Volume.
APP_KEY_FILE="${APP_KEY_FILE:-$APP_DIR/storage/app/.app_key}"
# Standard-Speicherort einer SQLite-Datenbank, ebenfalls im Volume.
SQLITE_DEFAULT_FILE="$APP_DIR/storage/app/database.sqlite"
DATABASE_READY_SCRIPT=/usr/local/lib/hausverwaltung/database-ready.php
DATABASE_READY_ERRORS=/tmp/database-ready.err
# Ausgabe der Probe, ob Laravel mit den Einstellungen aus der .env startet.
CONFIGURATION_ERRORS=/tmp/configuration.err
# Wie lange auf einen Datenbankserver gewartet wird (Sekunden).
DB_WAIT_INTERVAL=2
MYSQL_DEFAULT_PORT=3306
PGSQL_DEFAULT_PORT=5432
MAX_PORT=65535
# Ohne root darf nginx nur Ports ab 1024 öffnen.
MIN_UNPRIVILEGED_PORT=1024
DEFAULT_APP_PORT=8080
# Laufzeitdateien von nginx (PID, Zwischenspeicher, Listen-Zeile); /tmp ist auch bei
# schreibgeschütztem Dateisystem beschreibbar (tmpfs in docker-compose.yml).
NGINX_RUNTIME_DIR="${NGINX_RUNTIME_DIR:-/tmp/nginx}"
NGINX_TEMP_SUBDIRS="client_body fastcgi proxy scgi uwsgi"
NGINX_LISTEN_FILE_NAME=listen.conf
NGINX_LISTEN_ADDRESS=0.0.0.0
# Platzhalter in TRUSTED_PROXIES für das Gateway des Docker-Netzes.
DOCKER_GATEWAY_PLACEHOLDER=docker-gateway
ROUTE_TABLE="${ROUTE_TABLE:-/proc/net/route}"
DEFAULT_ROUTE_DESTINATION=00000000
# Referenzdaten (Standardkategorien, Standardvorlage, Themes); die Seeder legen nur
# Fehlendes an. Bewusst NICHT AdminUserSeeder: den Administrator legt
# "php artisan hv:admin" an, das Startpasswort erscheint dann im Terminal statt im Log.
REFERENCE_SEEDERS="CostCategorySeeder BillingTemplateSeeder ThemeSeeder"
# Backups (Konzept.md "### Große Backups und Wiederherstellen"): Arbeitsverzeichnis wie
# in config/backup.php, interne nginx-location für den Download (X-Accel-Redirect,
# Präfix wie backup.sendfile_prefix) und Schalter für den Backup-Worker in supervisord.
BACKUP_DEFAULT_DIRECTORY="$APP_DIR/storage/app/private/backups"
BACKUP_SUBDIRS="exports uploads work"
BACKUP_DOWNLOAD_FILE_NAME=backup-downloads.conf
BACKUP_DOWNLOAD_PREFIX=/_backup-downloads/
# Ohne root und ohne Leerzeichen o. Ä.: der Pfad landet in der nginx-Konfiguration.
BACKUP_DIRECTORY_PATTERN='^/[A-Za-z0-9._/-]*$'
BACKUP_DIRECTORY_HINT="Ein BACKUP_DIRECTORY außerhalb von storage braucht ein eingebundenes Verzeichnis, das UID 33 gehört (docker/README.md, „Backups auf einer eigenen Platte“)."
# Versionszeile beim Start: Produktname wie in config/about.php, Version aus der Datei
# VERSION (vom Build gesetzt, siehe Dockerfile ARG APP_VERSION). Erlaubte Zeichen und
# Länge wie in App\Support\AppVersion.
PRODUCT_NAME=Hausverwaltung
VERSION_FILE="${VERSION_FILE:-$APP_DIR/VERSION}"
VERSION_MAX_LENGTH=64

fail() {
    echo "FEHLER: $*" >&2
    exit 1
}

is_number() {
    case "$1" in
        "" | *[!0-9]*) return 1 ;;
        *) return 0 ;;
    esac
}

# Schreibt "Hausverwaltung <Version>" ins Log, damit Fehlerberichte die Version nennen.
# Fremde Zeichen werden entfernt (keine Steuerzeichen im Log), zu Langes gekürzt.
announce_version() {
    version=""
    if [ -r "$VERSION_FILE" ]; then
        version="$(head -n 1 "$VERSION_FILE" | tr -cd '0-9A-Za-z.+-' | cut -c "1-$VERSION_MAX_LENGTH")"
    fi
    echo "$PRODUCT_NAME ${version:-(Version unbekannt)}"
}

require_non_root() {
    # Das Image läuft als www-data; als root wären nginx, PHP und alle Dateien im
    # Volume ungeschützt. Für Wartung genügt "docker compose exec app …".
    [ "$(id -u)" != "0" ] || fail "Der Container darf nicht als root laufen (user: root entfernen)."
}

require_writable_storage() {
    [ -w "$APP_DIR/storage" ] || fail "$APP_DIR/storage ist für $(id -un) (UID $(id -u)) nicht beschreibbar." \
        "Bei einem eigenen Verzeichnis statt des Volumes: chown -R $(id -u):$(id -g) <Verzeichnis>"
}

require_admin_email() {
    # Ohne ADMIN_EMAIL gilt der Platzhalter aus config/app.php – wer sich mit ihm
    # registriert, wäre Administrator.
    case "${ADMIN_EMAIL:-}" in
        "" | *@example.com | *@example.org) fail "ADMIN_EMAIL muss auf die E-Mail-Adresse des Administrators gesetzt sein." ;;
        *@*) ;;
        *) fail "ADMIN_EMAIL ist keine E-Mail-Adresse: $ADMIN_EMAIL" ;;
    esac
}

validate_port() {
    PORT="${PORT:-$DEFAULT_APP_PORT}"
    if ! is_number "$PORT" || [ "$PORT" -lt "$MIN_UNPRIVILEGED_PORT" ] || [ "$PORT" -gt "$MAX_PORT" ]; then
        fail "PORT muss eine Zahl von $MIN_UNPRIVILEGED_PORT bis $MAX_PORT sein, nicht: $PORT"
    fi
    export PORT
}

prepare_nginx() {
    for subdir in $NGINX_TEMP_SUBDIRS; do
        mkdir -p "$NGINX_RUNTIME_DIR/$subdir"
    done
    printf 'listen %s:%s;\n' "$NGINX_LISTEN_ADDRESS" "$PORT" > "$NGINX_RUNTIME_DIR/$NGINX_LISTEN_FILE_NAME"
}

# Liest einen Schalter wie Laravel (true/false, 1/0, yes/no, on/off); $2 ist der Standard.
# Gibt "true" oder "false" aus; Unbekanntes beendet den Start.
switch_value() {
    case "$(printf '%s' "${2:-}" | tr '[:upper:]' '[:lower:]')" in
        "") echo "$3" ;;
        true | 1 | yes | on) echo true ;;
        false | 0 | no | off) echo false ;;
        *) fail "$1 muss true oder false sein (ist: $2)." ;;
    esac
}

# Legt das Arbeitsverzeichnis für Backups an, schreibt die interne nginx-location für
# fertige Exporte und legt fest, ob supervisord den Backup-Worker startet
# (BACKUP_QUEUE=false: Backups laufen dann in der Anfrage selbst, ohne Worker).
prepare_backups() {
    backup_directory="${BACKUP_DIRECTORY:-$BACKUP_DEFAULT_DIRECTORY}"
    printf '%s' "$backup_directory" | grep -Eq "$BACKUP_DIRECTORY_PATTERN" && ! printf '%s' "$backup_directory" | grep -q '\.\.' \
        || fail "BACKUP_DIRECTORY muss ein absoluter Pfad aus Buchstaben, Ziffern, . _ - / sein (ist: $backup_directory)."
    for subdir in $BACKUP_SUBDIRS; do
        mkdir -p "$backup_directory/$subdir" || fail "$backup_directory ist nicht beschreibbar. $BACKUP_DIRECTORY_HINT"
    done
    chmod 700 "$backup_directory" "$backup_directory"/* || fail "$backup_directory ist nicht beschreibbar. $BACKUP_DIRECTORY_HINT"
    mkdir -p "$NGINX_RUNTIME_DIR"
    printf 'location %s {\n    internal;\n    alias %s/exports/;\n}\n' "$BACKUP_DOWNLOAD_PREFIX" "${backup_directory%/}" \
        > "$NGINX_RUNTIME_DIR/$BACKUP_DOWNLOAD_FILE_NAME"
    HV_BACKUP_WORKER="$(switch_value BACKUP_QUEUE "${BACKUP_QUEUE:-}" true)" || exit 1
    export HV_BACKUP_WORKER
}

prepare_storage() {
    mkdir -p "$APP_DIR/storage/app/private" "$APP_DIR/storage/app/public" \
        "$APP_DIR/storage/framework/cache/data" "$APP_DIR/storage/framework/sessions" \
        "$APP_DIR/storage/framework/views" "$APP_DIR/storage/logs" "$APP_DIR/bootstrap/cache"
}

is_loopback_address() {
    case "$1" in
        127.*.*.* | ::1 | "[::1]") return 0 ;;
        *) return 1 ;;
    esac
}

# Gateway der Standardroute aus /proc/net/route. Die Adresse steht dort hexadezimal
# in umgekehrter Byte-Reihenfolge: 010012AC = 172.18.0.1.
docker_gateway() {
    [ -r "$ROUTE_TABLE" ] || return 1
    hex="$(awk -v destination="$DEFAULT_ROUTE_DESTINATION" '$2 == destination { print $3; exit }' "$ROUTE_TABLE")"
    case "$hex" in
        "" | *[!0-9A-Fa-f]*) return 1 ;;
    esac
    [ "${#hex}" -eq 8 ] || return 1
    printf '%d.%d.%d.%d\n' \
        "0x$(echo "$hex" | cut -c7-8)" "0x$(echo "$hex" | cut -c5-6)" \
        "0x$(echo "$hex" | cut -c3-4)" "0x$(echo "$hex" | cut -c1-2)"
}

configure_trusted_proxies() {
    [ -n "${TRUSTED_PROXIES:-}" ] || return 0

    # Wer X-Forwarded-For glaubt und zugleich direkt aus dem Netz erreichbar ist,
    # lässt jeden seine IP fälschen – und damit die Login-Sperre umgehen.
    if ! is_loopback_address "${APP_BIND:-}"; then
        fail "TRUSTED_PROXIES ist gesetzt, aber APP_BIND ist nicht 127.0.0.1 (sondern: ${APP_BIND:-leer})." \
            "Hinter einem Reverse Proxy auf demselben Rechner APP_BIND=127.0.0.1 setzen," \
            "sonst TRUSTED_PROXIES leer lassen."
    fi

    if echo "$TRUSTED_PROXIES" | grep -qi "$DOCKER_GATEWAY_PLACEHOLDER"; then
        gateway="$(docker_gateway)" || fail "Das Gateway des Docker-Netzes ist nicht ermittelbar; trage in TRUSTED_PROXIES die Adresse selbst ein."
        TRUSTED_PROXIES="$(echo "$TRUSTED_PROXIES" | sed "s/$DOCKER_GATEWAY_PLACEHOLDER/$gateway/gI")"
    fi
    export TRUSTED_PROXIES
    echo "Vertraue X-Forwarded-For/-Proto von: $TRUSTED_PROXIES"
}

# Lädt die Konfiguration einmal (APP_URL, TRUSTED_PROXIES, HV_REGISTRATION_ENABLED …).
# Eine ungültige Einstellung bricht so sofort mit ihrer Meldung ab, statt später
# als scheinbar nicht erreichbare Datenbank zu erscheinen.
check_configuration() {
    if ! php artisan env --no-ansi > "$CONFIGURATION_ERRORS" 2>&1; then
        # artisan rahmt die Meldung mit Leerzeichen ein; nur die Textzeilen zeigen,
        # ohne Stacktrace.
        sed -e '/^Stack trace:/,$d' -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e '/^$/d' \
            "$CONFIGURATION_ERRORS" >&2
        rm -f "$CONFIGURATION_ERRORS"
        fail "Ungültige Einstellung in der .env (siehe oben)."
    fi
    rm -f "$CONFIGURATION_ERRORS"
}

ensure_app_key() {
    if [ -n "${APP_KEY:-}" ]; then
        return
    fi
    if [ ! -s "$APP_KEY_FILE" ]; then
        echo "Kein APP_KEY gesetzt – erzeuge einen und speichere ihn in $APP_KEY_FILE."
        # Scheitert der Aufruf (z. B. an einer ungültigen Einstellung), steht die
        # Meldung in der Ausgabe – also anzeigen statt als Schlüssel speichern.
        if ! ( umask 077; php artisan key:generate --show --no-ansi > "$APP_KEY_FILE.tmp" ); then
            cat "$APP_KEY_FILE.tmp" >&2
            rm -f "$APP_KEY_FILE.tmp"
            fail "APP_KEY konnte nicht erzeugt werden (siehe oben)."
        fi
        mv "$APP_KEY_FILE.tmp" "$APP_KEY_FILE"
    fi
    APP_KEY="$(cat "$APP_KEY_FILE")"
    case "$APP_KEY" in
        base64:*) export APP_KEY ;;
        *) fail "$APP_KEY_FILE enthält keinen gültigen Schlüssel." ;;
    esac
}

configure_sqlite() {
    DB_DATABASE="${DB_DATABASE:-$SQLITE_DEFAULT_FILE}"
    case "$DB_DATABASE" in
        /*) ;;
        *) fail "DB_DATABASE muss für SQLite ein absoluter Pfad sein: $DB_DATABASE" ;;
    esac
    export DB_DATABASE
    if [ ! -f "$DB_DATABASE" ]; then
        mkdir -p "$(dirname "$DB_DATABASE")"
        touch "$DB_DATABASE"
    fi
}

configure_server_database() {
    default_port="$1"
    missing=""
    for variable in DB_HOST DB_DATABASE DB_USERNAME DB_PASSWORD; do
        eval "value=\${$variable:-}"
        [ -n "$value" ] || missing="$missing $variable"
    done
    [ -z "$missing" ] || fail "Für DB_CONNECTION=$DB_CONNECTION fehlen:$missing"

    DB_PORT="${DB_PORT:-$default_port}"
    if ! is_number "$DB_PORT" || [ "$DB_PORT" -lt 1 ] || [ "$DB_PORT" -gt "$MAX_PORT" ]; then
        fail "DB_PORT ist keine gültige Portnummer: $DB_PORT"
    fi
    export DB_PORT
}

configure_database() {
    DB_CONNECTION="${DB_CONNECTION:-sqlite}"
    export DB_CONNECTION
    case "$DB_CONNECTION" in
        sqlite) configure_sqlite ;;
        mysql | mariadb) configure_server_database "$MYSQL_DEFAULT_PORT" ;;
        pgsql) configure_server_database "$PGSQL_DEFAULT_PORT" ;;
        *) fail "DB_CONNECTION muss sqlite, mysql, mariadb oder pgsql sein, nicht: $DB_CONNECTION" ;;
    esac
}

wait_for_database() {
    timeout="${DB_WAIT_TIMEOUT:-60}"
    is_number "$timeout" || fail "DB_WAIT_TIMEOUT ist keine Zahl: $timeout"
    waited=0
    until php "$DATABASE_READY_SCRIPT" 2> "$DATABASE_READY_ERRORS"; do
        if [ "$waited" -ge "$timeout" ]; then
            cat "$DATABASE_READY_ERRORS" >&2
            fail "Datenbank ($DB_CONNECTION) nach $timeout Sekunden nicht erreichbar."
        fi
        echo "Warte auf die Datenbank ($DB_CONNECTION) …"
        sleep "$DB_WAIT_INTERVAL"
        waited=$((waited + DB_WAIT_INTERVAL))
    done
    rm -f "$DATABASE_READY_ERRORS"
}

seed_reference_data() {
    for seeder in $REFERENCE_SEEDERS; do
        php artisan db:seed --class="$seeder" --force --no-interaction
    done
}
