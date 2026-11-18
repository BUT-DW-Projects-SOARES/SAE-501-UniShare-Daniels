#!/usr/bin/env bash
set -Eeuo pipefail

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
site="SAE-501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1"

if [ "${1:-}" = --publish ]; then
    umask 077
    app="${2:?Le répertoire actif est requis}"
    revision="${3:?Le SHA du commit est requis}"
    vhost="$(cd -- "$(dirname -- "$app")" && pwd -P)"
    prepared="$(dirname -- "$script_dir")"
    staging="$(dirname -- "$prepared")"
    web="$vhost/httpdocs/$site"
    cache="$app/var/cache"
    if [[ "$app" != "$vhost/app-sae501-unishare" ||
        ! "$staging" =~ ^"$vhost"/\.unishare-prepare\.[a-zA-Z0-9]{8}$ ||
        "$prepared" != "$staging/app" || ! "$revision" =~ ^[0-9a-f]{40}$ ]]; then
        echo "Répertoire de publication ou SHA UniShare invalide." >&2
        exit 1
    fi
    export PATH="$vhost/.phpenv/shims:/usr/local/bin:/usr/bin:/bin"
    if ! mkdir -- "$staging/.publication-claim"; then
        echo "Répertoire de préparation UniShare indisponible." >&2
        exit 1
    fi

    private_paths=(--exclude '/.git/' --exclude '/.env' --exclude '/.env.*' --exclude '/var/' --exclude '/deploy.log')
    release_excludes=("${private_paths[@]}" --exclude '/vendor/' --exclude '/assets/vendor/' --exclude '/public/assets/'
        --exclude '/.deployed-sha' --exclude '/deploy.sh')
    web_excludes=(--exclude '/.user.ini' --exclude '/.well-known/')
    cron_pattern=' # unishare-((accounts|presence)-purge|push-send|ade-sync|token-finalization|ride-mail-send)$'
    backup=''
    activation_started=no
    had_env=no
    had_cache=no
    had_web=no

    publication_log() {
        local message
        message="[$(date '+%Y-%m-%d %H:%M:%S')] $1"
        if [ -d "$app" ] && [ ! -L "$app" ] && [ ! -L "$app/deploy.log" ]; then
            printf '%s\n' "$message" >>"$app/deploy.log" || true
        fi
        printf '%s\n' "$message" >&2 || true
    }

    read_crontab() {
        if ! LC_ALL=C crontab -l >"$1" 2>"$backup/cron.errors"; then
            if ! grep -Fqi 'no crontab for' "$backup/cron.errors"; then
                return 1
            fi
            : >"$1"
        fi
    }

    verify_tree() {
        local changes
        changes="$(rsync -acn --omit-dir-times --delete --itemize-changes "$@")" && [ -z "$changes" ]
    }

    snapshot_tree() {
        local source="$1" destination="$2"
        shift 2
        mkdir -- "$destination"
        if [ -d "$source" ]; then
            rsync -a "$@" "$source/" "$destination/" &&
                verify_tree "$@" "$source/" "$destination/"
        fi
    }

    restore_tree() {
        local source="$1" destination="$2"
        shift 2
        [ ! -L "$destination" ] && mkdir -p -- "$destination" &&
            rsync -ac --delete-delay --delay-updates "$@" "$source/" "$destination/" &&
            verify_tree "$@" "$source/" "$destination/"
    }

    restore_crontab() {
        read_crontab "$backup/cron.current" &&
            awk -v pattern="$cron_pattern" '$0 !~ pattern' "$backup/cron.current" >"$backup/cron.current-other" ||
            return 1
        if cmp -s -- "$backup/cron.other" "$backup/cron.current-other"; then
            cp -- "$backup/cron.original" "$backup/cron.restore" || return 1
        else
            cat -- "$backup/cron.current-other" "$backup/cron.unishare" >"$backup/cron.restore" || return 1
        fi
        if ! cmp -s -- "$backup/cron.current" "$backup/cron.restore"; then
            crontab "$backup/cron.restore" || return 1
        fi
        read_crontab "$backup/cron.current" && cmp -s -- "$backup/cron.current" "$backup/cron.restore"
    }

    cleanup_publication() {
        local result="$1" restore_failed=no path
        trap - EXIT
        trap '' HUP INT TERM
        if [ "$result" -ne 0 ] && [ "$activation_started" = yes ]; then
            publication_log "Échec de publication ($revision). Restauration de la version précédente."
            if ! restore_tree "$backup/app" "$app" "${private_paths[@]}"; then
                publication_log "Échec de restauration du code et des dépendances."
                restore_failed=yes
            fi
            if [ -L "$app/var" ] || ! restore_tree "$backup/cache" "$cache"; then
                publication_log "Échec de restauration du cache Symfony."
                restore_failed=yes
            elif [ "$had_cache" = no ]; then
                rmdir -- "$cache" || true
            fi
            if [ -L "$vhost/httpdocs" ] || ! restore_tree "$backup/web" "$web" "${web_excludes[@]}"; then
                publication_log "Échec de restauration du docroot."
                restore_failed=yes
            elif [ "$had_web" = no ]; then
                rmdir -- "$web" 2>/dev/null || true
            fi
            if ! restore_crontab; then
                publication_log "Échec de restauration des tâches UniShare."
                restore_failed=yes
            fi
            if [ ! -L "$app" ] && [ -f "$backup/env.initialized" ] && [ ! -L "$app/.env" ] &&
                cmp -s -- "$prepared/.env" "$app/.env"; then
                if ! rm -f -- "$app/.env"; then
                    publication_log "Échec du retrait du fichier d’environnement initialisé par cette publication."
                    restore_failed=yes
                fi
            fi
            if [ "$restore_failed" = yes ]; then
                publication_log "Restauration incomplète ($revision). Sauvegarde privée conservée dans $backup."
                result=2
            else
                publication_log "Version précédente restaurée ($revision). Les migrations éventuelles restent appliquées."
            fi
        fi
        for path in "$staging" "$backup"; do
            if [ "$path" = "$staging" ] || { [ -n "$path" ] && [ "$restore_failed" = no ]; }; then
                if ! rm -rf -- "$path"; then
                    publication_log "Nettoyage incomplet ($revision) : $path."
                    [ "$result" -ne 0 ] || result=2
                fi
            fi
        done
        exit "$result"
    }

    trap '' PIPE
    trap 'cleanup_publication "$?"' EXIT
    trap 'exit 129' HUP
    trap 'exit 130' INT
    trap 'exit 143' TERM
    lock="$vhost/.unishare-publish.lock"
    if [ -L "$lock" ]; then
        echo "Chemin du verrou de publication UniShare non sûr." >&2
        exit 1
    fi
    exec 9>>"$lock"
    if ! flock -n 9; then
        echo "Une publication UniShare est déjà en cours." >&2
        exit 1
    fi
    if compgen -G "$vhost/.unishare-rollback.*" >/dev/null; then
        publication_log "Une sauvegarde de restauration UniShare est encore présente. Vérification manuelle requise."
        exit 1
    fi
    for path in "$app" "$app/var" "$cache" "$vhost/httpdocs" "$web"; do
        if [ -L "$path" ] || { [ -e "$path" ] && [ ! -d "$path" ]; }; then
            publication_log "Chemin de publication non sûr : $path."
            exit 1
        fi
    done

    backup="$(mktemp -d "$vhost/.unishare-rollback.XXXXXXXX")"
    [ ! -e "$app/.env" ] && [ ! -L "$app/.env" ] || had_env=yes
    [ ! -d "$cache" ] || had_cache=yes
    [ ! -d "$web" ] || had_web=yes
    if ! snapshot_tree "$app" "$backup/app" "${private_paths[@]}" ||
        ! snapshot_tree "$cache" "$backup/cache" ||
        ! snapshot_tree "$web" "$backup/web" "${web_excludes[@]}" ||
        ! read_crontab "$backup/cron.original"; then
        publication_log "La version active n’a pas pu être sauvegardée et vérifiée. Publication arrêtée."
        exit 1
    fi
    awk -v pattern="$cron_pattern" '$0 ~ pattern' "$backup/cron.original" >"$backup/cron.unishare"
    awk -v pattern="$cron_pattern" '$0 !~ pattern' "$backup/cron.original" >"$backup/cron.other"
    bash "$script_dir/deploy.sh" --prepare "$app"

    activation_started=yes
    publication_log "Début de la copie active ($revision)."
    (
        umask 022
        mkdir -p -- "$app"
        rsync -ac --delete-delay --delay-updates "${release_excludes[@]}" "$prepared/" "$app/"
        if [ "$had_env" = no ] && [ ! -e "$app/.env" ] && [ ! -L "$app/.env" ]; then
            env_candidate="$(mktemp "$app/.deployment-env.XXXXXXXX")"
            install -m 600 "$prepared/.env" "$env_candidate"
            : >"$backup/env.initialized"
            ln -- "$env_candidate" "$app/.env"
            rm -- "$env_candidate"
        fi
        install -m 755 "$app/deploy/deploy.sh" "$app/deploy.sh.new"
        mv -f -- "$app/deploy.sh.new" "$app/deploy.sh"
        bash "$app/deploy.sh" "$revision"
    )
    exit 0
fi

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
proof="$revision-${stage##*.}"
test "$(head -n 1 deploy/index.php | tr -d '\r')" = '<?php'
{
    printf '<?php\n$publication = '\''%s'\'';\n' "$proof"
    cat <<'PHP'
$check = $_GET['unishare_probe'] ?? null;
if (is_string($check) && hash_equals($publication, $check)) {
    header('X-UniShare-Publication: ' . $publication);
}
PHP
    tail -n +2 deploy/index.php
} >"$stage/index.php"
chmod 644 "$stage/index.php"
install -m 644 deploy/.htaccess "$stage/.htaccess"
install -d "$web"
rsync -ac --delete-delay --delay-updates --exclude '/.user.ini' --exclude '/.well-known/' "$stage/" "$web/"

phase="vérification HTTP"
page=""
checked=no
for attempt in 1 2 3 4; do
    if page="$(curl -fsS --compressed --max-time 15 -H 'Cache-Control: no-cache' -D "$stage/probe.headers" \
        "$url/recherche?q=reservation&unishare_probe=$proof")" &&
        grep -Fixq "X-UniShare-Publication: $proof" <(tr -d '\r' <"$stage/probe.headers") &&
        grep -Fq 'Points de rendez-vous, export iCal ADE' <<< "$page"; then
        checked=yes
        break
    fi
    sleep 2
done
test "$checked" = yes
stylesheet="$(grep -Eo '/[^" ]*/assets/styles/style-[a-zA-Z0-9_-]+\.css' <<< "$page" | sed -n '1p')"
test -n "$stylesheet"
curl -fsS --compressed --retry 3 --retry-delay 2 --max-time 15 -H 'Cache-Control: no-cache' \
    -o "$stage/probe.css" "https://soares.etu.mmi-unistra.fr$stylesheet?unishare_probe=$proof"
cmp -s -- "$stage/assets/styles/${stylesheet##*/}" "$stage/probe.css"

phase="purges planifiées"
bash deploy/install-cron.sh

phase="enregistrement de la version"
marker="$(mktemp "$app/.deployed-sha.XXXXXXXX")"
printf '%s\n' "$revision" >"$marker"
chmod 644 "$marker"
mv -f -- "$marker" "$app/.deployed-sha"
log "Déploiement vérifié ($revision) : $url/"
