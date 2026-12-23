#!/bin/sh
# Versionskennung des Docker-Images nach Semantic Versioning, aufgerufen von
# .github/workflows/docker-publish.yml; das Ergebnis landet im Image in der Datei
# VERSION (siehe Dockerfile, ARG APP_VERSION) und wird von App\Support\AppVersion
# gelesen. Getestet in tests/Unit/ImageVersionScriptTest.php.
#
#   image-version.sh <ref-typ> <ref-name> <commit-sha>
#
#   Tag v1.2.3          ->  1.2.3+20261223T1030Z      (Tag + Builddatum, UTC)
#   sonst (z. B. main)  ->  0.0.0-ga1b2c3d+20261223T1030Z   (Commit + Builddatum)
#
# BUILD_EPOCH (Sekunden seit 1970, optional) legt den Bauzeitpunkt fest, sonst gilt
# die aktuelle Zeit. Ungültige Eingaben brechen mit einer Meldung ab.
set -eu

TAG_REF_TYPE=tag
TAG_PREFIX=v
UNTAGGED_VERSION=0.0.0
# Wie bei "git describe": "g" vor der Commit-ID, damit die Kennung nie rein numerisch
# ist (Semantic Versioning verbietet dort führende Nullen).
COMMIT_PREFIX=g
SHORT_SHA_LENGTH=7
TIMESTAMP_FORMAT=%Y%m%dT%H%MZ
# Muss zu App\Support\AppVersion::MAX_LENGTH passen.
MAX_LENGTH=64
# Version ohne Build-Kennung (die hängt dieses Skript selbst an).
SEMVER_PATTERN='^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(-[0-9A-Za-z-]+(\.[0-9A-Za-z-]+)*)?$'
SHA_PATTERN='^[0-9a-f]{40}([0-9a-f]{24})?$'
EPOCH_PATTERN='^[0-9]+$'
NEWLINE='
'

fail() {
    echo "FEHLER: $*" >&2
    exit 1
}

# grep prüft zeilenweise; mehrzeilige Werte (etwa ein Tagname mit Zeilenumbruch, der
# zusätzliche Zeilen in GITHUB_OUTPUT schreiben würde) gelten deshalb nie als gültig.
matches() {
    case "$1" in
        *"$NEWLINE"*) return 1 ;;
    esac
    printf '%s' "$1" | grep -Eq "$2"
}

tag_version() {
    version="${1#"$TAG_PREFIX"}"
    matches "$version" "$SEMVER_PATTERN" \
        || fail "Der Tag '$1' ist keine Version der Form ${TAG_PREFIX}1.2.3 bzw. ${TAG_PREFIX}1.2.3-rc.1."
    printf '%s' "$version"
}

commit_version() {
    matches "$1" "$SHA_PATTERN" || fail "Keine gültige Commit-ID: '$1'"
    printf '%s-%s%s' "$UNTAGGED_VERSION" "$COMMIT_PREFIX" "$(printf '%s' "$1" | cut -c "1-$SHORT_SHA_LENGTH")"
}

build_timestamp() {
    epoch="${BUILD_EPOCH:-$(date -u +%s)}"
    matches "$epoch" "$EPOCH_PATTERN" || fail "BUILD_EPOCH ist keine Zahl: '$epoch'"
    date -u -d "@$epoch" "+$TIMESTAMP_FORMAT" 2>/dev/null || fail "BUILD_EPOCH ist kein gültiger Zeitpunkt: '$epoch'"
}

main() {
    [ "$#" -eq 3 ] || fail "Aufruf: $0 <ref-typ> <ref-name> <commit-sha>"

    if [ "$1" = "$TAG_REF_TYPE" ]; then
        base="$(tag_version "$2")"
    else
        base="$(commit_version "$3")"
    fi
    version="$base+$(build_timestamp)"

    [ "${#version}" -le "$MAX_LENGTH" ] || fail "Die Version '$version' ist länger als $MAX_LENGTH Zeichen."
    printf '%s\n' "$version"
}

main "$@"
