#!/usr/bin/env bash
set -euo pipefail

revision="${1:?Le SHA du commit est requis}"
app="$(cd "$(dirname "$0")/.." && pwd)"
vhost="$(dirname "$app")"
if [ "$(basename "$app")" != app-sae501-unishare ]; then
  echo "Ce script doit être exécuté dans app-sae501-unishare." >&2
  exit 1
fi

export PATH="$vhost/.phpenv/shims:$PATH"
export APP_ENV=prod APP_DEBUG=0
cd "$app"
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
php bin/console importmap:install
php bin/console cache:clear
php bin/console asset-map:compile

web="$vhost/httpdocs/SAE-501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1"
install -d "$web/assets"
rsync -a --delete "$app/public/assets/" "$web/assets/"
install -m 644 deploy/index.php "$web/index.php"
install -m 644 deploy/.htaccess "$web/.htaccess"
printf '%s\n' "$revision" > "$app/.deployed-sha"
