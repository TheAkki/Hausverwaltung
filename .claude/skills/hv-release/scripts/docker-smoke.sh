#!/usr/bin/env bash
# Das Docker-Image so bauen wie beim Release (docker-publish.yml: FAIL_ON_AUDIT=true,
# APP_VERSION gesetzt) und einmal starten – gehärtet wie in docker-compose.yml
# (read-only, ohne Capabilities, no-new-privileges, tmpfs) mit SQLite und einer
# Test-Adresse auf einer reservierten Domain. Geprüft wird, dass der Container
# hochkommt, /up und die Anmeldeseite antworten und die Version im Image steht.
#
# Die CI testet das Image nicht vor dem Veröffentlichen; Fehler im Dockerfile,
# im Entrypoint oder in der Produktionskonfiguration zeigen sich erst hier.
#
# Aufruf (im Projektverzeichnis):
#   .claude/skills/hv-release/scripts/docker-smoke.sh [--rev <commit>] [--arbeitsstand] [--behalten]
#
#   --rev <commit>   diesen Commit bauen (Standard: HEAD; nur eingecheckte Dateien)
#   --arbeitsstand   den Arbeitsordner bauen (wie "docker build .", mit .dockerignore)
#   --behalten       Image nicht löschen (Name wird ausgegeben); Container wird immer entfernt
#
# Exit-Code: 0 = gebaut und gestartet, 1 = Fehler, 2 = falscher Aufruf.
set -euo pipefail

PROJECT="$(git rev-parse --show-toplevel)"
IMAGE_REPO="hv-release-check"
VERSION_PREFIX="0.0.0-releasecheck.g"
# Kennung für ein Image aus dem Arbeitsordner: Es ist nicht der Commit, auch wenn die
# Commit-ID in der Version steht (Semver-Vorabkennung, von AppVersion akzeptiert).
WORKING_TREE_MARK="arbeitsstand"
TEST_ADMIN_EMAIL="admin@example.invalid"
CONTAINER_PORT=8080
BIND_ADDRESS="127.0.0.1"
CONTAINER_UID_GID="33:33"
READY_TIMEOUT_SECONDS=180
POLL_SECONDS=3
HTTP_TIMEOUT_SECONDS=5
HEALTH_PATH="/up"
LOGIN_PATH="/login"
VERSION_FILE="/var/www/html/VERSION"
LOG_LINES=60

rev="HEAD"
working_tree=false
keep=false

usage() {
    sed -n '2,18p' "$0" | sed 's/^# \{0,1\}//'
    exit 2
}

while [ "$#" -gt 0 ]; do
    case "$1" in
        --rev) [ "$#" -ge 2 ] || usage; rev="$2"; shift 2 ;;
        --arbeitsstand) working_tree=true; shift ;;
        --behalten) keep=true; shift ;;
        -h|--help) usage ;;
        *) echo "Unbekannte Option: $1" >&2; usage ;;
    esac
done

command -v docker >/dev/null || { echo "Fehlt: docker" >&2; exit 1; }
command -v curl >/dev/null || { echo "Fehlt: curl" >&2; exit 1; }
docker info >/dev/null 2>&1 || { echo "Docker-Daemon nicht erreichbar." >&2; exit 1; }

commit="$(git -C "$PROJECT" rev-parse --verify --quiet "$rev^{commit}")" \
    || { echo "Unbekannter Commit: $rev" >&2; exit 2; }
short="$(git -C "$PROJECT" rev-parse --short "$commit")"
suffix="$short"
version="$VERSION_PREFIX$short"
if $working_tree; then
    suffix="${short}-$WORKING_TREE_MARK"
    version="$version.$WORKING_TREE_MARK"
fi
image="$IMAGE_REPO:$suffix"
container="$IMAGE_REPO-$suffix-$$"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/$IMAGE_REPO.XXXXXX")"

cleanup() {
    docker rm -f -v "$container" >/dev/null 2>&1 || true
    if $keep; then
        echo "Image behalten: $image (löschen mit: docker rmi $image)"
    else
        docker rmi "$image" >/dev/null 2>&1 || true
    fi
    rm -rf -- "$WORK"
}
trap cleanup EXIT

fail() {
    echo "FEHLER: $1"
    if [ -n "${2:-}" ] && [ -f "$2" ]; then
        tail -n "$LOG_LINES" "$2" | sed -E 's/\x1b\[[0-9;]*m//g'
    fi
    exit 1
}

# --- Bauen ----------------------------------------------------------------------
build_args=(--build-arg FAIL_ON_AUDIT=true --build-arg "APP_VERSION=$version" -t "$image")
echo "Baue Image $image ($( $working_tree && echo "Arbeitsstand" || git -C "$PROJECT" log -1 --format='%h %s' "$commit"))"
start=$(date +%s)
if $working_tree; then
    docker build "${build_args[@]}" "$PROJECT" >"$WORK/build.log" 2>&1 || fail "docker build" "$WORK/build.log"
else
    # Nur eingecheckte Dateien dieses Commits, genau wie der Checkout in der CI.
    git -C "$PROJECT" archive --format=tar "$commit" \
        | docker build "${build_args[@]}" - >"$WORK/build.log" 2>&1 || fail "docker build" "$WORK/build.log"
fi
echo "gebaut in $(( $(date +%s) - start )) s, Größe $(docker image inspect -f '{{.Size}}' "$image" | awk '{printf "%.0f MB", $1/1000000}')"
grep -v " RUN " "$WORK/build.log" | grep "WARNUNG:" | sed 's/^/  /' || true

# --- Starten (gehärtet wie docker-compose.yml) ---------------------------------
docker run -d --name "$container" \
    -e ADMIN_EMAIL="$TEST_ADMIN_EMAIL" -e APP_ENV=production -e APP_DEBUG=false \
    -e LOG_CHANNEL=stderr -e DB_CONNECTION=sqlite -e MAIL_MAILER=log \
    -e SESSION_DRIVER=database -e CACHE_STORE=database -e QUEUE_CONNECTION=database \
    -e APP_BIND="$BIND_ADDRESS" -e PORT="$CONTAINER_PORT" \
    --security-opt no-new-privileges:true --cap-drop ALL --read-only \
    --tmpfs /tmp --tmpfs "/var/www/html/bootstrap/cache:uid=${CONTAINER_UID_GID%%:*},gid=${CONTAINER_UID_GID##*:},mode=0700" \
    --mount type=volume,dst=/var/www/html/storage \
    -p "$BIND_ADDRESS::$CONTAINER_PORT" "$image" >/dev/null || fail "docker run"

host_port="$(docker port "$container" "$CONTAINER_PORT/tcp" | head -1 | sed 's/.*://')"
base="http://$BIND_ADDRESS:$host_port"
echo "Container $container läuft auf $base"

deadline=$(( $(date +%s) + READY_TIMEOUT_SECONDS ))
until curl -fsS -m "$HTTP_TIMEOUT_SECONDS" -o /dev/null "$base$HEALTH_PATH" 2>/dev/null; do
    if [ "$(docker inspect -f '{{.State.Running}}' "$container")" != "true" ]; then
        docker logs "$container" >"$WORK/run.log" 2>&1 || true
        fail "Container hat sich beendet (Exit $(docker inspect -f '{{.State.ExitCode}}' "$container"))" "$WORK/run.log"
    fi
    if [ "$(date +%s)" -ge "$deadline" ]; then
        docker logs "$container" >"$WORK/run.log" 2>&1 || true
        fail "$HEALTH_PATH antwortet nicht nach $READY_TIMEOUT_SECONDS s" "$WORK/run.log"
    fi
    sleep "$POLL_SECONDS"
done
echo "$HEALTH_PATH antwortet"

login_status="$(curl -s -m "$HTTP_TIMEOUT_SECONDS" -o /dev/null -w '%{http_code}' "$base$LOGIN_PATH")"
[ "$login_status" = "200" ] || { docker logs "$container" >"$WORK/run.log" 2>&1 || true; fail "$LOGIN_PATH antwortet mit $login_status" "$WORK/run.log"; }
echo "$LOGIN_PATH antwortet mit 200"

image_version="$(docker exec "$container" cat "$VERSION_FILE" 2>/dev/null | tr -d '[:space:]')"
[ "$image_version" = "$version" ] || fail "VERSION im Image ist '$image_version', erwartet '$version'"
echo "Version im Image: $image_version"

docker logs "$container" >"$WORK/run.log" 2>&1 || true
if grep -Eiq '(\.ERROR|\.CRITICAL|PHP (Fatal|Warning)|emerg)' "$WORK/run.log"; then
    echo "Hinweis: Fehlermeldungen im Container-Log:"
    grep -Ei '(\.ERROR|\.CRITICAL|PHP (Fatal|Warning)|emerg)' "$WORK/run.log" | head -n "$LOG_LINES" | sed 's/^/  /'
fi

echo "Docker-Image grün"
