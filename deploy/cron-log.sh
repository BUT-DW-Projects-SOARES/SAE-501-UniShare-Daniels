#!/usr/bin/env bash
set -euo pipefail
umask 077

unishare_cron_log() {
    local unishare_log_path="$1"
    case "$unishare_log_path" in
        "$APP_DIR/var/push.log"|"$APP_DIR/var/ade-sync.log"|"$APP_DIR/var/token-finalization.log"|"$APP_DIR/var/ride-mails.log") ;;
        *) return 2 ;;
    esac
    if [ -f "$unishare_log_path" ]; then
        chmod 600 -- "$unishare_log_path"
    fi
    if [ -f "$unishare_log_path" ] && [ "$(wc -c < "$unishare_log_path")" -ge 1048576 ]; then
        mv -f -- "$unishare_log_path" "$unishare_log_path.1"
    fi
    exec >> "$unishare_log_path" 2>&1
}
