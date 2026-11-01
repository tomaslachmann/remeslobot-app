# Zadání: AI-first návrhy Remeslobota

## Cíl uživatele (doslova)

„Chtěl bych, aby tohle nebyl další SaaS, ale něco, co řemeslníkovi vyrazí doslova dech, prostě AI first systém, co člověk nepotřebuje hodiny návodu.“

## Kontext

Remeslobot je česká aplikace pro řemeslníky. Primární persona je OSVČ na mobilu, rozšíření pro malé firmy. Pokrývá zakázky od poptávky po zaplacenou fakturu. Prošla auditem, researchem a grillingem a existuje technický návrh relaunche: `docs/fable/navrh.md` a ADR návrhy v `docs/fable/adr-navrhy/`.

Ten návrh bral AI jako úzký diktát v pozdní, oddělitelné fázi 7. Uživatel to teď mění: AI má být jádro produktu, ne doplněk.

Už přijato:
- N1: stav úhrady je oddělený od stavu zakázky (ADR 0014),
- N2: přihlášení kódem, Apple až s nativní aplikací (ADR 0017),
- N4: fáze 7 je oddělitelná. **AI-first návrh to může zpochybnit.**

## Přečti si

1. `docs/fable/navrh.md` a `docs/fable/adr-navrhy/*`
2. `docs/grilling/rozhodnuti.md` (Q1–Q42, S1–S6)
3. `CONTEXT.md`, kde je slovník domény. Názvy používej odtud.
4. `docs/adr/0001–0009`, hlavně 0007 (AI jen přes doménové akce, vytváří koncepty, nic sama nevystavuje ani neodesílá).
5. `docs/research/01-konkurence-a-ux.md` (KALKULite už má hlasový diktát) a `02-stack-a-framework.md`
6. `audit/remeslobot-audit.html`, sekce o AI. Ukazuje, jak vypadaly 4 generace starého asistenta a co se nemá opakovat.

## Výstup

Jeden soubor `docs/fable/ai-first/<tvuj-nazev>.md`, česky, se strukturou:

1. **Vize v jednom odstavci:** jak se Remeslobot cítí v ruce v den 1 a v den 30.
2. **6–10 klíčových momentů.** U každého konkrétní scénář řemeslníka krok za krokem: co řekne nebo udělá, co systém vrátí, kolik ťuknutí to stojí a jak to dnes řeší konkurence.
3. **Princip interakce:** co je hlavní obrazovka, kde zůstávají formuláře, jak vypadá potvrzení a jak se opravuje chyba AI.
4. **Dopad na architekturu** navrženou v `navrh.md`: co platí, co se mění, co přibývá. Pokryj:
   - nástroje z doménových akcí,
   - kontext a paměť firmy,
   - zpracování fotek a příchozích zpráv,
   - latenci a streaming,
   - offline.
5. **AI stack:** poskytovatelé a modely pro přepis řeči, LLM a vision, zpracování v EU, a **odhad nákladů na firmu za měsíc** při typickém používání. Ceny musí být ověřené v primárních zdrojích k dnešku.
6. **Kvalita a bezpečnost:**
   - eval sada jako test v CI,
   - prompt injection z obsahu od zákazníků,
   - limity nákladů,
   - co AI nikdy nesmí.
7. **Změny rozhodnutí:** které Q/S/ADR/N mění, a proč.
8. **Plán fází až po MVP** jako milníky pro GitHub Issues. Co se vyřadí, aby to stihl jeden vývojář s agenty.
9. **Největší rizika a co ověřit spikem jako první.**
10. **Nesouhlas** s čímkoli ve vstupech.

## Hranice

- Nepiš produkční kód. Spike jen do vlastního scratch adresáře, mimo repo, a ve výstupu uveď, co ověřil.
- Neměň žádné jiné soubory v repu, jen svůj výstupní soubor.
- Žádné commity, push ani issues.
- Fakta, verze a ceny ověřuj v primárních zdrojích (dokumentace, ceníky), nehádej z paměti. Neověřené označ.
- Drž se ADR 0007 (člověk potvrzuje vystavení a odeslání), pokud ho výslovně nezpochybníš v sekci Nesouhlas.
- Návrh má být odvážný a konkrétní, ne seznam buzzwordů. Ber v úvahu, že jde o jednoho vývojáře.
