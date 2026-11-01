# Brief pro Fable: návrh relaunche Remeslobota

## Cíl

Navrhni, jak Remeslobot postavit znovu: stack, architekturu, datový model, strukturu monorepa a plán fází až po MVP. Výstup je **návrh k dalšímu grillingu**, ne implementace. Nepiš produkční kód.

## Co je Remeslobot a proč přepis

Česká SaaS aplikace pro řemeslníky (primárně OSVČ na mobilu, rozšíření pro malé firmy): zakázky od poptávky po zaplacenou fakturu. Vznikla loni s ChatGPT a dopadla jako přeinženýrovaný mess:
- 5 repozitářů a ~40 % mrtvého kódu,
- 4 generace AI asistenta,
- nefunkční testy, migrace, které se spouštějí jen zčásti,
- spousta drobných chyb a neintuitivní UX.

Backend běží na PHP 8.4 + Apache mod_php, a to je zranitelné vůči php2shell (CVE-2026-109618/9, opraveno v 8.5.12 / 8.4.27). Aplikace teď nikde neběží. Cíl je **perfektní stav**, ne „solidní“.

## Přečti si (v tomto pořadí)

1. `docs/grilling/rozhodnuti.md` obsahuje všechna produktová rozhodnutí (Q1–Q42, S1–S6) a výchozí předpoklady. **Je závazný.**
2. `CONTEXT.md` je slovník domény. Názvy v kódu ber odtud.
3. `docs/adr/0001–0009` jsou architektonická rozhodnutí. 0008 je jen `proposed`.
4. `docs/research/02-stack-a-framework.md` je research stacku. Je to vstup, ne rozhodnutí. Laravel 13, php-fpm 8.5 + Caddy, PostgreSQL 18, React SPA + Scramble/openapi-typescript, shadcn na Base UI a pnpm monorepo jsou doporučení, která můžeš zpochybnit.
5. `docs/research/01-konkurence-a-ux.md` je research konkurence a UX vzorů.
6. Audit starého systému: `audit/remeslobot-audit.html` (live vs dead kód, katalog endpointů, co je špatně a co dobře).
7. Starý kód jen čti, neměň ho: `backend/`, `remeslobot-php/`, `standa-web/`, `web/`, `deploy/`.

## Co chci ve výstupu

Zapiš do `docs/fable/navrh.md` (česky):

1. **Stack** s odůvodněním: framework, verze PHP a SAPI (nebo argument pro jiný jazyk), DB, frontend, PWA a offline, auth (Google, Apple, e-mail), e-maily, push, AI poskytovatel pro diktát, hosting v EU, CI/CD. Ke každé volbě uveď hlavní zamítnutou alternativu.
2. **Architektura:** moduly mapované na oblasti z `CONTEXT.md` a jejich hranice. Popiš, jak se podle ADR 0007 realizují doménové akce volatelné z UI i z AI, kde žijí oprávnění (vlastník/člen, portál) a jak se odvozuje stav zakázky z událostí (ADR 0002).
3. **Datový model:** hlavní tabulky a vztahy (stačí mermaid ER). Zvlášť popiš neměnnost a číslování dokladů (ADR 0003), platby (ADR 0004), revize (ADR 0006) a multi-tenancy.
4. **Struktura monorepa** a hranice balíčků, včetně generovaného API klienta.
5. **Co převzít ze starého kódu.** Konkrétní soubory (ISDOC, QR/SPD, ARES, PDF, texty), každý s ověřením, že dnes skutečně funguje. Neber za bernou minci tvrzení z auditu.
6. **Testovací strategie** a CI. Každý ticket má mít TDD tam, kde je logika, a zelené CI.
7. **Plán fází až po MVP** (milníky pro GitHub Issues). První fáze má být „walking skeleton“ nasaditelný do EU.
8. **Rizika a otevřené otázky.**
9. **Nesouhlas:** kde si myslíš, že rozhodnutí z grillingu nebo ADR jsou špatně, a proč. Nevynechávej to.

Nové architektonické volby navrhni jako ADR ve stavu `proposed` do `docs/fable/adr-navrhy/` (formát jako v `docs/adr/`). Do `CONTEXT.md` ani `docs/adr/` nezasahuj.

## Hranice

- Bez produkčního kódu a bez změn ve starých repozitářích. Žádné commity, push ani zakládání issues.
- Prototyp nebo spike jen tehdy, když bez něj nejde rozhodnout. Dej ho do scratch adresáře a ve výstupu uveď, co ověřil.
- Fakta ověřuj v primárních zdrojích (dokumentace, changelogy). Neodhaduj verze z paměti.

## Hotovo, když

`docs/fable/navrh.md` pokrývá body 1–9, ADR návrhy leží v `docs/fable/adr-navrhy/` a závěrečná zpráva shrne 5 nejdůležitějších voleb a všechny body nesouhlasu.
