#!/bin/sh
# Verschlüsseltes Backup der Hausverwaltung per Cronjob oder systemd-Timer auf dem
# Docker-Host – Anleitung: docker/backup/README.md
#
# Token und Backup-Passwort stehen nur in einer curl-Konfigurationsdatei (Rechte 0600).
# So erscheinen sie weder in der Prozessliste (ps), noch in der crontab, der
# Shell-History oder in Protokollen.
#
# Einstellungen als Umgebungsvariablen (keine Geheimnisse):
#   HV_BACKUP_URL          Adresse der API, z. B. https://hausverwaltung.example.org/api (Pflicht)
#   HV_BACKUP_CURL_CONFIG  curl-Konfiguration mit Token und Passwort
#                          (Standard: $CREDENTIALS_DIRECTORY/backup.curl unter systemd,
#                          sonst /etc/hausverwaltung/backup.curl)
#   HV_BACKUP_DIR          Zielverzeichnis (Standard: /var/backups/hausverwaltung)
#   HV_BACKUP_TYPE         full = Gesamt-Backup (Token des Administrators) oder user (Standard: full)
#   HV_BACKUP_RESOLVE      IP-Adresse (ohne Port) für den Hostnamen der URL, z. B. 127.0.0.1:
#                          der Aufruf bleibt auf diesem Rechner, das Zertifikat passt trotzdem
#                          (optional). Der Port kommt aus HV_BACKUP_URL – bei https:// 443 (Apache)
#   HV_BACKUP_KEEP_DAYS    Backups löschen, die älter sind; 0 = nie (Standard: 30)
#   HV_BACKUP_MAX_TIME     Abbruch nach so vielen Sekunden (Standard: 900)
#   HV_BACKUP_ALLOW_HTTP   true erlaubt http:// – nur zusammen mit
#                          BACKUP_ENCRYPTION_REQUIRE_HTTPS=false in der .env der Anwendung
#
# Ausgabe nur im Fehlerfall (für die Cron-Mail); Exit-Code 0 bei Erfolg.

set -eu
umask 077

DEFAULT_CURL_CONFIG=/etc/hausverwaltung/backup.curl
CREDENTIAL_NAME=backup.curl
DEFAULT_DIR=/var/backups/hausverwaltung
DEFAULT_TYPE=full
DEFAULT_KEEP_DAYS=30
DEFAULT_MAX_TIME=900
ENCRYPTION=aes-256
FILE_PREFIX=hausverwaltung
HTTP_OK=200
ERROR_BODY_BYTES=500
ZIP_MAGIC=504b0304
# Platzhalter aus backup.curl.example, die ersetzt sein müssen
PLACEHOLDERS='<TOKEN>|<PASSWORT>'

EXIT_CONFIG=2
EXIT_DOWNLOAD=3
EXIT_ARCHIVE=4

fail() {
    code=$1
    shift
    echo "hv-backup: $*" >&2
    exit "$code"
}

is_number() {
    case "$1" in
        '' | *[!0-9]*) return 1 ;;
        *) return 0 ;;
    esac
}

curl_config_path() {
    if [ -n "${HV_BACKUP_CURL_CONFIG:-}" ]; then
        echo "$HV_BACKUP_CURL_CONFIG"
    elif [ -n "${CREDENTIALS_DIRECTORY:-}" ] && [ -f "$CREDENTIALS_DIRECTORY/$CREDENTIAL_NAME" ]; then
        echo "$CREDENTIALS_DIRECTORY/$CREDENTIAL_NAME"
    else
        echo "$DEFAULT_CURL_CONFIG"
    fi
}

# Liegt die Datei im Credential-Verzeichnis von systemd (LoadCredential=)?
is_systemd_credential() {
    [ -n "${CREDENTIALS_DIRECTORY:-}" ] && [ "$1" = "$CREDENTIALS_DIRECTORY/$CREDENTIAL_NAME" ]
}

# Die Datei mit den Geheimnissen: vorhanden, nur für ihren Besitzer lesbar, und der
# Besitzer ist der Benutzer dieses Laufs. Ein systemd-Credential schützt systemd selbst
# (gehört root, Lesezugriff per ACL nur für diesen Dienst) – dort entfallen diese Prüfungen.
check_curl_config() {
    file=$1
    [ -f "$file" ] || fail "$EXIT_CONFIG" "curl-Konfiguration fehlt: $file"
    [ -r "$file" ] || fail "$EXIT_CONFIG" "curl-Konfiguration nicht lesbar: $file"
    if grep -Eq "$PLACEHOLDERS" "$file"; then
        fail "$EXIT_CONFIG" "curl-Konfiguration enthält noch Platzhalter: $file"
    fi
    is_systemd_credential "$file" && return 0
    if [ -n "$(find "$file" -prune \( -perm -040 -o -perm -004 -o -perm -020 -o -perm -002 \) -print)" ]; then
        fail "$EXIT_CONFIG" "curl-Konfiguration ist für andere lesbar, bitte: chmod 600 $file"
    fi
    if [ -z "$(find "$file" -prune -user "$(id -u)" -print)" ]; then
        fail "$EXIT_CONFIG" "curl-Konfiguration gehört nicht dem Benutzer dieses Laufs: $file"
    fi
}

# Erlaubte Protokolle für curl: nur https, außer HV_BACKUP_ALLOW_HTTP=true.
protocols_for() {
    url=$1
    case "$url" in
        https://*) echo '=https' ;;
        http://*)
            [ "${HV_BACKUP_ALLOW_HTTP:-false}" = true ] \
                || fail "$EXIT_CONFIG" "http:// nur mit HV_BACKUP_ALLOW_HTTP=true – das Passwort ginge unverschlüsselt über das Netz"
            echo '=http' ;;
        *) fail "$EXIT_CONFIG" "HV_BACKUP_URL muss mit https:// beginnen: $url" ;;
    esac
}

endpoint_for() {
    case "$1" in
        full) echo '/backup/full' ;;
        user) echo '/backup' ;;
        *) fail "$EXIT_CONFIG" "HV_BACKUP_TYPE muss full oder user sein: $1" ;;
    esac
}

# --resolve host:port:adresse aus der URL, damit der Aufruf den Rechner nicht verlässt.
resolve_option() {
    url=$1
    address=$2
    case "$address" in
        *[!0-9a-fA-F.:]* ) fail "$EXIT_CONFIG" "HV_BACKUP_RESOLVE ist keine IP-Adresse: $address" ;;
        *:*:*) ;;   # IPv6 hat mindestens zwei Doppelpunkte
        *:*) fail "$EXIT_CONFIG" "HV_BACKUP_RESOLVE ist nur die IP-Adresse, ohne Port: $address – den Port bestimmt HV_BACKUP_URL (https: 443, also Apache)" ;;
    esac
    scheme=${url%%://*}
    authority=${url#*://}
    authority=${authority%%/*}
    case "$authority" in
        *]) host=$authority ;;   # [IPv6] ohne Port
        *:*) host=${authority%:*} ;;
        *) host=$authority ;;
    esac
    if [ "$host" = "$authority" ]; then
        [ "$scheme" = https ] && port=443 || port=80
    else
        port=${authority##*:}
    fi
    is_number "$port" || fail "$EXIT_CONFIG" "Port in HV_BACKUP_URL ungültig: $url"
    case "$address" in
        *:*) echo "$host:$port:[$address]" ;;
        *) echo "$host:$port:$address" ;;
    esac
}

# Ein ZIP, dessen erster Eintrag verschlüsselt ist (Bit 0 der Flags im Local File Header).
check_archive() {
    file=$1
    magic=$(od -An -tx1 -N4 "$file" | tr -d ' \n')
    [ "$magic" = "$ZIP_MAGIC" ] || fail "$EXIT_ARCHIVE" "Antwort ist kein ZIP-Archiv"
    flags=$(od -An -tx1 -j6 -N1 "$file" | tr -d ' \n')
    [ $((0x$flags & 1)) -eq 1 ] || fail "$EXIT_ARCHIVE" "Das Backup ist nicht verschlüsselt – nicht gespeichert"
}

remove_old_backups() {
    dir=$1
    days=$2
    [ "$days" -gt 0 ] || return 0
    find "$dir" -maxdepth 1 -type f -name "$FILE_PREFIX-*.zip" -mtime +"$days" -exec rm -f {} +
}

main() {
    url=${HV_BACKUP_URL:-}
    [ -n "$url" ] || fail "$EXIT_CONFIG" "HV_BACKUP_URL fehlt, z. B. https://hausverwaltung.example.org/api"
    url=${url%/}
    dir=${HV_BACKUP_DIR:-$DEFAULT_DIR}
    type=${HV_BACKUP_TYPE:-$DEFAULT_TYPE}
    keep_days=${HV_BACKUP_KEEP_DAYS:-$DEFAULT_KEEP_DAYS}
    max_time=${HV_BACKUP_MAX_TIME:-$DEFAULT_MAX_TIME}
    is_number "$keep_days" || fail "$EXIT_CONFIG" "HV_BACKUP_KEEP_DAYS muss eine Zahl sein: $keep_days"
    is_number "$max_time" || fail "$EXIT_CONFIG" "HV_BACKUP_MAX_TIME muss eine Zahl sein: $max_time"

    protocols=$(protocols_for "$url")
    endpoint=$(endpoint_for "$type")
    config=$(curl_config_path)
    check_curl_config "$config"

    set --
    if [ -n "${HV_BACKUP_RESOLVE:-}" ]; then
        resolve=$(resolve_option "$url" "$HV_BACKUP_RESOLVE")
        set -- --resolve "$resolve"
    fi

    mkdir -p "$dir"
    [ -w "$dir" ] || fail "$EXIT_CONFIG" "Zielverzeichnis nicht beschreibbar: $dir"

    part="$dir/.$FILE_PREFIX-$$.part"
    trap 'rm -f "$part"' EXIT
    trap 'exit 1' INT TERM

    status=$(curl --silent --show-error --proto "$protocols" --max-time "$max_time" \
        --config "$config" --header 'Accept: application/json' "$@" \
        --output "$part" --write-out '%{http_code}' \
        "$url$endpoint?encryption=$ENCRYPTION") \
        || fail "$EXIT_DOWNLOAD" "Download fehlgeschlagen (curl)"

    if [ "$status" != "$HTTP_OK" ]; then
        message=$(head -c "$ERROR_BODY_BYTES" "$part" 2>/dev/null || true)
        fail "$EXIT_DOWNLOAD" "API antwortet mit HTTP $status: $message"
    fi

    check_archive "$part"
    mv "$part" "$dir/$FILE_PREFIX-$type-$(date +%Y-%m-%d_%H%M%S).zip"
    remove_old_backups "$dir" "$keep_days"
}

main
