#!/usr/bin/env bash
set -euo pipefail

app="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)"
vhost="$(dirname -- "$app")"
lock="$vhost/.unishare-activity.lock"
maintenance="$vhost/.unishare-maintenance"
script="${1:?Tâche UniShare requise}"
shift
case "$script" in
    purge-cron.sh|presence-cron.sh|push-cron.sh|ade-sync-cron.sh|token-finalization-cron.sh|ride-mail-cron.sh) ;;
    *) exit 2 ;;
esac

[ ! -L "$lock" ] && [ -f "$lock" ] || exit 1
exec 9<"$lock"
if flock -n -s -E 75 9; then
    if [ ! -e "$maintenance" ] && [ ! -L "$maintenance" ]; then
        exec /bin/bash "$app/deploy/$script" "$@"
    fi
else
    status=$?
    [ "$status" -eq 75 ] || exit "$status"
fi
