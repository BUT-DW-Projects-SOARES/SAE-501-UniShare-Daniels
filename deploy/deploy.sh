#!/usr/bin/env bash
set -Eeuo pipefail

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
site="SAE-501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1"
url="https://soares.etu.mmi-unistra.fr/$site"

install_access_file() {
    local source="$1" destination="$2" proof="${3:-}" temporary
    temporary="$(mktemp "${destination}.unishare.XXXXXXXX")" || return 1
    if ! {
        [ -z "$proof" ] || cat <<APACHE
ErrorDocument 503 default
RewriteEngine On
RewriteCond %{REQUEST_METHOD} !^GET$ [OR]
RewriteCond %{QUERY_STRING} !(^|&)unishare_probe=$proof(&|$)
RewriteRule ^ - [R=503,L]
RewriteCond %{THE_REQUEST} !^GET[[:space:]]+/$site/(recherche|assets/styles/style-[a-zA-Z0-9_-]+[.]css)[?[:space:]]
RewriteRule ^ - [R=503,L]
APACHE
    } >"$temporary" || ! { [ ! -f "$source" ] || cat -- "$source"; } >>"$temporary" ||
        ! { if [ -f "$source" ]; then chmod --reference="$source" "$temporary"; else chmod 644 "$temporary"; fi; } ||
        ! mv -fT -- "$temporary" "$destination"; then
        rm -f -- "$temporary"
        return 1
    fi
}

ensure_activity_lock() {
    local lock="$1"
    [ ! -L "$lock" ] && { [ ! -e "$lock" ] || [ -f "$lock" ]; } &&
        touch -- "$lock" && chmod 644 "$lock"
}

if [ "${1:-}" = --publish ]; then
    umask 077
    app="${2:?Le répertoire actif est requis}"
    revision="${3:?Le SHA du commit est requis}"
    vhost="$(cd -- "$(dirname -- "$app")" && pwd -P)"
    prepared="$(dirname -- "$script_dir")"
    staging="$(dirname -- "$prepared")"
    web="$vhost/httpdocs/$site"
    cache="$app/var/cache"
    activity_lock="$vhost/.unishare-activity.lock"
    maintenance="$vhost/.unishare-maintenance"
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
    cron_activity=" /bin/bash '$app/deploy/cron-activity.sh' "
    proof="$revision-${staging##*.}"
    backup=''
    activation_started=no
    maintenance_started=no
    cron_touched=no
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
        mkdir -- "$destination" || return 1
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
        replace_crontab "$backup/cron.current" "$backup/cron.restore"
    }

    replace_crontab() {
        local before="$1" after="$2"
        if cmp -s -- "$before" "$after"; then
            return 0
        fi
        read_crontab "$backup/cron.check" && cmp -s -- "$before" "$backup/cron.check" || return 1
        cron_touched=yes
        crontab "$after" && read_crontab "$backup/cron.check" && cmp -s -- "$after" "$backup/cron.check"
    }

    remove_initial_environment() {
        local candidate
        if [ ! -f "$backup/env.initialized" ]; then return 0; fi
        IFS= read -r candidate <"$backup/env.initialized" || return 1
        if [ ! -L "$app" ] && [ ! -L "$app/.env" ] && [ "$candidate" -ef "$app/.env" ] &&
            cmp -s -- "$prepared/.env" "$app/.env"; then
            rm -- "$app/.env"
        fi
    }

    reopen_web() {
        if [ -f "$backup/web/.htaccess" ]; then
            install_access_file "$backup/web/.htaccess" "$web/.htaccess"
        else
            rm -f -- "$web/.htaccess"
        fi
    }

    legacy_cron_active() {
        local process argument console job
        for process in /proc/[0-9]*; do
            [ -O "$process" ] && [ -r "$process/cmdline" ] || continue
            console=no
            job=no
            while IFS= read -r -d '' argument; do
                case "$argument" in
                    "$app/deploy/"purge-cron.sh|"$app/deploy/"presence-cron.sh|"$app/deploy/"push-cron.sh|\
                    "$app/deploy/"ade-sync-cron.sh|"$app/deploy/"token-finalization-cron.sh|"$app/deploy/"ride-mail-cron.sh)
                        return 0 ;;
                    bin/console) console=yes ;;
                    app:purge-comptes-non-valides|app:purge-presences|app:push:send|app:sync-calendriers-ade|\
                    app:finalize-account-tokens|app:ride-mails:send)
                        job=yes ;;
                esac
            done 2>/dev/null <"$process/cmdline"
            if [ "$console" = yes ] && [ "$job" = yes ] &&
                [ "$(readlink -- "$process/cwd" 2>/dev/null)" = "$app" ]; then
                return 0
            fi
        done
        return 1
    }

    cleanup_publication() {
        local result="$1" restore_failed=no path
        trap - EXIT
        trap '' HUP INT TERM
        if [ "$result" -ne 0 ] && [ "$activation_started" = yes ]; then
            publication_log "Échec de publication ($revision). Restauration de la version précédente."
            if ! remove_initial_environment; then
                publication_log "Échec du retrait du fichier d’environnement initialisé par cette publication."
                restore_failed=yes
            fi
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
            if [ -L "$vhost/httpdocs" ] ||
                ! restore_tree "$backup/web" "$web" "${web_excludes[@]}" --exclude '/.htaccess'; then
                publication_log "Échec de restauration du docroot."
                restore_failed=yes
            fi
        fi
        if [ "$result" -ne 0 ] && [ "$maintenance_started" = yes ]; then
            if [ "$restore_failed" = no ] &&
                { [ "$cron_touched" = yes ] || [ -f "$backup/cron.installing" ]; } &&
                ! restore_crontab; then
                publication_log "Échec de restauration des tâches UniShare."
                restore_failed=yes
            fi
            if [ "$restore_failed" = no ] && { ! reopen_web || ! rm -f -- "$maintenance"; }; then
                publication_log "Échec du retrait du mode maintenance."
                restore_failed=yes
            fi
            if [ "$restore_failed" = no ] && [ "$had_web" = no ]; then
                rmdir -- "$web" 2>/dev/null || true
            fi
            if [ "$restore_failed" = yes ]; then
                publication_log "Restauration incomplète ($revision). Sauvegarde privée conservée dans $backup."
                result=2
            elif [ "$activation_started" = yes ]; then
                publication_log "Version précédente restaurée ($revision). Les migrations éventuelles restent appliquées."
            fi
        fi
        if [ "$result" -eq 0 ] && [ -f "$backup/env.initialized" ]; then
            if ! IFS= read -r path <"$backup/env.initialized" || ! rm -f -- "$path"; then
                publication_log "Nettoyage du fichier d’environnement temporaire à vérifier."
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
    if [ -e "$maintenance" ] || [ -L "$maintenance" ] || compgen -G "$vhost/.unishare-rollback.*" >/dev/null; then
        publication_log "Une sauvegarde de restauration UniShare est encore présente. Vérification manuelle requise."
        exit 1
    fi
    for path in "$app" "$app/var" "$cache" "$vhost/httpdocs" "$web"; do
        if [ -L "$path" ] || { [ -e "$path" ] && [ ! -d "$path" ]; }; then
            publication_log "Chemin de publication non sûr : $path."
            exit 1
        fi
    done
    if [ -L "$web/.htaccess" ] || { [ -e "$web/.htaccess" ] && [ ! -f "$web/.htaccess" ]; }; then
        publication_log "Le fichier .htaccess actif ne peut pas être remplacé."
        exit 1
    fi

    backup="$(mktemp -d "$vhost/.unishare-rollback.XXXXXXXX")"
    [ ! -e "$app/.env" ] && [ ! -L "$app/.env" ] || had_env=yes
    [ ! -d "$cache" ] || had_cache=yes
    [ ! -d "$web" ] || had_web=yes
    if ! snapshot_tree "$app" "$backup/app" "${private_paths[@]}" ||
        ! snapshot_tree "$web" "$backup/web" "${web_excludes[@]}" ||
        ! read_crontab "$backup/cron.original"; then
        publication_log "La version active n’a pas pu être sauvegardée et vérifiée. Publication arrêtée."
        exit 1
    fi
    bash "$script_dir/deploy.sh" --prepare "$app"

    # Le marqueur arrête les nouveaux processus qui connaissent le verrou. La
    # règle Apache et la mise en pause des anciennes lignes couvrent la transition.
    ensure_activity_lock "$activity_lock"
    exec 8>>"$activity_lock"
    [ -d "$web" ] || install -d -m 755 -- "$web"
    maintenance_started=yes
    : >"$maintenance"
    access_template="$backup/web/.htaccess"
    [ -f "$access_template" ] || access_template="$script_dir/.htaccess"
    install_access_file "$access_template" "$web/.htaccess" "$proof"
    test "$(curl -sS --max-time 15 -H 'Cache-Control: no-cache' -o /dev/null -w '%{http_code}' \
        "$url/recherche?unishare_pause=$proof")" = 503
    read_crontab "$backup/cron.original"
    awk -v pattern="$cron_pattern" '$0 ~ pattern' "$backup/cron.original" >"$backup/cron.unishare"
    awk -v pattern="$cron_pattern" '$0 !~ pattern' "$backup/cron.original" >"$backup/cron.other"
    awk -v pattern="$cron_pattern" -v activity="$cron_activity" \
        '$0 ~ pattern && $0 !~ /^[[:space:]]*#/ && !index($0, activity) {$0 = "# Publication UniShare : " $0} {print}' \
        "$backup/cron.original" >"$backup/cron.paused"
    replace_crontab "$backup/cron.original" "$backup/cron.paused"
    flock -x -w 60 8
    if { [ -f "$backup/web/index.php" ] && ! grep -Fxq '// UniShare utilise un verrou d’activité partagé.' "$backup/web/index.php"; } ||
        ! cmp -s -- "$backup/cron.original" "$backup/cron.paused"; then
        publication_log "Attente pour les anciennes requêtes et tâches dépourvues de verrou d’activité."
        sleep 65
        deadline=$((SECONDS + 300))
        while legacy_cron_active; do
            if [ "$SECONDS" -ge "$deadline" ]; then
                publication_log "Une ancienne tâche UniShare est toujours active. Publication arrêtée."
                exit 1
            fi
            sleep 2
        done
    fi
    if ! snapshot_tree "$cache" "$backup/cache"; then
        publication_log "Le cache actif n’a pas pu être sauvegardé et vérifié."
        exit 1
    fi

    activation_started=yes
    publication_log "Début de la copie active ($revision)."
    (
        umask 022
        mkdir -p -- "$app"
        # Les sauvegardes et restaurations conservent leurs modes exacts.
        rsync -ac --chmod=go-w --delete-delay --delay-updates "${release_excludes[@]}" "$prepared/" "$app/"
        if [ "$had_env" = no ] && [ ! -e "$app/.env" ] && [ ! -L "$app/.env" ]; then
            env_candidate="$(mktemp "$app/.deployment-env.XXXXXXXX")"
            install -m 600 "$prepared/.env" "$env_candidate"
            printf '%s\n' "$env_candidate" >"$backup/env.initialized"
            ln -- "$env_candidate" "$app/.env"
        fi
        install -m 755 "$app/deploy/deploy.sh" "$app/deploy.sh.new"
        mv -f -- "$app/deploy.sh.new" "$app/deploy.sh"
        cron_touched_file="$backup/cron.installing" bash "$app/deploy.sh" "$revision" "$proof"
    )
    trap '' HUP INT TERM
    install_access_file "$app/deploy/.htaccess" "$web/.htaccess"
    if ! rm -f -- "$maintenance"; then
        install_access_file "$app/deploy/.htaccess" "$web/.htaccess" "$proof" ||
            publication_log "La fermeture HTTP n’a pas pu être rétablie."
        exit 1
    fi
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
    chmod 600 .env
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
proof="${2:-}"
if [[ "$#" -ne 2 || ! "$revision" =~ ^[0-9a-f]{40}$ || ! "$proof" =~ ^"$revision"-[a-zA-Z0-9]{8}$ ]]; then
    echo "L’activation doit être lancée par la publication UniShare." >&2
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
export PATH="$vhost/.phpenv/shims:/usr/local/bin:/usr/bin:/bin"
export APP_ENV=prod APP_DEBUG=0
if [ ! -f "$vhost/.unishare-maintenance" ] || [ -L "$vhost/.unishare-maintenance" ] ||
    [ ! /proc/self/fd/8 -ef "$vhost/.unishare-activity.lock" ] || ! flock -n -x 8; then
    echo "Le verrou d’activité et le mode maintenance sont requis pour activer une publication." >&2
    exit 1
fi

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
rsync -a --chmod=go-w "$app/public/" "$stage/"
chmod 755 "$stage"
test "$(head -n 1 deploy/index.php | tr -d '\r')" = '<?php'
{
    printf '<?php\n$publication = '\''%s'\'';\n' "$proof"
    cat <<'PHP'
$check = $_GET['unishare_probe'] ?? null;
$probePath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if (is_string($check) && hash_equals($publication, $check) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
    && is_string($probePath) && str_ends_with($probePath, '/recherche')) {
    define('UNISHARE_PUBLICATION_PROBE', true);
    header('X-UniShare-Publication: ' . $publication);
}
PHP
    tail -n +2 deploy/index.php
} >"$stage/index.php"
chmod 644 "$stage/index.php"
install -m 644 deploy/.htaccess "$stage/.htaccess"
install -d "$web"
install_access_file "$stage/.htaccess" "$web/.htaccess" "$proof"
rsync -ac --chmod=go-w --delete-delay --delay-updates --exclude '/.user.ini' --exclude '/.well-known/' \
    --exclude '/.htaccess' "$stage/" "$web/"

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
mv -fT -- "$marker" "$app/.deployed-sha"
log "Déploiement vérifié ($revision) : $url/"
