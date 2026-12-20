#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
status=0

audit() {
    local label=$1
    shift
    printf '\n--- %s ---\n' "$label"
    if "$@"; then
        printf 'OK - %s\n' "$label"
    else
        printf 'ÉCHEC - %s (code %s)\n' "$label" "$?" >&2
        status=1
    fi
}

audit "Composer production" composer audit --locked --no-dev
audit "Composer avec développement" composer audit --locked
audit "npm" npm audit --package-lock-only --include=dev
audit "Importmap" php tests/audit-importmap.php
exit "$status"
