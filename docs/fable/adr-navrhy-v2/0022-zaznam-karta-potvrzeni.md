---
status: superseded by ADR 0038
supersedes: část 0013 (pravidla pro `#[AiTool]`), část 0019 (rozsah diktátu)
---

# Záznam → Karta → potvrzení: AI a Hlídač zapisují jen do tabulky `cards`

Hlavní vstup aplikace je **Záznam** (`Capture`): hlas, fotka, text nebo obsah sdílený z jiné aplikace. Výstupem AI je **Karta** (`Card`): návrh jedné nebo více doménových akcí s vyplněnými vstupy (DTO), nejistotou po polích a nejvýš dvěma otázkami. Stejný objekt vytváří **Hlídač** z pravidel nad událostmi zakázky (ADR 0027). Karta se ukládá do tabulky `cards`; **nic jiného AI nezapisuje**, ani koncepty nabídek nebo dokladů. Potvrzení karty je akce `ExecuteCard`, která běží jako `Actor::user` toho, kdo ťukl: znovu zvaliduje každé DTO proti aktuálnímu schématu, vynutí allowlist akcí podle zdroje karty (karta z obsahu třetích stran smí jen `CreateCustomer`, `CreateJob`, `ScheduleAppointment`, `AddJobNote`, `DraftReply`; karta Hlídače jen zakázku své události), rozpustí reference `new:*` a v jedné transakci zavolá doménové akce (ADR 0013) s `idempotencyKey = card.id + index`. Vystavení dokladu a odeslání čehokoli zákazníkovi nejsou nikdy součástí karty: karta vede na náhled, kde je samostatné tlačítko; tyto akce nemají atribut `#[AiTool]` a architektonický test to hlídá.

Potvrzení je vždy ťuknutí člověka, nikdy hlas ani text. Karta se ukládá s verzemi (`card_revisions`) a rozhodnutím (`card_decisions`), aby šel měřit podíl karet potvrzených bez úpravy a stavět z oprav eval sadu.

Upřesňuje ADR 0007: „AI vytváří koncepty“ se mění na „AI vytváří karty; koncept vznikne až potvrzením jako akce uživatele“. Člověk dál potvrzuje vystavení a odeslání zvlášť.

## Considered Options

- AI vytváří koncepty přímo v doméně (`#[AiTool(draftOnly)]`, návrhy B, T2, C): zamítnuto, vznikají osiřelé koncepty, dvě cesty vzniku dokladu a u budoucích cizích klientů (MCP) plnění domény bez schválení.
- Karta jako pozastavené volání nástroje `Approvable` v konverzaci `laravel/ai` (T1): zamítnuto, váže kartu na konverzační tabulky balíčku a agentní smyčku; Hlídač a cizí klienti by potřebovali druhou cestu.
- Structured output bez uložení, UI volá akce samo (`navrh.md` 2.3): zamítnuto, karta by nešla měřit, vracet se k ní ani doručit pushem.

## Consequences

- Jedna tabulka a jedna akce pokrývají hlas, fotku, text, sdílení, pravidla i budoucí kanály a MCP klienty.
- Cena: u faktury z protokolu je jedno ťuknutí navíc (karta → náhled → Vystavit). Přijímáme.
- Výjimka: vlastní fotka řemeslníka je fakt a `AddJobPhoto` se provede hned jako akce uživatele; karta navrhuje jen přiřazení a položky.
- Feature test: po libovolném volání AI nástroje je diff všech tabulek kromě `cards`, `ai_calls`, `audit_log` prázdný.
- CONTEXT.md: přidat Záznam, Karta (Avoid: návrh, podnět, prompt, chat, task), zrušit Diktát.
