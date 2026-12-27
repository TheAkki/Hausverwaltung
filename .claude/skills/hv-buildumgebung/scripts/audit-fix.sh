#!/usr/bin/env bash
# Bekannte Sicherheitslücken in den Abhängigkeiten finden – und auf Wunsch beheben –,
# bevor die CI daran scheitert (Schritte „Bekannte Sicherheitslücken“ in
# .github/workflows/tests.yml: composer audit --locked, npm audit --omit=dev).
#
# Neue Sicherheitsmeldungen erscheinen täglich. Ein Stand, der gestern grün war,
# kann heute rot sein, ohne dass sich am Code etwas geändert hat. Daher vor jedem
# Push bzw. vor jedem „alles grün“ laufen lassen.
#
# Läuft im Projektverzeichnis (nicht in einer Kopie), weil die Korrektur in
# composer.lock bzw. package-lock.json landen muss.
#
# Aufruf:
#   .claude/skills/hv-buildumgebung/scripts/audit-fix.sh            nur prüfen
#   .claude/skills/hv-buildumgebung/scripts/audit-fix.sh --beheben  betroffene Pakete anheben
#
# --beheben hebt nur die gemeldeten Pakete an (composer update <pakete>
# --with-dependencies, npm audit fix ohne --force) und prüft danach erneut.
# Aufgegebene Pakete (abandoned) brauchen einen Ersatz und werden nur gemeldet.
#
# Exit-Code: 0 = keine Meldungen (mehr), 1 = Meldungen offen, 2 = falscher Aufruf.
set -euo pipefail

PROJECT="$(git rev-parse --show-toplevel)"
cd "$PROJECT"

REPORT_LINES=40

fix=false
case "${1:-}" in
    "") ;;
    --beheben) fix=true ;;
    -h|--help) sed -n '2,21p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "Unbekannte Option: $1" >&2; exit 2 ;;
esac

# Pakete mit Sicherheitsmeldung bzw. aufgegebene Pakete aus composer audit --format=json.
# "advisories" und "abandoned" sind ein Objekt je Paket oder eine leere Liste.
COMPOSER_PACKAGES='
import json, sys
d = json.load(sys.stdin)
key = sys.argv[1]
entries = d.get(key) or {}
for name in sorted(entries):
    if key == "abandoned":
        print(name, "(Ersatz: " + str(entries[name] or "keiner genannt") + ")")
    else:
        print(name, " ".join(sorted({a.get("advisoryId", "") for a in entries[name]})))
'

composer_report() {
    # composer audit endet mit Fehlercode, sobald es etwas findet – das ist hier kein Abbruch.
    { composer audit --locked --format=json 2>/dev/null || true; } | python3 -c "$COMPOSER_PACKAGES" "$1"
}

npm_total() {
    { npm audit --omit=dev --json 2>/dev/null || true; } \
        | python3 -c 'import json,sys; print(json.load(sys.stdin)["metadata"]["vulnerabilities"]["total"])'
}

lock_versions() {
    python3 -c '
import json, sys
for section in ("packages", "packages-dev"):
    for p in json.load(open(sys.argv[1])).get(section, []):
        print(p["name"], p["version"])
' composer.lock | sort
}

echo "Composer $(composer --version 2>/dev/null | awk '{print $3}') (die CI nutzt die jeweils aktuelle Version)"

open=0

# --- PHP ---------------------------------------------------------------------------
advisories="$(composer_report advisories)"
abandoned="$(composer_report abandoned)"

if [ -n "$advisories" ]; then
    echo "PHP-Pakete mit Sicherheitsmeldung:"
    sed 's/^/  /' <<< "$advisories"
    if $fix; then
        before="$(lock_versions)"
        # shellcheck disable=SC2046 # Paketnamen bewusst einzeln übergeben
        composer update $(cut -d' ' -f1 <<< "$advisories") --with-dependencies --no-interaction --no-progress --quiet
        echo "Geänderte Versionen in composer.lock:"
        changes="$(diff <(echo "$before") <(lock_versions) || true)"
        grep '^[<>]' <<< "$changes" | sed 's/^/  /' || echo "  keine"
        advisories="$(composer_report advisories)"
        if [ -n "$advisories" ]; then
            echo "Weiterhin betroffen (kein passendes Update im erlaubten Versionsbereich von composer.json?):"
            sed 's/^/  /' <<< "$advisories"
        fi
    fi
fi
[ -z "$advisories" ] || open=1

if [ -n "$abandoned" ]; then
    echo "Aufgegebene PHP-Pakete (brauchen einen Ersatz, kein automatisches Update):"
    sed 's/^/  /' <<< "$abandoned"
    open=1
fi

# --- npm ---------------------------------------------------------------------------
total="$(npm_total)"
if [ "$total" != "0" ]; then
    echo "npm: $total Sicherheitsmeldung(en) in den Laufzeit-Abhängigkeiten"
    { npm audit --omit=dev 2>/dev/null || true; } | sed 's/^/  /' | head -n "$REPORT_LINES"
    if $fix; then
        npm audit fix --omit=dev --ignore-scripts --no-fund --no-audit >/dev/null || true
        git --no-pager diff --stat -- package.json package-lock.json
        total="$(npm_total)"
        [ "$total" = "0" ] || echo "npm: weiterhin $total Meldung(en) – ggf. braucht es ein Major-Update (npm audit fix --force nur nach Rückfrage)."
    fi
fi
[ "$total" = "0" ] || open=1

if [ "$open" -eq 0 ]; then
    echo "Keine bekannten Sicherheitslücken (composer audit --locked, npm audit --omit=dev)."
elif ! $fix; then
    echo "Beheben mit: $0 --beheben"
fi

exit "$open"
