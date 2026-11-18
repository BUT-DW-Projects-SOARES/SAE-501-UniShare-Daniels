#!/usr/bin/env bash
set -euo pipefail

project="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd -P)"
fixture="$(mktemp -d "${TMPDIR:-/tmp}/unishare-cron-test.XXXXXXXX")"
app="$fixture/app-sae501-unishare"
cleanup() {
    rm -f -- "$app/deploy/cron-activity.sh" "$fixture/.unishare-activity.lock" "$fixture/.unishare-maintenance"
    rm -f -- "$fixture/.unishare-publish.lock" "$fixture/foreign.lock"
    rm -f -- "$fixture/bin/crontab" "$fixture/bin/php" "$fixture/state" "$fixture/expected" "$app/deploy/install-cron.sh" "$app/deploy/cron-log.sh" "$app/deploy/token-finalization-cron.sh" "$app/deploy/ride-mail-cron.sh" "$app/var/crontab-before-unishare.latest" "$app/var/push.log" "$app/var/ade-sync.log" "$app/var/token-finalization.log" "$app/var/ride-mails.log"
    rmdir -- "$app/deploy" "$app/var" "$app" "$fixture/bin" "$fixture"
}
trap cleanup EXIT
mkdir -p -- "$fixture/bin" "$app/deploy" "$app/var"
cp -- "$project/deploy/install-cron.sh" "$project/deploy/cron-log.sh" "$project/deploy/cron-activity.sh" \
    "$project/deploy/token-finalization-cron.sh" "$project/deploy/ride-mail-cron.sh" "$app/deploy/"
cat >"$fixture/bin/crontab" <<'SH'
#!/usr/bin/env bash
set -eu
if [ "${CRON_DENY:-0}" = 1 ]; then
    printf 'permission denied\n' >&2
    exit 2
fi
if [ "$1" = -l ]; then
    if [ ! -f "$CRON_STATE" ]; then
        printf 'no crontab for fixture\n' >&2
        exit 1
    fi
    cat -- "$CRON_STATE"
else
    cp -- "$1" "$CRON_STATE"
fi
SH
cat >"$fixture/bin/php" <<'SH'
#!/usr/bin/env bash
set -eu
test "$APP_ENV" = prod
test "$APP_DEBUG" = 0
case "$*" in
    'bin/console app:finalize-account-tokens --no-interaction') printf 'Commande de reprise exécutée.\n' ;;
    'bin/console app:ride-mails:send --no-interaction') printf 'Relance des courriels exécutée.\n' ;;
    *) exit 1 ;;
esac
SH
chmod +x "$fixture/bin/crontab" "$fixture/bin/php"
export PATH="$fixture/bin:$PATH" CRON_STATE="$fixture/state"
printf '0 4 * * * /usr/local/bin/other-project-task\n' >"$CRON_STATE"
touch "$fixture/foreign.lock"
ln -s "$fixture/foreign.lock" "$fixture/.unishare-publish.lock"
if bash "$app/deploy/install-cron.sh"; then
    printf 'Le verrou de publication ne peut pas être un lien symbolique.\n' >&2
    exit 1
fi
rm -- "$fixture/.unishare-publish.lock"
ln -s "$fixture/foreign.lock" "$fixture/.unishare-activity.lock"
if bash "$app/deploy/install-cron.sh" ||
    bash "$app/deploy/cron-activity.sh" ride-mail-cron.sh; then
    printf 'Le verrou d’activité ne peut pas être un lien symbolique.\n' >&2
    exit 1
fi
test "$(cat "$CRON_STATE")" = '0 4 * * * /usr/local/bin/other-project-task'
rm -- "$fixture/.unishare-activity.lock"
exec 8>>"$fixture/.unishare-publish.lock"
flock -x 8
if bash "$app/deploy/install-cron.sh"; then
    printf 'Une installation autonome ne doit pas intervenir pendant la publication.\n' >&2
    exit 1
fi
test "$(cat "$CRON_STATE")" = '0 4 * * * /usr/local/bin/other-project-task'
flock -u 8
exec 8>&-

bash "$app/deploy/install-cron.sh"
cp -- "$CRON_STATE" "$fixture/expected"
exec 9>>"$fixture/.unishare-publish.lock"
flock -x 9
bash "$app/deploy/install-cron.sh"
flock -u 9
exec 9>&-
cmp -- "$CRON_STATE" "$fixture/expected"
test "$(grep -Fc 'other-project-task' "$CRON_STATE")" = 1
test "$(grep -Fc '# unishare-accounts-purge' "$CRON_STATE")" = 1
test "$(grep -Fc '# unishare-presence-purge' "$CRON_STATE")" = 1
test "$(grep -Fc '# unishare-push-send' "$CRON_STATE")" = 1
test "$(grep -Fc '# unishare-ade-sync' "$CRON_STATE")" = 1
test "$(grep -Fc '# unishare-token-finalization' "$CRON_STATE")" = 1
entry="$(grep -F '# unishare-token-finalization' "$CRON_STATE")"
case "$entry" in
    '* * * * * '*) ;;
    *) exit 1 ;;
esac
bash -c "$(cut -d ' ' -f6- <<< "$entry")"
grep -Fxq 'Commande de reprise exécutée.' "$app/var/token-finalization.log"
test "$(grep -Fc '# unishare-ride-mail-send' "$CRON_STATE")" = 1
entry="$(grep -F '# unishare-ride-mail-send' "$CRON_STATE")"
case "$entry" in
    '* * * * * '*) ;;
    *) exit 1 ;;
esac
bash -c "$(cut -d ' ' -f6- <<< "$entry")"
grep -Fxq 'Relance des courriels exécutée.' "$app/var/ride-mails.log"
truncate -s 0 "$app/var/ride-mails.log"
touch "$fixture/.unishare-maintenance"
bash -c "$(cut -d ' ' -f6- <<< "$entry")"
test ! -s "$app/var/ride-mails.log"
rm -- "$fixture/.unishare-maintenance"
exec 8<"$fixture/.unishare-activity.lock"
flock -x 8
bash -c "$(cut -d ' ' -f6- <<< "$entry")"
test ! -s "$app/var/ride-mails.log"
flock -u 8
grep -F '# unishare-ade-sync' "$CRON_STATE" | grep -Fq '*/5 * * * *'
if CRON_DENY=1 bash "$app/deploy/install-cron.sh"; then
    printf 'Une lecture refusée ne doit jamais remplacer les tâches.\n' >&2
    exit 1
fi
cmp -- "$CRON_STATE" "$fixture/expected"
rm -- "$CRON_STATE"
bash "$app/deploy/install-cron.sh"
test "$(wc -l < "$CRON_STATE")" = 6
printf 'Planification : conservation, idempotence, refus et premier lancement vérifiés.\n'
