---
status: superseded by ADR 0042
---

# Krystalizace je balíček v TypeScriptu sdílený telefonem a Node gateway

Stabilizátor slotů, parser českých čísel a jednotek, fuzzy shoda lidí a položek ceníku a výpočet výměry jsou jeden balíček v TypeScriptu (`packages/krystalizace`), čistě funkční a bez I/O. Běží v mobilní aplikaci, když telefon umí česky rozpoznávat řeč (local-first), a v Node gateway, když přepis jde ze serveru. Laravel dostane až hotový blok jako command přes doménové akce a celkem, DPH a doklad počítá znovu deterministicky. I když zbytek logiky žije v PHP, tahle část musí běžet v telefonu, kde je jen JavaScript; v PHP by existovala dvakrát.

## Consequences

- Cache lidí a ceníku pro fuzzy shodu se synchronizuje do telefonu a do gateway z API.
- Šev 4 ze specu se testuje v TS (Vitest) nad proudem částečných přepisů, nezávisle na Laravelu.
