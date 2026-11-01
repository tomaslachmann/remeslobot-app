# Zadání: technické návrhy, jak postavit AI-first Remeslobota

## Cíl uživatele (doslova)

„Chtěl bych, aby tohle nebyl další SaaS, ale něco, co řemeslníkovi vyrazí doslova dech, prostě AI first systém, co člověk nepotřebuje hodiny návodu.“

## Co už existuje

Kontext a pořadí čtení je stejné jako v `docs/fable/ai-first/zadani.md`. Přečti si ho celé, včetně hranic.

Souběžně vznikají tři **produktové** návrhy, které řeší, *co* má AI-first Remeslobot dělat:
- **A:** hlas a karta k potvrzení,
- **B:** proaktivní fronta „co dál“,
- **C:** kanály jako WhatsApp, SMS nebo e-mail.

Tvůj úkol je **technický: jak to postavit**. Řešení má unést všechny tři režimy:
1. vstup z hlasu, fotky, textu a přeposlané zprávy → koncept k potvrzení,
2. proaktivní návrhy z událostí,
3. budoucí další kanály.

## Výstup

Jeden soubor `docs/fable/ai-first/<tvuj-nazev>.md`, česky:

1. **Architektura v jednom diagramu (mermaid):** kde běží agent, jak volá doménové akce (ADR 0007, návrh ADR 0013) a kde žije stav konverzace.
2. **Runtime a knihovny** s ověřenými verzemi a hlavní zamítnutou alternativou. Například `laravel/ai`, vlastní smyčka nad API poskytovatele, TS agent SDK, MCP.
3. **Nástroje:** jak vzniknou z doménových akcí, jak se verzují a jak se hlídá, že AI nesmí vystavit ani odeslat.
4. **Kontext a paměť firmy:** co model dostane do promptu, jak se hledá (zákazníci, uložené položky, ceny) a jak se drží izolace firem (RLS, ADR 0011).
5. **Vstupy:**
   - přepis řeči (batch i streaming),
   - fotky a vision,
   - příchozí zprávy,
   - latence od puštění tlačítka po kartu na obrazovce, s cílem a měřením.
6. **Proaktivní běh:** spouštěče z `job_events`, fronty a idempotence a jak se zabrání spamu i nákladům.
7. **Eval a testy:**
   - eval sada jako test v CI (jak se staví, kolik stojí běh, prahy),
   - deterministické testy bez sítě (fake provider),
   - regresní sada z reálných oprav uživatelů.
8. **Bezpečnost:** prompt injection z obsahu od zákazníků, audit log AI, limity nákladů na firmu, výpadek poskytovatele a přepnutí na jiného.
9. **Provoz a náklady:** poskytovatelé v EU, odhad nákladů na firmu za měsíc s ověřenými cenami a co se stane při 10× víc uživatelích.
10. **Dopad na `docs/fable/navrh.md`, ADR a plán fází:** co se mění. Navrhni nové ADR jako text v sekci dokumentu, ne jako soubory.
11. **Spike:** co jsi ověřil a co je potřeba ověřit jako první.
12. **Nesouhlas** se vstupy.

Platí stejné hranice jako v `zadani.md`: žádný produkční kód, měníš jen svůj výstupní soubor, ceny a verze ověřuješ v primárních zdrojích a myslíš na to, že to staví jeden vývojář.
