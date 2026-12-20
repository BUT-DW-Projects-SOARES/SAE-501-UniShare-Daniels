#!/usr/bin/env bash
set -euo pipefail

report_size() {
    local lines
    lines=$(awk 'END { print NR }' "$1")
    echo "deploy/deploy.sh - $lines lignes"
    if (( lines >= 500 )); then
        echo "Avis : examiner la séparation des responsabilités du script de déploiement."
    fi
}

report_size deploy/deploy.sh
for lines in 489 499 500 501; do
    report=$(awk -v n="$lines" 'BEGIN { for (i=0; i<n; i++) print "#" }' | report_size -)
    [[ $report == "deploy/deploy.sh - $lines lignes"* ]]
    if (( lines < 500 )); then
        [[ $report != *Avis* ]]
    else
        [[ $report == *Avis* ]]
    fi
done
