#!/usr/bin/env bash
set -euo pipefail

project="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd -P)"
fixture="$(mktemp -d "${TMPDIR:-/tmp}/unishare-log-test.XXXXXXXX")"
app="$fixture/app-sae501-unishare"
cleanup() {
    rm -f -- "$app/var/"purge-{accounts,presence}.log{,.1}
    rm -f -- "$app/var/push.log" "$app/var/push.log.1" "$app/var/ade-sync.log" "$app/var/ade-sync.log.1" "$app/var/token-finalization.log" "$app/var/token-finalization.log.1" "$app/var/ride-mails.log" "$app/var/ride-mails.log.1"
    rmdir -- "$app/var" "$app" "$fixture"
}
trap cleanup EXIT
mkdir -p -- "$app/var"
write_log() {
    bash -c 'set -euo pipefail; APP_DIR="$1"; source "$2"; unishare_cron_log "$APP_DIR/var/$3.log"; printf "%s\n" "$4"' _ "$app" "$project/deploy/cron-log.sh" "$1" "$2"
}
# Le verrou de rotation doit être libéré avant la commande qui produit les traces.
bash -c 'APP_DIR="$1"; source "$2"; unishare_cron_log "$APP_DIR/var/push.log"; flock -n -x "$APP_DIR/var" true' _ "$app" "$project/deploy/cron-log.sh"
unsafe="$app/var/purge-accounts.log"
ln -s "$app/var/push.log" "$unsafe"
if write_log purge-accounts refused; then exit 1; fi
unlink "$unsafe"
mkdir "$unsafe.1"
if write_log purge-accounts refused; then exit 1; fi
rmdir "$unsafe.1"
for task in purge-accounts purge-presence push ade-sync token-finalization ride-mails; do
    head -c 1048576 /dev/zero > "$app/var/$task.log"
    write_log "$task" first
    test "$(wc -c < "$app/var/$task.log.1")" -eq 1048576
    grep -Fxq first "$app/var/$task.log"
    head -c 1048576 /dev/zero | tr '\0' b > "$app/var/$task.log"
    write_log "$task" second
    grep -Fxq second "$app/var/$task.log"
    test "$(wc -c < "$app/var/$task.log.1")" -eq 1048576
    test "$(head -c 1 "$app/var/$task.log.1")" = b
    test ! -e "$app/var/$task.log.2"
    case "$(uname -s)" in
        Linux)
            test "$(stat -c '%a' "$app/var/$task.log")" = 600
            test "$(stat -c '%a' "$app/var/$task.log.1")" = 600
            ;;
    esac
done
log="$app/var/purge-presence.log"
head -c 1048576 /dev/zero > "$log"
writers=()
for i in {1..12}; do
    write_log purge-presence "$i" &
    writers+=("$!")
done
for writer in "${writers[@]}"; do wait "$writer"; done
cmp <(head -c 1048576 /dev/zero) "$log.1"
cmp <(printf '%s\n' {1..12}) <(sort -n "$log")
printf 'Journaux : rotation bornée, sauvegarde remplacée et chemins privés vérifiés.\n'
