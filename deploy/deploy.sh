#!/usr/bin/env bash
set -Eeuo pipefail

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
if [ "${1:-}" = --prepare ]; then
    umask 077
    live_app="${2:?Le répertoire actif est requis}"
    vhost="$(cd "$(dirname "$live_app")" && pwd -P)"
    prepared="$(dirname "$script_dir")"
    if [[ "$(basename "$live_app")" != app-sae501-unishare ||
        ! "$prepared" =~ ^"$vhost"/\.unishare-prepare\.[a-zA-Z0-9]{8}/app$ ]]; then
        echo "Répertoire de préparation UniShare invalide." >&2
        exit 1
    fi
    export PATH="$vhost/.phpenv/shims:/usr/local/bin:/usr/bin:/bin"
    export APP_ENV=prod APP_DEBUG=0
    cd "$prepared"
    for env_file in .env .env.local .env.prod .env.prod.local .env.local.php; do
        if [ -f "$live_app/$env_file" ]; then
            install -m 600 "$live_app/$env_file" "$env_file"
        fi
    done
    echo "Préparation des dépendances et du cache Symfony."
    composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
    if ! php bin/console cache:clear --no-warmup --no-interaction >/dev/null 2>&1; then
        echo "Le cache Symfony du code préparé a échoué." >&2
        exit 1
    fi
    if ! php bin/console importmap:install --no-interaction >/dev/null 2>&1 ||
        ! php bin/console asset-map:compile --no-interaction >/dev/null 2>&1 ||
        ! php bin/console cache:warmup --no-interaction >/dev/null 2>&1; then
        echo "La compilation des ressources du code préparé a échoué." >&2
        exit 1
    fi
    echo "Vérification de la base de production et application des migrations."
    if ! php deploy/check-database.php >/dev/null 2>&1; then
        echo "La vérification de la base de production UniShare a échoué." >&2
        exit 1
    fi
    if ! php bin/console doctrine:migrations:migrate --no-interaction >/dev/null 2>&1; then
        echo "Les migrations du code préparé ont échoué." >&2
        exit 1
    fi
    echo "Migrations du code préparé vérifiées."
    if ! php deploy/check-runtime.php; then
        echo "Le rendu Symfony du code préparé a échoué." >&2
        exit 1
    fi
    exit 0
fi

revision="${1:?Le SHA du commit est requis}"
if [[ ! "$revision" =~ ^[0-9a-f]{40}$ ]]; then
    echo "SHA de déploiement invalide" >&2
    exit 1
fi

if [ "$(basename "$script_dir")" = deploy ]; then
    app="$(dirname "$script_dir")"
else
    app="$script_dir"
fi
if [ "$(basename "$app")" != app-sae501-unishare ]; then
    echo "Ce script doit être exécuté dans app-sae501-unishare." >&2
    exit 1
fi

vhost="$(dirname "$app")"
site="SAE-501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1"
web="$vhost/httpdocs/$site"
url="https://soares.etu.mmi-unistra.fr/$site"
export PATH="$vhost/.phpenv/shims:/usr/local/bin:/usr/bin:/bin"
export APP_ENV=prod APP_DEBUG=0

cd "$app"
log() {
    local message
    message="[$(date '+%Y-%m-%d %H:%M:%S')] $1"
    printf '%s\n' "$message"
    printf '%s\n' "$message" >> "$app/deploy.log" || true
}

phase="initialisation"
trap 'log "ÉCHEC ($revision), étape $phase, ligne $LINENO"' ERR
log "Début du déploiement $revision"

phase="dépendances PHP"
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader

phase="cache Symfony et compilation AssetMapper"
php bin/console cache:clear --no-warmup --no-interaction
php bin/console importmap:install --no-interaction
php bin/console asset-map:compile --no-interaction
php bin/console cache:warmup --no-interaction

phase="clés Web Push privées"
php bin/console app:push:keys --no-interaction

phase="migrations Doctrine"
php deploy/check-database.php
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console app:seed-users --no-interaction

phase="vérification du rendu Symfony"
php deploy/check-runtime.php

phase="publication du docroot"
stage="$(mktemp -d "$app/var/docroot.XXXXXXXX")"
trap 'rm -rf -- "$stage"' EXIT
rsync -a "$app/public/" "$stage/"
chmod 755 "$stage"
install -m 644 deploy/index.php "$stage/index.php"
install -m 644 deploy/.htaccess "$stage/.htaccess"
install -d "$web"
rsync -a --delete-delay --delay-updates --exclude '/.user.ini' --exclude '/.well-known/' "$stage/" "$web/"

phase="vérification HTTP"
page=""
for attempt in 1 2 3 4; do
    if page="$(curl -fsS --max-time 15 "$url/recherche?q=reservation")" &&
        grep -Fq 'Points de rendez-vous, export iCal ADE' <<< "$page"; then
        break
    fi
    sleep 2
done
grep -Fq 'Points de rendez-vous, export iCal ADE' <<< "$page"
stylesheet="$(grep -Eo '/[^" ]*/assets/styles/style-[^" ]+\.css' <<< "$page" | sed -n '1p')"
test -n "$stylesheet"
curl -fsS --retry 3 --retry-delay 2 --max-time 15 -o /dev/null "https://soares.etu.mmi-unistra.fr$stylesheet"

phase="purges planifiées"
bash deploy/install-cron.sh

phase="enregistrement de la version"
printf '%s\n' "$revision" > "$app/.deployed-sha"
log "Déploiement vérifié ($revision) : $url/"
