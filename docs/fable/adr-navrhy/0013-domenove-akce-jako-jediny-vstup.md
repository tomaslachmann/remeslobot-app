---
status: accepted, upřesněno ADR 0033 a 0035
---

# Doménové akce jsou jediný vstup pro zápis z UI, portálu i AI

Každá změna dat jde přes jednu třídu **akce** (`App\Domain\<Oblast>\Actions\IssueDocument`, `SendQuoteRevision`…). Akce má typovaný vstup (readonly DTO s validačními atributy), běží v jedné DB transakci, sama ověří oprávnění přes `Actor` (uživatel s rolí, zákazník přes odkaz do portálu, nebo AI jménem uživatele), zapíše **událost zakázky** a audit log a vrátí výsledek. Controller je jen tenký adaptér HTTP → akce. AI nástroj je jen jiný adaptér: registr nástrojů vznikne z akcí označených atributem `#[AiTool]` a JSON schema se generuje z DTO vstupu. Tím je ADR 0007 splněné konstrukcí, ne disciplínou: AI nemá jinou cestu k datům.

Pravidla:
- Akce označená `#[AiTool]` musí mít `draftOnly: true`, nebo být v allowlistu čtecích akcí. Vystavení dokladu, odeslání zákazníkovi a mazání atribut mít nesmí; architektonický test to hlídá.
- Každá akce přijímá volitelný `idempotencyKey`. Opakovaný požadavek se stejným klíčem vrátí původní výsledek (offline fronta, retry AI).
- Čtení jde přes **dotazy** (query objekty) se stejným `Actor`, ne přes Eloquent v controllerech.

## Considered Options

- Service třídy po oblastech (`InvoiceService::issue()`): zamítnuto, služby bobtnají v god classes (starý `ToolBridgeService` 5,2k ř.) a nedá se k nim přirozeně připnout schema pro AI.
- Samostatná tool vrstva pro AI: zamítnuto ADR 0007; starý systém měl dvě rozjeté sady handlerů.
- CQRS/event sourcing: zamítnuto, pro CRM jedné firmy je to zbytečná složitost. Události zakázky jsou jen záznam pro odvození stavu a timeline, ne zdroj pravdy všech dat.

## Consequences

- Oprávnění žijí na jednom místě (Policy volaná z akce), ne v 31 controllerech.
- Testy logiky jdou proti akcím bez HTTP; HTTP testy jen ověřují mapování a kódy.
- AI log = log volání akcí s `actor.kind = ai`, včetně vstupu a výsledku.
