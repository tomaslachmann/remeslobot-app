#!/bin/sh
# Aktualizace databáze virů v nočním okně údržby (#160). Na začátku okna stáhne nové signatury
# a pošle clamd příkaz RELOAD; clamd se načítá bez paralelní kopie (ConcurrentDatabaseReload no)
# a sám databázi znovu nenačítá (SelfCheck 0), proto v okně aplikace nahrávání odmítá a kontroly
# odkládá. Neúspěšné stažení zkusí v okně ještě dvakrát. Při startu stáhne databázi hned, když
# poslední úspěšná kontrola je starší než den (čerstvý svazek z image), ale clamd ji načte až
# v okně. Úspěch zapíše do .last-update (healthcheck).
set -eu

start="${FILES_MAINTENANCE_START:-01:00}"
minutes="${FILES_MAINTENANCE_MINUTES:-30}"
clamd_host="${CLAMD_HOST:-clamav}"
marker=/var/lib/clamav/.last-update

update() {
    freshclam --foreground --stdout && touch "${marker}"
}

if [ -z "$(find "${marker}" -mmin -1440 2>/dev/null)" ]; then
    update || echo "Stažení databáze virů při startu selhalo." >&2
fi

while :; do
    now=$(date +%s)
    next=$(date -d "today ${start}" +%s)
    if [ "${next}" -le "${now}" ]; then
        next=$(date -d "tomorrow ${start}" +%s)
    fi
    echo "Další aktualizace databáze virů: $(date -d "@${next}")"
    sleep $((next - now))
    attempt=1
    until update; do
        if [ "${attempt}" -ge 3 ] || [ $((attempt * 300)) -ge $((minutes * 60)) ]; then
            echo "Aktualizace databáze virů selhala, další pokus v příštím okně." >&2
            break
        fi
        attempt=$((attempt + 1))
        sleep 300
    done
    echo RELOAD | nc -w 30 "${clamd_host}" 3310 || echo "clamd RELOAD selhal." >&2
done
