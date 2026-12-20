#!/usr/bin/env bash
set -euo pipefail
umask 077

app="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)"
test "$(basename -- "$app")" = app-sae501-unishare
command -v crontab >/dev/null
vhost="$(dirname -- "$app")"
publish_lock="$vhost/.unishare-publish.lock"
[ ! -L "$publish_lock" ] && { [ ! -e "$publish_lock" ] || [ -f "$publish_lock" ]; } || exit 1
# Réutiliser le descripteur transmis par la publication évite de reprendre son propre verrou.
if [ ! /proc/self/fd/9 -ef "$publish_lock" ]; then
    exec 9>>"$publish_lock"
fi
if ! flock -n -x 9; then
    printf 'Une publication ou installation des tâches UniShare est déjà en cours.\n' >&2
    exit 1
fi
activity_lock="$vhost/.unishare-activity.lock"
[ ! -L "$activity_lock" ] && { [ ! -e "$activity_lock" ] || [ -f "$activity_lock" ]; } || exit 1
touch -- "$activity_lock"
chmod 644 "$activity_lock"
touch "$app/var/purge-accounts.log" "$app/var/purge-presence.log" "$app/var/push.log" "$app/var/ade-sync.log" "$app/var/token-finalization.log" "$app/var/ride-mails.log"
chmod 600 "$app/var/purge-accounts.log" "$app/var/purge-presence.log" "$app/var/push.log" "$app/var/ade-sync.log" "$app/var/token-finalization.log" "$app/var/ride-mails.log"
php_bin="$(command -v php)"
before="$(mktemp "$app/var/crontab-before.XXXXXXXX")"
after="$(mktemp "$app/var/crontab-after.XXXXXXXX")"
errors="$(mktemp "$app/var/crontab-errors.XXXXXXXX")"
observed="$(mktemp "$app/var/crontab-observed.XXXXXXXX")"
trap 'rm -f -- "$before" "$after" "$errors" "$observed"' EXIT

read_crontab() {
    if ! LC_ALL=C crontab -l >"$1" 2>"$errors" && ! grep -Fqi 'no crontab for' "$errors"; then
        printf 'Impossible de lire les tâches planifiées existantes.\n' >&2
        return 1
    fi
}
read_crontab "$before"
cp -- "$before" "$app/var/crontab-before-unishare.latest"
# Ne remplacer que les entrées appartenant à UniShare.
awk '!/ # unishare-((accounts|presence)-purge|push-send|ade-sync|token-finalization|ride-mail-send)$/' "$before" >"$after"
activity="PHP_BIN='$php_bin' /bin/bash '$app/deploy/cron-activity.sh'"
accounts="15 3 * * * $activity purge-cron.sh # unishare-accounts-purge"
presence="*/5 * * * * $activity presence-cron.sh # unishare-presence-purge"
push="* * * * * $activity push-cron.sh # unishare-push-send"
ade="*/5 * * * * $activity ade-sync-cron.sh # unishare-ade-sync"
tokens="* * * * * $activity token-finalization-cron.sh # unishare-token-finalization"
ride_mail="* * * * * $activity ride-mail-cron.sh # unishare-ride-mail-send"
printf '%s\n' "$accounts" "$presence" "$push" "$ade" "$tokens" "$ride_mail" >>"$after"
read_crontab "$observed"
if ! cmp -s -- "$before" "$observed"; then
    printf 'La crontab a changé depuis sa lecture. Réessayez.\n' >&2
    exit 1
fi
if ! cmp -s -- "$before" "$after"; then
    if [ -n "${cron_touched_file:-}" ]; then : >"$cron_touched_file"; fi
    crontab "$after"
    read_crontab "$observed"
    cmp -s -- "$after" "$observed"
fi
printf 'Tâches UniShare planifiées, autres tâches conservées.\n'
