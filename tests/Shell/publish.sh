#!/usr/bin/env bash
set -euo pipefail

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd -P)"
sandbox="$(mktemp -d)"
trap 'rm -rf -- "$sandbox"' EXIT
export PUBLISH_TEST_DIRECTORY="$sandbox"
export PUBLISH_TEST_LOG="$sandbox/actions.log"
export RSYNC_RSH=fixture-ssh
export PATH="$sandbox/bin:$PATH"

live="$sandbox/vhost/app-sae501-unishare"
shims="$sandbox/vhost/.phpenv/shims"
mkdir -p "$sandbox/bin" "$sandbox/source/deploy" "$live" "$shims"
cp "$root/deploy/publish.sh" "$root/deploy/deploy.sh" "$sandbox/source/deploy/"
printf '%s\n' server-env >"$live/.env.local"
printf '%s\n' server-default >"$live/.env"
printf '%s\n' checkout-default >"$sandbox/source/.env"
printf '%s\n' checkout-override >"$sandbox/source/.env.local"
for env_file in .env.prod .env.prod.local .env.local.php; do
    printf '%s\n' "server-$env_file" >"$live/$env_file"
    printf '%s\n' "checkout-$env_file" >"$sandbox/source/$env_file"
done

cat >"$sandbox/bin/fixture-ssh" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
test "$1" = fixture
bash -ec "$2"
SH

cat >"$sandbox/bin/rsync" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
args=("$@")
source="${args[${#args[@]} - 2]}"
target="${args[${#args[@]} - 1]}"
test "${target%%:*}" = fixture
directory="${target#fixture:}"
has_option() {
    local option
    for option in "${args[@]}"; do
        test "$option" != "$1" || return 0
    done
    return 1
}
case "$source:$directory" in
    .env:*)
        if ! has_option --ignore-existing || [ ! -e "$directory/.env" ]; then
            cp "$source" "$directory/.env"
        fi
        ;;
    ./:*/.unishare-prepare.*/*)
        has_option '/.env*.local'
        has_option '/.env.local.php'
        has_option '/.env.prod'
        printf '%s\n' staging >>"$PUBLISH_TEST_LOG"
        mkdir -p "$directory/deploy"
        cp .env "$directory/.env"
        cp deploy/deploy.sh "$directory/deploy/"
        ;;
    ./:*/app-sae501-unishare/)
        has_option '/.env'
        has_option '/.env*.local'
        has_option '/.env.local.php'
        has_option '/.env.prod'
        test -f "$PUBLISH_TEST_DIRECTORY/migration-done"
        printf '%s\n' publication >>"$PUBLISH_TEST_LOG"
        mkdir -p "$directory/deploy"
        cp "$PUBLISH_TEST_DIRECTORY/live-deploy.sh" "$directory/deploy/deploy.sh"
        ;;
    *)
        printf 'Copie inattendue : %s %s\n' "$source" "$directory" >&2
        exit 1
        ;;
esac
SH

cat >"$shims/composer" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
test "$1" = install
test "$APP_ENV" = prod
test "$(cat .env.local)" = server-env
test "$(cat .env)" = server-default
for env_file in .env.prod .env.prod.local .env.local.php; do
    test "$(cat "$env_file")" = "server-$env_file"
done
if [ "$(uname -s)" = Linux ]; then
    for env_file in .env .env.local .env.prod .env.prod.local .env.local.php; do
        test "$(stat -c '%a' "$env_file")" = 600
    done
fi
printf '%s\n' composer >>"$PUBLISH_TEST_LOG"
SH

cat >"$shims/php" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
case "$*" in
    -m)
        printf '%s\n' curl mbstring openssl bcmath
        ;;
    'bin/console cache:clear --no-warmup --no-interaction')
        printf '%s\n' cache >>"$PUBLISH_TEST_LOG"
        ;;
    'bin/console importmap:install --no-interaction')
        printf '%s\n' importmap >>"$PUBLISH_TEST_LOG"
        ;;
    'bin/console asset-map:compile --no-interaction')
        printf '%s\n' assets >>"$PUBLISH_TEST_LOG"
        test "${PUBLISH_TEST_FAIL:-}" != assets
        ;;
    'bin/console cache:warmup --no-interaction')
        printf '%s\n' warmup >>"$PUBLISH_TEST_LOG"
        ;;
    'deploy/check-runtime.php')
        printf '%s\n' runtime >>"$PUBLISH_TEST_LOG"
        test "${PUBLISH_TEST_FAIL:-}" != runtime
        ;;
    'deploy/check-database.php')
        printf '%s\n' base >>"$PUBLISH_TEST_LOG"
        test "${PUBLISH_TEST_FAIL:-}" != base
        ;;
    'bin/console doctrine:migrations:migrate --no-interaction')
        test ! -e "$PUBLISH_TEST_DIRECTORY/vhost/app-sae501-unishare/deploy/deploy.sh"
        printf '%s\n' migration >>"$PUBLISH_TEST_LOG"
        test "${PUBLISH_TEST_FAIL:-}" != migration
        touch "$PUBLISH_TEST_DIRECTORY/migration-done"
        ;;
    *)
        exit 42
        ;;
esac
SH

cat >"$sandbox/live-deploy.sh" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
test "$1" = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'
test -f "$PUBLISH_TEST_DIRECTORY/migration-done"
printf '%s\n' activation >>"$PUBLISH_TEST_LOG"
SH
chmod +x "$sandbox/bin/fixture-ssh" "$sandbox/bin/rsync" "$shims/composer" "$shims/php"

cd "$sandbox/source"
revision=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa

for failure in assets base migration runtime; do
    : >"$PUBLISH_TEST_LOG"
    if PUBLISH_TEST_FAIL="$failure" bash deploy/publish.sh fixture "$live" "$revision"; then
        printf 'La publication a continué malgré un échec de préparation.\n' >&2
        exit 1
    fi
    expected=(staging composer cache importmap assets)
    if [ "$failure" != assets ]; then expected+=(warmup base); fi
    if [ "$failure" = migration ] || [ "$failure" = runtime ]; then expected+=(migration); fi
    if [ "$failure" = runtime ]; then expected+=(runtime); fi
    test "$(cat "$PUBLISH_TEST_LOG")" = "$(printf '%s\n' "${expected[@]}")"
    test ! -e "$live/deploy/deploy.sh"
    test -z "$(find "$sandbox/vhost" -maxdepth 1 -name '.unishare-prepare.*' -print)"
done

: >"$PUBLISH_TEST_LOG"
bash deploy/publish.sh fixture "$live" "$revision"
test "$(cat "$PUBLISH_TEST_LOG")" = "$(printf '%s\n' staging composer cache importmap assets warmup base migration runtime publication activation)"
test "$(cat "$live/.env.local")" = server-env
test "$(cat "$live/.env")" = server-default
for env_file in .env.prod .env.prod.local .env.local.php; do
    test "$(cat "$live/$env_file")" = "server-$env_file"
done
test -z "$(find "$sandbox/vhost" -maxdepth 1 -name '.unishare-prepare.*' -print)"
printf 'Publication : migration préalable, arrêt sur échec et nettoyage vérifiés.\n'
