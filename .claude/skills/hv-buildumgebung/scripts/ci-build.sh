#!/usr/bin/env bash
# Eine frische Build-Umgebung wie in der CI (.github/workflows/tests.yml) bauen und
# alle Prüfungen darin laufen lassen: Klon des Projekts, composer install, Audits,
# Pint, Frontend-Build, .env aus .env.example, PHP-, JavaScript- und Python-Tests.
#
# Warum: Lokal grüne Tests können in der CI scheitern, weil die eigene .env,
# Umgebungsvariablen der Shell, nicht eingecheckte Dateien oder storage-Inhalte
# fehlen. Die Kopie hat nichts davon; die Schritte laufen mit einer leeren
# Umgebung (env -i), nur PATH, HOME und TMPDIR werden durchgereicht.
#
# Aufruf (im Projektverzeichnis):
#   .claude/skills/hv-buildumgebung/scripts/ci-build.sh [Optionen]
#
# Optionen:
#   --rev <commit>    diesen Commit bauen (Standard: HEAD)
#   --arbeitsstand    statt eines Commits den aktuellen Arbeitsstand bauen
#                     (eingecheckte und neue, nicht ignorierte Dateien)
#   --weiter          nach einem Fehler weitermachen und am Ende zusammenfassen
#                     (die CI bricht beim ersten Fehler ab)
#   --behalten        die Umgebung am Ende nicht löschen (Pfad wird ausgegeben)
#   --nur <schritte>  nur diese Schritte, durch Komma getrennt (siehe STEPS)
#
# Exit-Code: 0, wenn alle Schritte grün sind, sonst 1; 2 bei falschem Aufruf.
set -euo pipefail

PROJECT="$(git rev-parse --show-toplevel)"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# Liest die Zahlen (Tests, Dateien) aus dem Protokoll eines Schritts.
STEP_SUMMARY="$SCRIPT_DIR/step_summary.py"
WORKFLOW="$PROJECT/.github/workflows/tests.yml"
TIMEOUT_SECONDS=1800
WORK_PREFIX="hv-buildumgebung"
LOG_LINES=60
LINE_CHARS=2000

# Reihenfolge wie in tests.yml; Name -> Befehl (läuft im Klon).
STEPS=(composer audit-php pint build audit-npm prepare php-tests js-tests python-tests python-lint)
declare -A COMMANDS=(
    [composer]="composer install --no-interaction --no-progress --prefer-dist"
    [audit-php]="composer audit --locked"
    [pint]="vendor/bin/pint --test"
    [build]="npm ci --ignore-scripts && npm run build"
    [audit-npm]="npm audit --omit=dev"
    [prepare]="cp .env.example .env && php artisan key:generate --no-interaction"
    [php-tests]="php artisan test --compact"
    [js-tests]="npm test"
    [python-tests]="cd scripts/api-client && python3 -m unittest discover -s tests -t ."
    [python-lint]="cd scripts/api-client && python3 -m flake8 ."
)

rev="HEAD"
working_tree=false
keep_going=false
keep=false
only=""

usage() {
    sed -n '2,24p' "$0" | sed 's/^# \{0,1\}//'
    exit 2
}

while [ "$#" -gt 0 ]; do
    case "$1" in
        --rev) [ "$#" -ge 2 ] || usage; rev="$2"; shift 2 ;;
        --arbeitsstand) working_tree=true; shift ;;
        --weiter) keep_going=true; shift ;;
        --behalten) keep=true; shift ;;
        --nur) [ "$#" -ge 2 ] || usage; only="$2"; shift 2 ;;
        -h|--help) usage ;;
        *) echo "Unbekannte Option: $1" >&2; usage ;;
    esac
done

# Vorstufen, ohne die ein Schritt nicht laufen kann (vendor, node_modules, .env, public/build).
declare -A DEPENDS=(
    [audit-php]="composer" [pint]="composer" [prepare]="composer"
    [php-tests]="composer build prepare" [js-tests]="build"
)

if [ -n "$only" ]; then
    IFS=',' read -r -a selected <<< "$only"
    wanted=" "
    for step in "${selected[@]}"; do
        [ -n "${COMMANDS[$step]+x}" ] || { echo "Unbekannter Schritt: $step (bekannt: ${STEPS[*]})" >&2; exit 2; }
        wanted+="$step ${DEPENDS[$step]:-} "
    done
else
    wanted=" ${STEPS[*]} "
fi

# --- Vorprüfung: PHP-Version und Erweiterungen wie in tests.yml -----------------
workflow_env() {
    grep -E "^\s+$1:" "$WORKFLOW" | head -1 | sed -E 's/^[^:]+:\s*"?([^"]*)"?\s*$/\1/'
}

check_tools() {
    local php_version extensions missing=()
    php_version="$(workflow_env PHP_VERSION)"
    if [ -n "$php_version" ] && [[ "$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')" != "$php_version" ]]; then
        echo "Hinweis: lokal PHP $(php -r 'echo PHP_VERSION;'), die CI nutzt $php_version." >&2
    fi
    extensions="$(workflow_env PHP_EXTENSIONS)"
    for ext in ${extensions//,/ }; do
        php -m | grep -qix "$ext" || missing+=("$ext")
    done
    if [ "${#missing[@]}" -gt 0 ]; then
        echo "Hinweis: PHP-Erweiterungen fehlen lokal, die CI hat sie: ${missing[*]}" >&2
    fi
    for tool in composer npm node python3 rsync git; do
        command -v "$tool" >/dev/null || { echo "Fehlt: $tool" >&2; exit 1; }
    done
    for tool in doxygen dot; do
        command -v "$tool" >/dev/null || echo "Hinweis: $tool fehlt (in der CI installiert, für docs:api)." >&2
    done
}

# --- Umgebung anlegen -------------------------------------------------------------
WORK="$(mktemp -d "${TMPDIR:-/tmp}/$WORK_PREFIX.XXXXXX")"
cleanup() {
    if $keep; then
        echo "Umgebung behalten: $WORK"
    else
        rm -rf -- "$WORK"
    fi
}
trap cleanup EXIT

check_tools

if $working_tree; then
    echo "Baue den Arbeitsstand von $PROJECT"
    (cd "$PROJECT" && git ls-files -z --cached --others --exclude-standard) \
        | rsync -a --from0 --files-from=- --ignore-missing-args "$PROJECT"/ "$WORK"/
else
    commit="$(git -C "$PROJECT" rev-parse --verify --quiet "$rev^{commit}")" \
        || { echo "Unbekannter Commit: $rev" >&2; exit 2; }
    echo "Baue Commit $(git -C "$PROJECT" log -1 --format='%h %s' "$commit")"
    git clone -q --no-checkout "$PROJECT" "$WORK"
    git -C "$WORK" checkout -q "$commit"
    if [ -n "$(git -C "$PROJECT" status --porcelain)" ] && [ "$rev" = "HEAD" ]; then
        echo "Hinweis: nicht eingecheckte Änderungen sind nicht dabei (dafür --arbeitsstand)." >&2
    fi
fi

# Saubere Umgebung: nichts aus der eigenen Shell (z. B. ADMIN_EMAIL) gelangt hinein.
# XDEBUG_MODE=off, weil die CI ohne Abdeckung läuft (coverage: none).
run_clean() {
    env -i PATH="$PATH" HOME="$HOME" TMPDIR="${TMPDIR:-/tmp}" LANG=C.UTF-8 XDEBUG_MODE=off CI=true \
        timeout "$TIMEOUT_SECONDS" bash -c "$1"
}

# --- Schritte ---------------------------------------------------------------------
# Fehlerausgabe: das Ende des Protokolls, ohne Farbcodes. In der leeren Umgebung
# gibt php artisan test die normale Konsolenausgabe aus (Fehler und Zusammenfassung
# stehen am Ende), nicht die JSON-Zeile wie in einer Agenten-Sitzung.
show_failure() {
    local log="$1"
    echo "FEHLER (Protokoll: $log)"
    tail -n "$LOG_LINES" "$log" | sed -E 's/\x1b\[[0-9;]*m//g' | cut -c1-"$LINE_CHARS"
}

# "grün" bzw. "FEHLER", ergänzt um die Zahlen aus dem Protokoll, wenn es welche gibt.
# Ein Fehler beim Auslesen ändert das Ergebnis des Schritts nicht.
step_result() {
    local status="$1" step="$2" log="$3" details
    details="$(python3 -I "$STEP_SUMMARY" "$step" "$log" 2>/dev/null || true)"
    if [ -n "$details" ]; then
        echo "$status ($details)"
    else
        echo "$status"
    fi
}

declare -A RESULTS=()
failed=0
for step in "${STEPS[@]}"; do
    [[ "$wanted" == *" $step "* ]] || continue
    log="$WORK/.ci-$step.log"
    printf '%-14s ' "$step"
    if (cd "$WORK" && run_clean "${COMMANDS[$step]}") >"$log" 2>&1; then
        RESULTS[$step]="$(step_result grün "$step" "$log")"
        echo "${RESULTS[$step]}"
    else
        RESULTS[$step]="$(step_result FEHLER "$step" "$log")"
        failed=1
        show_failure "$log"
        if ! $keep_going; then
            break
        fi
    fi
done

echo
echo "Zusammenfassung:"
for step in "${STEPS[@]}"; do
    [[ "$wanted" == *" $step "* ]] || continue
    printf '  %-14s %s\n' "$step" "${RESULTS[$step]:-nicht gelaufen}"
done

exit "$failed"
