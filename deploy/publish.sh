#!/usr/bin/env bash
set -euo pipefail

target="${1:?Cible SSH requise}"
app="${2:?Répertoire actif requis}"
revision="${3:?SHA du commit requis}"
: "${RSYNC_RSH:?Commande SSH requise}"
vhost="${app%/*}"

if [[ ! "$app" =~ ^(/[a-zA-Z0-9_-][a-zA-Z0-9_.-]*)+/app-sae501-unishare$ || ! "$revision" =~ ^[0-9a-f]{40}$ ]]; then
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
    if [ "$handed_off" = no ]; then
        $RSYNC_RSH "$target" "rm -rf -- '$prepared'" || echo "Nettoyage distant à vérifier : $prepared" >&2
    fi
}
handed_off=no
trap cleanup EXIT

excludes=(
    --exclude '/.git/' --exclude '/vendor/' --exclude '/var/'
    --exclude '/assets/vendor/' --exclude '/public/assets/'
    --exclude '/.env.*'
    --exclude '/deploy.sh' --exclude '/deploy.log' --exclude '/.deployed-sha'
)
rsync -az --chmod=go-w --partial "${excludes[@]}" ./ "$target:$prepared/app/"
# Le processus distant possède le nettoyage dès qu'il peut modifier l'application.
handed_off=yes
$RSYNC_RSH "$target" "bash '$prepared/app/deploy/deploy.sh' --publish '$app' '$revision'" || {
    result=$?
    # L'autre processus obtient la garde du répertoire avant de l'utiliser.
    $RSYNC_RSH "$target" "if mkdir -- '$prepared/.publication-claim' 2>/dev/null; then rm -rf -- '$prepared'; fi" ||
        echo "Préparation distante à vérifier : $prepared" >&2
    echo "Publication distante en échec. Consulter sa sortie et le journal privé de déploiement." >&2
    exit "$result"
}
