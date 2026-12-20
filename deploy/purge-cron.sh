#!/usr/bin/env bash
set -euo pipefail

APP_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$APP_DIR"
export APP_ENV=prod APP_DEBUG=0
source "$APP_DIR/deploy/cron-log.sh"
unishare_cron_log "$APP_DIR/var/purge-accounts.log"
exec "${PHP_BIN:-php}" bin/console app:purge-comptes-non-valides --no-interaction "$@"
