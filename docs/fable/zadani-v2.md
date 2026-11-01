# Zadání: návrh v2, AI-first Remeslobot celý rozvinutý

## Cíl

Z doporučené skladby v `docs/fable/ai-first/porovnani.md` udělej **jeden úplný a soudržný návrh** relaunche Remeslobota. Nahradí `docs/fable/navrh.md` jako podklad pro grilling a následně pro GitHub Issues. Je to návrh, ne implementace.

## Postoje uživatele (závazné, pokud je výslovně nezpochybníš a nezdůvodníš)

Celé jsou v `docs/fable/ai-first/postoje-uzivatele.md`:
- Odlišit se, nestavět „další CRM“. Budoucnost je AI asistent.
- Nesmí to potřebovat hodiny návodu. Má to řemeslníkovi „vyrazit dech“.
- Kanály (WhatsApp a další) jsou integrace, ne hlavní produkt.
- Nativní aplikace hned, ne PWA.
- Přijato: N1 (stav úhrady oddělený od stavu zakázky, ADR 0014), N2 (přihlášení kódem, Apple až s nativní aplikací, ADR 0017), N4 (fáze 7 oddělitelná). **N2 a N4 jsou ale v rozporu s novými vstupy:**
  - N2 kvůli nativní aplikaci a App Store guideline 4.8,
  - N4 kvůli tomu, že AI je jádro.

  Navrhni, jak je přerozhodnout.

## Doporučená skladba (výchozí bod)

- **Směr a forma:** `otevreny-navrh.md`. Asistent jako rozhraní nad doménou, nativní Expo, onboarding z fotky faktury.
- **Interakce:** karty z `a-hlas-a-karta.md`.
- **Proaktivita:** hlídač a fronta „Co dál“ z `b-proaktivni-pilot.md`.
- **Technika:** `t3-mcp-first.md` + `t1-agent-v-laravelu.md`. Registr nástrojů ve tvaru MCP, volání v procesu přes `laravel/ai`, veřejný MCP endpoint až po MVP.
- **Kanály:** z `c-kanaly-remeslnika.md`, až po MVP.
- **Node služba:** nestavět, dokud ji neodůvodní měření (`t2-samostatny-ai-runtime.md`).

## Přečti si

Vše v `docs/fable/ai-first/`, dále `docs/fable/navrh.md`, `docs/fable/adr-navrhy/`, `docs/fable/brief.md` (původních 9 bodů výstupu), `docs/grilling/rozhodnuti.md`, `CONTEXT.md`, `docs/adr/`, `docs/research/` a `audit/remeslobot-audit.html`.

## Výstup

1. **`docs/fable/navrh-v2.md`** (česky) pokrývá body 1–9 z `brief.md` a navíc:
   - **zážitek řemeslníka:** den 1, den 30 a klíčové momenty krok za krokem,
   - **princip interakce:** záznam → karta → potvrzení, fronta „Co dál“, oprava chyb AI, kde zůstávají ruční formuláře,
   - **AI vrstva:**
     - registr nástrojů a co smí AI (ADR 0007),
     - kontext firmy a hlídač z pravidel,
     - eval sada v CI a limity nákladů,
     - prompt injection,
     - poskytovatelé v EU a náklady na firmu,
   - **nativní klient:**
     - Expo a jeho verze,
     - sdílení do aplikace, push, mikrofon, offline,
     - přihlášení a App Store 4.8,
     - předplatné a pravidla App Store (3.1.1/3.1.3), vydávání a CI pro mobil,
     - co zůstává na webu (portál, profil, widget, případně kancelářský pohled),
   - **sjednocený plán fází až po MVP** jako milníky pro GitHub Issues, se spiky na začátku (čeština a čísla, Wizard of Oz se 3 řemeslníky, eval LLM, Expo),
   - **rozhodnutí k přijetí:** seznam bodů, které musí rozhodnout uživatel, každý s doporučením,
   - **změny oproti dosavadním rozhodnutím:** tabulka Q/S/ADR/N → co se mění a proč.
2. **ADR návrhy** ve stavu `proposed` do `docs/fable/adr-navrhy-v2/`, ve formátu jako v `docs/adr/`, číslované od 0022. U existujících návrhů 0010–0021, které se mění, napiš nové ADR s „nahrazuje 00xx“. Staré soubory nepřepisuj.
3. **Konflikty mezi sedmi návrhy** rozhodni a zdůvodni. Například: co AI smí zapsat, Mistral vs. Claude na Bedrocku, streaming vs. hotová karta, pojmy Karta/Návrh/Záznam/Podnět vs. Koncept z CONTEXT.md. Kde jde rozhodnout až spikem, napiš, co přesně spike měří a jaký práh rozhoduje.

## Hranice

- Nepiš produkční kód. Spike jen do scratch adresáře mimo repo a uveď, co ověřil.
- Měň jen `docs/fable/navrh-v2.md` a soubory v `docs/fable/adr-navrhy-v2/`. Neměň `CONTEXT.md`, `docs/adr/`, `docs/grilling/`, ostatní soubory v `docs/fable/` ani staré repozitáře.
- Žádné commity, push ani issues.
- Fakta, verze a ceny ověřuj v primárních zdrojích. Neověřené označ. Návrhy si v několika bodech odporují (např. čeština ve Voxtral 3), proto takové body ověř sám.
- Ber v úvahu, že to staví jeden vývojář s AI agenty.
