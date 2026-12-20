#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

cat > "$tmp/stub" <<'STUB'
#!/usr/bin/env bash
command_line="${0##*/} $*"
echo "$command_line" >> "$LOG"
if [[ $FAIL == "$command_line" || $FAIL == all ]]; then
    exit 2
fi
STUB
chmod +x "$tmp/stub"
for tool in composer npm php; do
    ln -s stub "$tmp/$tool"
done

cat > "$tmp/expected" <<'COMMANDS'
composer audit --locked --no-dev
composer audit --locked
npm audit --package-lock-only --include=dev
php tests/audit-importmap.php
COMMANDS

check() {
    local result=0
    : > "$tmp/log"
    PATH="$tmp:$PATH" LOG="$tmp/log" FAIL="$1" bash tests/Shell/audit-dependencies.sh > "$tmp/output" 2>&1 || result=$?
    diff -u "$tmp/expected" "$tmp/log"
    if [[ $result != "$2" || $(grep -c '^ÉCHEC - .* (code 2)$' "$tmp/output") != "$3" || $(grep -c '^OK - ' "$tmp/output") != "$((4 - $3))" ]]; then
        cat "$tmp/output" >&2
        exit 1
    fi
}

check none 0 0
while read -r command_line; do
    check "$command_line" 1 1
done < "$tmp/expected"
check all 1 4
echo "Audits simulés réussis."
