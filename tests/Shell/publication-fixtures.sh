#!/usr/bin/env bash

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
