#!/usr/bin/env bash
set -euo pipefail

if [[ ${APP_ENV-test} != test || -n ${PLAYWRIGHT_TEST_BASE_URL:-} || -n ${BASE_URL:-} ||
      ! ${DATABASE_URL:-} =~ ^mysql://[^/@?#[:space:]]+@(127\.0\.0\.1|localhost|db|mariadb)(:[0-9]+)?/test_unishare_browser$ ]]; then
    echo "Cible refusée. Utiliser une base locale test_unishare_browser sans paramètres et APP_ENV=test." >&2
    exit 1
fi

export APP_DEBUG=1
if [[ ${1:-} == --extended ]]; then
    if [[ -n ${CI:-} || -n ${APP_PUBLIC_URL:-} || $# != 1 ||
          ! $DATABASE_URL =~ @127\.0\.0\.1(:[0-9]+)?/test_unishare_browser$ ]]; then
        echo "Charge réservée à 127.0.0.1 hors CI, sans URL publique." >&2
        exit 1
    fi
    unset HTTP_PROXY HTTPS_PROXY ALL_PROXY http_proxy https_proxy all_proxy NODE_USE_ENV_PROXY
    export NO_PROXY=127.0.0.1,localhost,::1 no_proxy=127.0.0.1,localhost,::1
    export APP_DEBUG=0
fi

php -r 'if (!@stream_socket_server("tcp://127.0.0.1:8137")) {fwrite(STDERR, "Port 8137 indisponible."); exit(1);}'

export APP_ENV=test MAILER_DSN=null://null
BROWSER_ID=$(php -r 'echo bin2hex(random_bytes(8));')
export BROWSER_ID
export DATABASE_URL="${DATABASE_URL}_${BROWSER_ID}?serverVersion=10.11.2-MariaDB&charset=utf8mb4"
export APP_PUBLIC_URL=http://127.0.0.1:8137
root=$PWD
app=$(mktemp -d)
load_pid=
cleanup() {
    trap '' INT TERM
    if [[ -n $load_pid ]]; then
        kill -TERM "$load_pid" 2>/dev/null || true
        wait "$load_pid" || true
    fi
    cd "$app"
    local status=0
    if [[ -f started ]]; then symfony server:stop >/dev/null || status=1; fi
    if [[ -f created ]]; then php database.php drop || status=1; fi
    cd "$root"
    rm -rf -- "$app"
    if (( status )); then exit 1; fi
}
trap cleanup EXIT
trap 'exit 130' INT TERM

# Le serveur de développement et ses caches restent indépendants.
cp -R .env assets bin composer.json composer.lock config importmap.php migrations src templates vendor "$app/"
mkdir -p "$app/public" "$app/config/packages/test"
cp public/index.php public/push-* "$app/public/"
cp tests/Browser/session.php "$app/config/packages/test/"
cp tests/Browser/database.php "$app/"
cd "$app"
php database.php create
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console app:seed-users --no-interaction
if [[ ${1:-} == --extended ]]; then
    cp -R "$root/tests/Browser/Load" .
else
    php database.php histories
fi
# Servir les ressources en statique évite de saturer PHP CGI en CI.
php bin/console asset-map:compile --no-interaction
cp "$root/tests/Browser/instance.php" public/instance.php
touch started
symfony server:start --no-workers --no-tls --listen-ip=127.0.0.1 --port=8137 -d
[[ $(curl --noproxy '*' -fsS --max-time 5 "$APP_PUBLIC_URL/instance.php") == "$BROWSER_ID" ]]
if [[ ${1:-} == --extended ]]; then
    node Load/run.mjs &
    load_pid=$!
    status=0
    wait "$load_pid" || status=$?
    load_pid=
    exit "$status"
fi
cd "$root"
export BROWSER_LOAD=0
if [[ ${1:-} == --load ]]; then
    export BROWSER_LOAD=1
    set -- --project=chromium
fi
node_modules/.bin/playwright test --config tests/Browser/playwright.config.mjs "$@"
