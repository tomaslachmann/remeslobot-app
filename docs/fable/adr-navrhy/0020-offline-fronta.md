---
status: superseded by ADR 0043
---

# Offline režim: čtení dneška z cache a fronta tří typů zápisů

Realizace Q22. Offline čtení: TanStack Query `persistQueryClient` do IndexedDB pro dotaz „dnešek“ (termíny dneška a zítřka s jejich zakázkami, zákazníky a místy realizace). Offline zápis jen přes **outbox** v IndexedDB pro tři operace: přidat poznámku, přidat fotku, změnit stav zakázky (ruční přepis). Každá položka má klientský `idempotencyKey` (UUID v7) a čas vzniku; server ji zpracuje jako běžnou doménovou akci (ADR 0013) a duplicitu pozná podle klíče. Konflikty nevznikají: poznámky a fotky jen přibývají a ruční změna stavu je událost s časem vzniku.

Fronta se odesílá při startu aplikace, při události `online` a při návratu do popředí. Na Background Sync API se nespoléháme, protože ho Safari nepodporuje.

## Considered Options

- Plný offline (CRDT, lokální databáze): zamítnuto, náklad převýší přínos.
- Offline nabídky a faktury: zamítnuto, vystavení potřebuje atomické číslo ze serveru.

## Consequences

- UI ukazuje počet neodeslaných položek a nic neschovává.
- iOS může smazat úložiště webové aplikace, kterou uživatel dlouho neotevřel; fronta je proto krátkodobá pojistka, ne úložiště.
