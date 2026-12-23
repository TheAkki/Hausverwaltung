#!/usr/bin/env bash
# PHP-Tests in einer temporären Kopie des Projekts ausführen – für Tests, die an der
# Datei public/hot eines laufenden Vite-Dev-Servers (composer run dev) scheitern
# (RelativeLinksTest, DocumentationScreenshotsTest). Der laufende Server bleibt
# unberührt.
#
# Die Kopie enthält weder .env, Datenbanken, storage-Inhalte (hochgeladene Belege),
# private-assets noch meine_daten: .env kommt wie in der CI aus .env.example.
# vendor und node_modules werden verlinkt; APP_BASE_PATH sorgt dafür, dass Laravel
# die Kopie und nicht das verlinkte Original als Basis nimmt. Die Kopie wird am Ende
# immer gelöscht.
#
# Aufruf (im Projektverzeichnis):
#   .claude/skills/hv-tests/scripts/run-isolated.sh [Testpfade/Optionen für php artisan test]
# Ohne Argumente laufen die beiden Dev-Server-empfindlichen Tests.
set -euo pipefail

PROJECT="$(git rev-parse --show-toplevel)"
DEFAULT_TESTS=(tests/Feature/RelativeLinksTest.php tests/Feature/DocumentationScreenshotsTest.php)
TIMEOUT_SECONDS=900

COPY="$(mktemp -d "${TMPDIR:-/tmp}/hv-testkopie.XXXXXX")"
trap 'rm -rf -- "$COPY"' EXIT

rsync -a \
    --exclude=/.git --exclude=/.claude --exclude=/vendor --exclude=/node_modules \
    --exclude=/public/hot --exclude=/.env --exclude=/private-assets \
    --exclude=/scripts/api-client/meine_daten --exclude='/database/*.sqlite' \
    --exclude='/storage/***' \
    "$PROJECT"/ "$COPY"/

mkdir -p "$COPY"/storage/app/public "$COPY"/storage/framework/{cache/data,sessions,testing,views} "$COPY"/storage/logs
ln -s "$PROJECT/vendor" "$COPY/vendor"
ln -s "$PROJECT/node_modules" "$COPY/node_modules"

cd "$COPY"
cp .env.example .env
php artisan key:generate --no-interaction >/dev/null

if [ "$#" -eq 0 ]; then
    set -- "${DEFAULT_TESTS[@]}"
fi

APP_BASE_PATH="$COPY" timeout "$TIMEOUT_SECONDS" php artisan test --compact "$@"
