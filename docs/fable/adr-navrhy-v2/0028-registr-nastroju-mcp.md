---
status: rejected (ADR 0041)
supersedes: část 0013 (tvar registru nástrojů)
---

# Registr AI nástrojů má tvar MCP a vzniká z doménových akcí; vlastní asistent ho volá v procesu, veřejný endpoint až po MVP

Doménové akce a dotazy označené `#[AiTool(kind: Query|Propose, name: 'oblast.operace')]` tvoří jediný registr nástrojů (`ToolRegistry`, cache v `bootstrap/cache`). Kanonická podoba registru je MCP `tools/list` (spec 2026-07-28): název, `inputSchema` z DTO akce, anotace (`readOnlyHint`, `idempotentHint`), `outputSchema`, verze akce v `_meta`. Implementace jsou tool třídy `laravel/mcp` 1.1.2 (first-party, cílí na aktuální revizi spec, testovací helpery `Server::tool()->assertOk()`, MCP Inspector přes `Mcp::local`). **Vlastní asistent** (`laravel/ai` 1.3) dostává tytéž nástroje přes tenký adaptér `ActionTool implements Laravel\Ai\Contracts\Tool`, tedy obyčejné volání PHP metod ve stejném procesu, pod stejným `CompanyContext` a transakcí. Žádné interní volání přes HTTP ani protokol.

Dva druhy nástrojů: **dotaz** (`Query`) volá akci s `Actor::ai(user, membership, cardId)` v transakci `READ ONLY` a vrací jen to, co by uživatel viděl (člen bez cen); **návrh** (`Propose`) má stejné JSON schema jako DTO cílové akce, ale akci nevolá: zvaliduje vstup a zapíše do `cards` (ADR 0022). Vystavení, odeslání, mazání, platby předplatného, nastavení a členové atribut nemají; architektonický test to hlídá pozitivně (seznam zakázaných akcí není v `tools/list`). Jedno schema z DTO slouží FormRequestu/OpenAPI, MCP `inputSchema`, structured outputu i formuláři v aplikaci. `tools.json` (výstup `tools/list` pro vlastníka a pro člena) je commitovaný kontrakt vedle `openapi.json`; CI regeneruje a vyžaduje nulový diff; schema se mění jen aditivně, breaking změna = nový název nástroje.

**Veřejný endpoint** `Mcp::web('/mcp')` za Passportem (OAuth 2.1, PRM, PKCE, audience endpointu, firma odvozená z tokenu → členství, nikdy z argumentů) je **první nebo druhá aktualizace po MVP**: řemeslník si pak může připojit vlastní Claude nebo ChatGPT a dostane přesně stejné hranice jako aplikace (jen dotazy a karty, potvrzení jen v aplikaci). Do MVP nepatří: OAuth server, souhlasová obrazovka a správa klientů jsou ~2 týdny bez uživatele, který to dnes chce.

## Considered Options

- Vlastní tool vrstva pro AI oddělená od akcí: zamítnuto ADR 0007 a auditem (dvě sady handlerů, 29k řádků).
- Interní volání přes MCP protokol po loopbacku: zamítnuto; spike T3 ukázal, že režie je pod 1 ms, ale FPM by držel dva sloty na tah, potřeboval vlastní token a výpadek endpointu by shodil i interního asistenta. Protokol je pro hranici důvěry, ne pro vnitřek monolitu.
- Samostatný Node AI runtime (T2): zamítnuto T2 samotným; výjimka jen pro případnou hlasovou bránu podle měření S1.
- Veřejný MCP endpoint od fáze 0 („MCP-first“ doslova): zamítnuto, předčasné.
- Čtecí nástroje vůbec, vše v promptu (ADR 0019): zamítnuto nad ~300 zákazníků; v MVP kombinace kontext v promptu + nástroje max 3 kroky.

## Consequences

- `laravel/mcp` i `laravel/ai` jsou v composeru od fáze 0; tool třídy a `tools.json` vznikají s první akcí.
- Test izolace se rozšiřuje: každý nástroj volaný jako firma A s ID firmy B vrátí `isError` nebo prázdný výsledek.
- Po MVP: Passport 13, `Mcp::oauthRoutes()`, DCR pod throttlem, později CIMD a scopes `read`/`propose`, až je balíček podporuje.
- Cizí klient může v nejhorším případě zaplevelit frontu karet: limit 50 otevřených karet na firmu, zdroj (`mcp_client:<název>`) na kartě vidět.
