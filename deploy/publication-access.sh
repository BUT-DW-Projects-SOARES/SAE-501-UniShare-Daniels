#!/usr/bin/env bash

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
