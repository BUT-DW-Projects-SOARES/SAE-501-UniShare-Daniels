#!/usr/bin/env bash
set -euo pipefail

target="${1:?Cible SSH requise}"
app="${2:?Répertoire actif requis}"
revision="${3:?SHA du commit requis}"
: "${RSYNC_RSH:?Commande SSH requise}"
vhost="${app%/*}"

if [[ ! "$app" =~ ^/[a-zA-Z0-9_./-]+/app-sae501-unishare$ || ! "$revision" =~ ^[0-9a-f]{40}$ ]]; then
    echo "Cible ou SHA de déploiement invalide." >&2
    exit 1
fi

runtime_modules="$($RSYNC_RSH "$target" "export PATH='$vhost/.phpenv/shims:/usr/local/bin:/usr/bin:/bin'; php -m")"
for extension in curl mbstring openssl; do
    grep -Fxq "$extension" <<< "$runtime_modules"
done
grep -Eq '^(bcmath|gmp)$' <<< "$runtime_modules"

prepared="$($RSYNC_RSH "$target" "mktemp -d '$vhost/.unishare-prepare.XXXXXXXX'")"
if [[ ! "$prepared" =~ ^"$vhost"/\.unishare-prepare\.[a-zA-Z0-9]{8}$ ]]; then
    echo "Répertoire de préparation UniShare invalide." >&2
    exit 1
fi
cleanup() {
    $RSYNC_RSH "$target" "rm -rf -- '$prepared'"
}
trap cleanup EXIT

excludes=(
    --exclude '/.git/' --exclude '/vendor/' --exclude '/var/'
    --exclude '/assets/vendor/' --exclude '/public/assets/'
    --exclude '/.env*.local' --exclude '/.env.local.php' --exclude '/.env.prod'
    --exclude '/deploy.sh' --exclude '/deploy.log' --exclude '/.deployed-sha'
)
rsync -az --partial "${excludes[@]}" ./ "$target:$prepared/app/"
$RSYNC_RSH "$target" "bash '$prepared/app/deploy/deploy.sh' --prepare '$app'"

$RSYNC_RSH "$target" "mkdir -p '$app'"
rsync -az --partial --delay-updates --delete-delay "${excludes[@]}" --exclude '/.env' ./ "$target:$app/"
rsync -az --ignore-existing .env "$target:$app/"
$RSYNC_RSH "$target" "cd '$app' && install -m 755 deploy/deploy.sh deploy.sh.new && mv deploy.sh.new deploy.sh && bash deploy.sh '$revision'"
