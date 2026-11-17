#!/usr/bin/env bash
set -euo pipefail
umask 077

app="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)"
test "$(basename -- "$app")" = app-sae501-unishare
command -v crontab >/dev/null
touch "$app/var/push.log" "$app/var/ade-sync.log"
chmod 600 "$app/var/push.log" "$app/var/ade-sync.log"
php_bin="$(command -v php)"
before="$(mktemp "$app/var/crontab-before.XXXXXXXX")"
after="$(mktemp "$app/var/crontab-after.XXXXXXXX")"
errors="$(mktemp "$app/var/crontab-errors.XXXXXXXX")"
trap 'rm -f -- "$before" "$after" "$errors"' EXIT

if ! LC_ALL=C crontab -l >"$before" 2>"$errors"; then
    if grep -Fqi 'no crontab for' "$errors"; then
        : >"$before"
    else
        printf 'Impossible de lire les tâches planifiées existantes.\n' >&2
        exit 1
    fi
fi
cp -- "$before" "$app/var/crontab-before-unishare.latest"
# Ne remplacer que les entrées appartenant à UniShare.
awk '!/ # unishare-((accounts|presence)-purge|push-send|ade-sync)$/' "$before" >"$after"
accounts="15 3 * * * PHP_BIN='$php_bin' /bin/bash '$app/deploy/purge-cron.sh' >> '$app/var/purge-accounts.log' 2>&1 # unishare-accounts-purge"
presence="*/5 * * * * PHP_BIN='$php_bin' /bin/bash '$app/deploy/presence-cron.sh' >> '$app/var/purge-presence.log' 2>&1 # unishare-presence-purge"
push="* * * * * PHP_BIN='$php_bin' /bin/bash '$app/deploy/push-cron.sh' >> '$app/var/push.log' 2>&1 # unishare-push-send"
ade="*/30 * * * * PHP_BIN='$php_bin' /bin/bash '$app/deploy/ade-sync-cron.sh' >> '$app/var/ade-sync.log' 2>&1 # unishare-ade-sync"
printf '%s\n%s\n%s\n%s\n' "$accounts" "$presence" "$push" "$ade" >>"$after"
crontab "$after"
LC_ALL=C crontab -l >"$after"
grep -Fxq -- "$accounts" "$after"
grep -Fxq -- "$presence" "$after"
grep -Fxq -- "$push" "$after"
grep -Fxq -- "$ade" "$after"
printf 'Tâches UniShare planifiées, autres tâches conservées.\n'
