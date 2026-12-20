#!/usr/bin/env bash
set -euo pipefail

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd -P)"
sandbox="$(mktemp -d)"
trap 'rm -rf -- "$sandbox"' EXIT
export PUBLISH_TEST_DIRECTORY="$sandbox"
export PUBLISH_TEST_LOG="$sandbox/actions.log"
export PUBLISH_TEST_RSYNC="$(command -v rsync)"
export PUBLISH_TEST_MV="$(command -v mv)"
export RSYNC_RSH=fixture-ssh

live="$sandbox/vhost/app-sae501-unishare"
web="$sandbox/vhost/httpdocs/SAE-501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1"
shims="$sandbox/vhost/.phpenv/shims"
mkdir -p "$sandbox/source/deploy" "$sandbox/source/public" "$shims"
export PATH="$shims:$PATH"
cp "$root/deploy/publish.sh" "$root/deploy/deploy.sh" "$root/deploy/install-cron.sh" "$root/deploy/index.php" \
    "$root/deploy/cron-activity.sh" "$root/deploy/cron-log.sh" \
    "$sandbox/source/deploy/"
printf '%s\n' new-code >"$sandbox/source/code.txt"
printf '%s\n' new-public >"$sandbox/source/public/new.txt"
printf '%s\n' checkout-default >"$sandbox/source/.env"
printf '%s\n' checkout-secret >"$sandbox/source/.env.local"
printf '%s\n' new-htaccess >"$sandbox/source/deploy/.htaccess"

cat >"$shims/fixture-ssh" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
test "$1" = fixture
if [[ "$2" = *' --publish '* ]]; then
    case "${PUBLISH_TEST_FAIL:-}" in
        ssh)
            bash -ec "exec $2" >"$PUBLISH_TEST_DIRECTORY/remote-output" 2>&1 &
            for attempt in {1..100}; do
                if [ -f "$PUBLISH_TEST_DIRECTORY/copy-started" ]; then break; fi
                /bin/sleep 0.05
            done
            exit 255
            ;;
        orphan)
            exit 255
            ;;
        pipe)
            bash -ec "exec $2" 2>&1 | (
                while IFS= read -r line; do
                    if [[ "$line" = *'Début de la copie active'* ]]; then
                        touch "$PUBLISH_TEST_DIRECTORY/reader-closed"
                        break
                    fi
                done
            )
            exit
            ;;
        signal)
            bash -ec "exec $2" &
            remote_pid="$!"
            printf '%s\n' "$remote_pid" >"$PUBLISH_TEST_DIRECTORY/remote-pid"
            wait "$remote_pid"
            exit
            ;;
    esac
fi
exec bash -ec "$2"
SH

chmod 777 "$sandbox/source" "$sandbox/source/public" "$sandbox/source/deploy/deploy.sh"
chmod 666 "$sandbox/source/code.txt" "$sandbox/source/public/new.txt"
touch "$sandbox/source/private" "$sandbox/source/same"
chmod 600 "$sandbox/source/private"
chmod 666 "$sandbox/source/same"
cat >"$shims/rsync" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
args=("$@")
target="${args[${#args[@]} - 1]}"
source="${args[${#args[@]} - 2]}"
active="$PUBLISH_TEST_DIRECTORY/vhost/app-sae501-unishare/"
case "$source:$target" in
    ./:fixture:*/.unishare-prepare.*/*)
        args[${#args[@]} - 1]="${target#fixture:}"
        printf '%s\n' staging >>"$PUBLISH_TEST_LOG"
        ;;
    "$active":*/.unishare-rollback.*/app/)
        if [ "${PUBLISH_TEST_FAIL:-}" = snapshot ] && [ "$1" = -acn ]; then
            printf '%s\n' 'La copie de sauvegarde ne correspond pas.'
            exit 0
        fi
        ;;
    */.unishare-prepare.*/app/:"$active")
        test "$(stat -c %a "$source")" = 755
        test "$(stat -c %a "$source/code.txt")" = 644
        test -f "$PUBLISH_TEST_DIRECTORY/migration-done"
        test -f "$PUBLISH_TEST_DIRECTORY/vhost/.unishare-maintenance"
        if flock -n -s "$PUBLISH_TEST_DIRECTORY/vhost/.unishare-activity.lock" true; then exit 41; fi
        grep -Fq '# Publication UniShare : ' "$PUBLISH_TEST_DIRECTORY/crontab"
        printf '%s\n' publication >>"$PUBLISH_TEST_LOG"
        case "${PUBLISH_TEST_FAIL:-}" in
            copy|rollback|signal|pipe)
                cp "$source/code.txt" "$active/code.txt"
                rm -- "$active/retired.txt"
                printf 'partiel\n' >"$active/partial.txt"
                if [ "${PUBLISH_TEST_FAIL:-}" = signal ]; then
                    kill -TERM "$(cat "$PUBLISH_TEST_DIRECTORY/remote-pid")"
                elif [ "${PUBLISH_TEST_FAIL:-}" = pipe ]; then
                    while [ ! -f "$PUBLISH_TEST_DIRECTORY/reader-closed" ]; do /bin/sleep 0.05; done
                    /bin/sleep 0.05
                fi
                exit 23
                ;;
            ssh)
                touch "$PUBLISH_TEST_DIRECTORY/copy-started"
                while [ ! -f "$PUBLISH_TEST_DIRECTORY/copy-resume" ]; do /bin/sleep 0.05; done
                ;;
        esac
        ;;
    */.unishare-rollback.*/app/:"$active")
        test "${PUBLISH_TEST_FAIL:-}" != rollback
        ;;
esac
exec "$PUBLISH_TEST_RSYNC" "${args[@]}"
SH

cat >"$shims/composer" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
test "$1" = install
test "$APP_ENV" = prod
test "$(cat .env.local)" = server-env
if [ "${PUBLISH_TEST_FRESH:-}" = yes ]; then
    test "$(cat .env)" = checkout-default
else
    test "$(cat .env)" = server-default
fi
for env_file in .env.prod .env.prod.local .env.local.php; do
    test "$(cat "$env_file")" = "server-$env_file"
done
if [[ "$PWD" = */.unishare-prepare.*/app ]]; then
    test ! -e .env.unmanaged
    for env_file in .env .env.local .env.prod .env.prod.local .env.local.php; do
        test "$(stat -c '%a' "$env_file")" = 600
    done
    printf '%s\n' composer >>"$PUBLISH_TEST_LOG"
else
    test "$(cat .env.unmanaged)" = server-extra
    printf '%s\n' activation >>"$PUBLISH_TEST_LOG"
fi
mkdir -p vendor
printf '%s\n' new-vendor >vendor/vendor.txt
SH

cat >"$shims/php" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
stage=no
[[ "$PWD" != */.unishare-prepare.*/app ]] || stage=yes
case "$*" in
    -m)
        printf '%s\n' curl mbstring openssl bcmath
        ;;
    'bin/console cache:clear --no-warmup --no-interaction')
        if [ "$stage" = yes ]; then printf '%s\n' cache >>"$PUBLISH_TEST_LOG"; fi
        mkdir -p var/cache/prod
        printf '%s\n' new-cache >var/cache/prod/data
        ;;
    'bin/console importmap:install --no-interaction')
        if [ "$stage" = yes ]; then printf '%s\n' importmap >>"$PUBLISH_TEST_LOG"; fi
        mkdir -p assets/vendor
        printf '%s\n' new-importmap >assets/vendor/library.txt
        ;;
    'bin/console asset-map:compile --no-interaction')
        if [ "$stage" = yes ]; then
            printf '%s\n' assets >>"$PUBLISH_TEST_LOG"
            test "${PUBLISH_TEST_FAIL:-}" != assets
            touch generated.txt
            chmod 666 generated.txt
        fi
        mkdir -p public/assets/styles
        rm -f -- public/assets/old.css
        printf '%s\n' new-compiled >public/assets/styles/style-new.css
        chmod 666 public/assets/styles/style-new.css
        ;;
    'bin/console cache:warmup --no-interaction')
        if [ "$stage" = yes ]; then printf '%s\n' warmup >>"$PUBLISH_TEST_LOG"; fi
        ;;
    'deploy/check-runtime.php')
        if [ "$stage" = yes ]; then
            printf '%s\n' runtime >>"$PUBLISH_TEST_LOG"
            test "${PUBLISH_TEST_FAIL:-}" != runtime
        fi
        ;;
    'deploy/check-database.php')
        if [ "$stage" = yes ]; then
            printf '%s\n' base >>"$PUBLISH_TEST_LOG"
            test "${PUBLISH_TEST_FAIL:-}" != base
        fi
        ;;
    'bin/console doctrine:migrations:migrate --no-interaction')
        if [ "$stage" = yes ]; then
            test "$(cat "$PUBLISH_TEST_DIRECTORY/vhost/app-sae501-unishare/.deployed-sha")" = old-sha
            printf '%s\n' migration >>"$PUBLISH_TEST_LOG"
            test "${PUBLISH_TEST_FAIL:-}" != migration
            touch "$PUBLISH_TEST_DIRECTORY/migration-done"
        else
            test -f "$PUBLISH_TEST_DIRECTORY/migration-done"
        fi
        ;;
    'bin/console app:push:keys --no-interaction')
        test "$(cat var/push/vapid.json)" = old-vapid
        # Représente une écriture d’état pendant la publication.
        printf '%s\n' new-outcome >var/token-outcomes/new-state
        ;;
    'bin/console app:seed-users --no-interaction')
        ;;
    *)
        exit 42
        ;;
esac
SH

cat >"$shims/curl" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
headers='' output='' url=''
while [ "$#" -gt 0 ]; do
    case "$1" in
        -D) headers="$2"; shift ;;
        -o) output="$2"; shift ;;
        https://*) url="$1" ;;
    esac
    shift
done
web="$PUBLISH_TEST_DIRECTORY/vhost/httpdocs/SAE-501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1"
if [[ "$url" = *unishare_pause=* ]]; then
    grep -Fq '[R=503,L]' "$web/.htaccess"
    if [ "${PUBLISH_TEST_FAIL:-}" = maintenance ]; then printf '200'; else printf '503'; fi
    exit
fi
test "${PUBLISH_TEST_FAIL:-}" != http
probe="${url##*unishare_probe=}"
[[ "$probe" =~ ^[0-9a-f]{40}-[a-zA-Z0-9]{8}$ ]]
if [ -n "$headers" ]; then
    grep -Fq "unishare_probe=$probe" "$web/.htaccess"
    grep -Fq "$probe" "$web/index.php"
    if [ "${PUBLISH_TEST_FAIL:-}" = stale ]; then probe=ancienne-version; fi
    printf '%s\r\n' 'HTTP/2 200' "x-unishare-publication: $probe" >"$headers"
    printf '%s\n' '<link href="/site/assets/styles/style-new.css"> Points de rendez-vous, export iCal ADE'
else
    if [ "${PUBLISH_TEST_FAIL:-}" = stylesheet ]; then
        printf '%s\n' old-compiled >"$output"
    else
        printf '%s\n' new-compiled >"$output"
    fi
fi
SH

cat >"$shims/sleep" <<'SH'
#!/usr/bin/env bash
exit 0
SH

cat >"$shims/crontab" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
active="$PUBLISH_TEST_DIRECTORY/crontab"
if [ "$1" = -l ]; then
    cat "$active"
    exit
fi
cp -- "$1" "$active"
if [ "${PUBLISH_TEST_FAIL:-}" = cron ] &&
    grep -Fq '/bin/bash' "$active" &&
    [ ! -e "$PUBLISH_TEST_DIRECTORY/cron-failed" ]; then
    printf '%s\n' '* * * * * /bin/new-external' >>"$active"
    touch "$PUBLISH_TEST_DIRECTORY/cron-failed"
    exit 1
fi
SH

cat >"$shims/mv" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
"$PUBLISH_TEST_MV" "$@"
if [ "${PUBLISH_TEST_FAIL:-}" = marker ] && [[ "${!#}" = */app-sae501-unishare/.deployed-sha ]]; then
    exit 73
fi
SH

chmod +x "$shims/"*
revision=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
cd "$sandbox/source"

reset_active() {
    rm -rf -- "$live" "$web"
    rm -f -- "$sandbox/migration-done" "$sandbox/cron-failed" "$sandbox/vhost/.unishare-maintenance"
    : >"$PUBLISH_TEST_LOG"
    mkdir -p "$live/deploy" "$live/vendor" "$live/public/assets" "$live/assets/vendor" "$live/var/cache/prod" \
        "$live/var/push" "$live/var/token-outcomes" "$web/.well-known" "$web/assets"
    printf '%s\n' old-code >"$live/code.txt"
    printf '%s\n' old-retired >"$live/retired.txt"
    printf '%s\n' old-vendor >"$live/vendor/vendor.txt"
    printf '%s\n' old-importmap >"$live/assets/vendor/library.txt"
    printf '%s\n' old-assets >"$live/public/assets/old.css"
    printf '%s\n' old-cache >"$live/var/cache/prod/data"
    printf '%s\n' old-vapid >"$live/var/push/vapid.json"
    printf '%s\n' old-outcome >"$live/var/token-outcomes/old-state"
    printf '%s\n' old-sha >"$live/.deployed-sha"
    printf '%s\n' old-deploy-script >"$live/deploy/deploy.sh"
    printf '#!/usr/bin/env bash\nprintf "ancien code exécuté\\n" >&2\nexit 99\n' >"$live/deploy.sh"
    printf '%s\n' server-env >"$live/.env.local"
    printf '%s\n' server-default >"$live/.env"
    printf '%s\n' server-extra >"$live/.env.unmanaged"
    for env_file in .env.prod .env.prod.local .env.local.php; do
        printf '%s\n' "server-$env_file" >"$live/$env_file"
        printf '%s\n' "checkout-$env_file" >"$sandbox/source/$env_file"
    done
    printf '%s\n' old-docroot >"$web/index.php"
    printf '%s\n' old-htaccess >"$web/.htaccess"
    printf '%s\n' old-docroot-assets >"$web/assets/old.css"
    printf '%s\n' user-config >"$web/.user.ini"
    printf '%s\n' lets-encrypt >"$web/.well-known/proof"
    printf '%s\n' 'MAILTO=""' '* * * * * /bin/other' '* * * * * /bin/previous-mail # unishare-ride-mail-send' \
        '* * * * * /bin/previous-push # unishare-push-send' >"$sandbox/crontab-original"
    touch "$live/same"
    chmod 666 "$live/same"
    chmod 777 "$live" "$web"
    cp "$sandbox/crontab-original" "$sandbox/crontab"
}

assert_state_kept() {
    test "$(cat "$live/.env.local")" = server-env
    test "$(cat "$live/.env")" = server-default
    test "$(cat "$live/.env.unmanaged")" = server-extra
    for env_file in .env.prod .env.prod.local .env.local.php; do
        test "$(cat "$live/$env_file")" = "server-$env_file"
    done
    test "$(cat "$live/var/push/vapid.json")" = old-vapid
    test "$(cat "$live/var/token-outcomes/old-state")" = old-outcome
    test "$(cat "$web/.user.ini")" = user-config
    test "$(cat "$web/.well-known/proof")" = lets-encrypt
}

assert_old_release() {
    test "$(stat -c %a "$live/same")" = 666
    test "$(stat -c %a "$live")" = 777
    test "$(stat -c %a "$web")" = 777
    test "$(cat "$live/code.txt")" = old-code
    test "$(cat "$live/retired.txt")" = old-retired
    test "$(cat "$live/vendor/vendor.txt")" = old-vendor
    test "$(cat "$live/assets/vendor/library.txt")" = old-importmap
    test "$(cat "$live/public/assets/old.css")" = old-assets
    test "$(cat "$live/var/cache/prod/data")" = old-cache
    test "$(cat "$live/.deployed-sha")" = old-sha
    test "$(cat "$live/deploy/deploy.sh")" = old-deploy-script
    grep -Fq 'exit 99' "$live/deploy.sh"
    test "$(cat "$web/index.php")" = old-docroot
    test "$(cat "$web/.htaccess")" = old-htaccess
    test "$(cat "$web/assets/old.css")" = old-docroot-assets
    test ! -e "$live/partial.txt"
    test ! -e "$web/new.txt"
    assert_state_kept
}

assert_clean() {
    test ! -e "$sandbox/vhost/.unishare-maintenance" &&
    test -z "$(find "$sandbox/vhost" -maxdepth 1 \( -name '.unishare-prepare.*' -o -name '.unishare-rollback.*' \) -print)"
}

for failure in snapshot assets base migration runtime maintenance; do
    reset_active
    if PUBLISH_TEST_FAIL="$failure" bash deploy/publish.sh fixture "$live" "$revision"; then
        printf 'La publication a continué malgré un échec de préparation.\n' >&2
        exit 1
    fi
    expected=(staging)
    if [ "$failure" != snapshot ]; then expected+=(composer cache importmap assets); fi
    if [ "$failure" != snapshot ] && [ "$failure" != assets ]; then expected+=(warmup base); fi
    if [ "$failure" = migration ] || [ "$failure" = runtime ] || [ "$failure" = maintenance ]; then expected+=(migration); fi
    if [ "$failure" = runtime ] || [ "$failure" = maintenance ]; then expected+=(runtime); fi
    test "$(cat "$PUBLISH_TEST_LOG")" = "$(printf '%s\n' "${expected[@]}")"
    assert_old_release
    cmp -s "$sandbox/crontab-original" "$sandbox/crontab"
    assert_clean
done

for failure in copy http stale stylesheet cron marker signal pipe; do
    reset_active
    exit_status=0
    PUBLISH_TEST_FAIL="$failure" bash deploy/publish.sh fixture "$live" "$revision" || exit_status=$?
    if [ "$exit_status" = 0 ]; then
        printf 'La publication a continué malgré un échec de la phase active.\n' >&2
        exit 1
    fi
    test -e "$sandbox/migration-done"
    grep -Fq 'Version précédente restaurée' "$live/deploy.log"
    case "$failure" in
        signal) test "$exit_status" = 143 ;;
        copy|pipe) test "$exit_status" = 23 ;;
        *) test "$(cat "$live/var/token-outcomes/new-state")" = new-outcome ;;
    esac
    assert_old_release
    if [ "$failure" = cron ]; then
        grep -Fxq '* * * * * /bin/new-external' "$sandbox/crontab"
        grep -Fxq '* * * * * /bin/previous-mail # unishare-ride-mail-send' "$sandbox/crontab"
        grep -Fxq '* * * * * /bin/previous-push # unishare-push-send' "$sandbox/crontab"
        test "$(wc -l <"$sandbox/crontab")" -eq 5
    else
        cmp -s "$sandbox/crontab-original" "$sandbox/crontab"
    fi
    assert_clean
done

reset_active
exit_status=0
PUBLISH_TEST_FAIL=rollback bash deploy/publish.sh fixture "$live" "$revision" || exit_status=$?
test "$exit_status" = 2
grep -Fq 'Restauration incomplète' "$live/deploy.log"
backup="$(find "$sandbox/vhost" -maxdepth 1 -type d -name '.unishare-rollback.*')"
test -n "$backup"
test "$(stat -c '%a' "$backup")" = 700
test -f "$sandbox/vhost/.unishare-maintenance"
grep -Fq '[R=503,L]' "$web/.htaccess"
test "$(cat "$backup/app/code.txt")" = old-code
test ! -e "$backup/app/.env.local"
test ! -e "$backup/app/var"
if bash deploy/publish.sh fixture "$live" "$revision"; then
    printf 'Une sauvegarde non résolue ne bloque pas la publication suivante.\n' >&2
    exit 1
fi
test -d "$backup"
rm -rf -- "$backup"

reset_active
exit_status=0
PUBLISH_TEST_FAIL=orphan bash deploy/publish.sh fixture "$live" "$revision" || exit_status=$?
test "$exit_status" = 255
assert_clean
assert_old_release

reset_active
exit_status=0
PUBLISH_TEST_FAIL=ssh bash deploy/publish.sh fixture "$live" "$revision" || exit_status=$?
test "$exit_status" = 255
for attempt in {1..100}; do
    if [ -f "$sandbox/copy-started" ]; then break; fi
    /bin/sleep 0.05
done
test -f "$sandbox/copy-started"
preparation="$(find "$sandbox/vhost" -maxdepth 1 -name '.unishare-prepare.*' -print)"
test -n "$preparation"
if bash deploy/publish.sh fixture "$live" "$revision"; then
    printf 'Une publication concurrente a pu continuer malgré le verrou.\n' >&2
    exit 1
fi
test -d "$preparation"
touch "$sandbox/copy-resume"
for attempt in {1..100}; do
    if grep -Fq "Déploiement vérifié ($revision)" "$live/deploy.log" &&
        assert_clean; then break; fi
    /bin/sleep 0.05
done
assert_clean
test "$(cat "$live/.deployed-sha")" = "$revision"

reset_active
bash deploy/publish.sh fixture "$live" "$revision"
test "$(cat "$PUBLISH_TEST_LOG")" = "$(printf '%s\n' staging composer cache importmap assets warmup base migration runtime publication activation)"
test "$(cat "$live/.deployed-sha")" = "$revision"
for path in "$live" "$web" "$live/public" "$live/deploy/deploy.sh"; do
    test "$(stat -c %a "$path")" = 755
done
for path in "$live/generated.txt" "$web/assets/styles/style-new.css" "$live/code.txt" "$live/same" "$web/new.txt"; do
    test "$(stat -c %a "$path")" = 644
done
test "$(stat -c %a "$live/private")" = 600
test "$(cat "$live/code.txt")" = new-code
test "$(cat "$web/new.txt")" = new-public
test "$(cat "$web/.htaccess")" = new-htaccess
test ! -e "$web/assets/old.css"
test ! -e "$live/retired.txt"
assert_state_kept
assert_clean

reset_active
rm -- "$live/.env"
if PUBLISH_TEST_FRESH=yes PUBLISH_TEST_FAIL=http bash deploy/publish.sh fixture "$live" "$revision"; then
    exit 1
fi
test ! -e "$live/.env"
test -z "$(find "$live" -maxdepth 1 -name '.deployment-env.*' -print)"
assert_clean

reset_active
rm -- "$live/.env"
PUBLISH_TEST_FRESH=yes bash deploy/publish.sh fixture "$live" "$revision"
test "$(cat "$live/.env")" = checkout-default
test -z "$(find "$live" -maxdepth 1 -name '.deployment-env.*' -print)"
if bash "$live/deploy.sh" "$revision" "$revision-abcdefgh"; then exit 1; fi
assert_clean

reset_active
exec 7<"$sandbox/vhost/.unishare-activity.lock"
flock -s 7
(
    exec 7<&-
    PUBLISH_TEST_FAIL=http bash deploy/publish.sh fixture "$live" "$revision"
) &
publication_pid="$!"
for attempt in {1..100}; do
    if [ -f "$sandbox/vhost/.unishare-maintenance" ]; then break; fi
    /bin/sleep 0.05
done
test -f "$sandbox/vhost/.unishare-maintenance"
printf '%s\n' last-web-cache-write >"$live/var/cache/prod/data"
flock -u 7
exec 7<&-
if wait "$publication_pid"; then exit 1; fi
test "$(cat "$live/var/cache/prod/data")" = last-web-cache-write
assert_clean
printf 'Publication : vérification préventive, restauration et nettoyage vérifiés.\n'
