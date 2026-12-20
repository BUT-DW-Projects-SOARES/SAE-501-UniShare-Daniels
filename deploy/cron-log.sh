#!/usr/bin/env bash
set -euo pipefail
umask 077

unishare_check_log() {
    local path
    for path in "$1" "$1.1"; do
        if [ -L "$path" ] || { [ -e "$path" ] && [ ! -f "$path" ]; }; then
            printf 'Chemin de journal UniShare invalide.\n' >&2
            return 1
        fi
    done
}

unishare_cron_log() {
    local unishare_log_path="$1"
    case "$unishare_log_path" in
        "$APP_DIR/var/purge-accounts.log"|"$APP_DIR/var/purge-presence.log"|\
        "$APP_DIR/var/push.log"|"$APP_DIR/var/ade-sync.log"|"$APP_DIR/var/token-finalization.log"|"$APP_DIR/var/ride-mails.log") ;;
        *) return 2 ;;
    esac
    # Le répertoire reste stable pendant la rotation. Libérer le verrou avant PHP.
    {
        flock -x 8
        unishare_check_log "$unishare_log_path" || return 1
        if [ -f "$unishare_log_path" ]; then
            chmod 600 -- "$unishare_log_path"
        fi
        if [ -f "$unishare_log_path" ] && [ "$(wc -c < "$unishare_log_path")" -ge 1048576 ]; then
            mv -fT -- "$unishare_log_path" "$unishare_log_path.1"
        fi
        exec >> "$unishare_log_path" 2>&1
    } 8<"$APP_DIR/var"
}
