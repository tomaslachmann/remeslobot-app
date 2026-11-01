# Otevřené zadání: AI-first Remeslobot

## Cíl uživatele (doslova)

„Chtěl bych, aby tohle nebyl další SaaS, ale něco, co řemeslníkovi vyrazí doslova dech, prostě AI first systém, co člověk nepotřebuje hodiny návodu.“

## Úkol

Směr nikdo nepředepisuje, vymysli ho sám. Rozhodni, **co** má Remeslobot být a dělat, a **jak** ho postavit tak, aby to zvládl jeden vývojář s AI agenty. Klidně zpochybni cokoli z dosavadní práce, včetně toho, jestli je správná sama forma (aplikace, PWA, kanály, něco jiného).

## Vstupy

Jsou to podklady, ne zadání směru:
- `CONTEXT.md`
- `docs/grilling/rozhodnuti.md`
- `docs/adr/`
- `docs/research/01-konkurence-a-ux.md` a `02-stack-a-framework.md`
- `audit/remeslobot-audit.html`, kde je popsané, co se se starým AI pokazilo
- `docs/fable/navrh.md` a `docs/fable/adr-navrhy/`, technický návrh, který bral AI jako doplněk v pozdní fázi.

Ostatní soubory v `docs/fable/ai-first/` **nečti**. Píší je jiní agenti a tvůj návrh má být nezávislý.

## Výstup

Jeden soubor `docs/fable/ai-first/otevreny-navrh.md`, česky. Strukturu zvol sám, ale musí z něj být jasné:
- co řemeslník zažije,
- proč mu to „vyrazí dech“ oproti konkurenci,
- jak se to postaví (architektura, stack, AI poskytovatelé v EU, náklady na firmu za měsíc),
- jak se ověřuje kvalita,
- jaký je plán až po MVP,
- co se mění oproti dosavadním rozhodnutím a ADR, a proč.

## Hranice

- Nepiš produkční kód. Spike jen do scratch adresáře mimo repo a uveď, co ověřil.
- Měň jen svůj výstupní soubor. Žádné commity, push ani issues.
- Fakta, verze a ceny ověřuj v primárních zdrojích. Neověřené označ.
