---
status: superseded by ADR 0043
supersedes: 0020
---

# Offline režim v nativní aplikaci: SQLite s cache dneška a frontou čtyř typů zápisů včetně záznamů

Aplikace čte offline z lokální SQLite (`expo-sqlite`): termíny dneška a zítřka s jejich zakázkami, zákazníky a místy realizace, a otevřené karty fronty „Co dál“ (jen pro čtení). Offline zápis jde výhradně přes lokální frontu se čtyřmi typy položek: **záznam** (audio, fotka nebo text s metadaty), poznámka, fotka k zakázce, ruční změna stavu zakázky. Každá položka má klientský `idempotencyKey` (UUID v7) a čas vzniku na zařízení; server ji zpracuje jako běžnou doménovou akci nebo jako `SubmitCapture` (ADR 0022) a duplicitu pozná podle klíče. Fronta se odesílá při startu, při návratu signálu, při návratu do popředí a na pozadí přes `expo-background-task`. Audio se nahrává lokálně vždy (i online) a upload začíná během nahrávání, kde to platforma dovolí.

Potvrzení karet, vystavení dokladů a odeslání zákazníkovi offline nejsou možné: vystavení potřebuje číslo ze zámku číselné řady a potvrzení má proběhnout s úplnou informací. Karta ve stavu „čeká na signál“ ukazuje délku nahrávky nebo náhled fotky bez přepisu (žádný lokální přepis v MVP).

Oproti ADR 0020 se mění úložiště (SQLite a soubory místo IndexedDB, které iOS u webové aplikace maže), přibývá čtvrtý typ položky (záznam) a odesílání na pozadí. Podstata (krátkodobá fronta, idempotence, žádné konflikty, protože poznámky a fotky jen přibývají a stav je událost s časem) zůstává.

## Considered Options

- IndexedDB outbox v PWA (ADR 0020): zamítnuto s PWA (ADR 0023).
- Vyřadit frontu a spoléhat na WhatsApp jako offline frontu (návrh C): zamítnuto, kanál je integrace po MVP a nativní fronta stojí pár dní.
- Plný offline (lokální databáze, CRDT): zamítnuto, náklad převýší přínos.
- Přepis na zařízení pro okamžitý náhled offline: ponechán jako experiment ve spiku S1 (dostupnost cs-CZ offline neověřená), v MVP ne.

## Consequences

- UI ukazuje počet neodeslaných položek a varuje při odhlášení s neodeslanou položkou.
- Limit 20 položek a 50 MB ve frontě; starší než 7 dní se nabídnou ke smazání.
- Maestro tok „záznam offline → karta po připojení“ je součást e2e.
