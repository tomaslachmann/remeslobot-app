#!/bin/sh
# Aktualizace databáze virů jen v nočním okně údržby (#160). Na začátku okna stáhne nové
# signatury a pošle clamd příkaz RELOAD; clamd se načítá bez paralelní kopie
# (ConcurrentDatabaseReload no), proto v okně aplikace nahrávání odmítá a kontroly odkládá.
set -eu

start="${FILES_MAINTENANCE_START:-01:00}"
clamd_host="${CLAMD_HOST:-clamav}"

while :; do
    now=$(date +%s)
    next=$(date -d "today ${start}" +%s)
    if [ "${next}" -le "${now}" ]; then
        next=$(date -d "tomorrow ${start}" +%s)
    fi
    echo "Další aktualizace databáze virů: $(date -d "@${next}")"
    sleep $((next - now))
    if freshclam --foreground --stdout; then
        echo RELOAD | nc -w 30 "${clamd_host}" 3310 || echo "clamd RELOAD selhal." >&2
    else
        echo "Aktualizace databáze virů selhala, další pokus v příštím okně." >&2
    fi
done
