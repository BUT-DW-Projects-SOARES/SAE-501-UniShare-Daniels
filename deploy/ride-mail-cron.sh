#!/usr/bin/env bash
set -euo pipefail
umask 077

APP_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$APP_DIR"
export APP_ENV=prod APP_DEBUG=0
source "$APP_DIR/deploy/cron-log.sh"
unishare_cron_log "$APP_DIR/var/ride-mails.log"
exec timeout --kill-after=5s 55s "${PHP_BIN:-php}" bin/console app:ride-mails:send --no-interaction "$@"
