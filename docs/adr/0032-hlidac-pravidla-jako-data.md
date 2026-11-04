---
status: superseded by ADR 0044 (z části, viz poznámka pod nadpisem)
---

# Hlídač: pravidla jsou data každé firmy, vyhodnocuje je čistá funkce

> **Nahrazeno ADR 0044** (proaktivita je myšlení parťáka) v jádru: katalog pravidel chování (signál → podmínka → akce) nevzniká, „tohle zatím neumím hlídat“ parťák neříká a zametač nahrazuje porada. Kdy se ozvat, rozhoduje parťák v myslícím tahu.
>
> Z tohoto ADR platí dál (ADR 0044, Consequences):
> - dohody s rozsahem (konkrétnější vyhrává),
> - neměnné verze s původem a potvrzením (`rule_versions`, `EXCLUDE` na stejné úrovni),
> - kanonická věta kódem,
> - pravidla ticha jako stráže a test ticha v CI,
> - idempotence,
> - samovypnutí po třech zahozených krocích, teď jen u volné dohody, kterou následuje model; vynucené druhy se samy nevypnou (rozhodnutí zakladatele 4. 11. 2026: „Ponechat“ a „Jen volné věty (Doporučeno)“, #433).

Proaktivita parťáka nestojí na pravidlech napsaných v kódu (navržený ADR 0027), ale na **pravidlech jako datech** každé firmy. Kód zná jen stavební kameny: signál (událost, uplynulý čas, stav), podmínku s ověřením reality, doménovou akci, rozsah a samostatnost. Konkrétní pravidlo („nabídky urguj po pěti dnech“, „tchánovi nikdy nepřipomínej“) je záznam s původem. Vzniká ze šablony oboru, z věty řemeslníka, nebo z návrhu parťáka, a platí vždy až po potvrzení řemeslníkem. Nechceme přidávat pravidla natvrdo pro každý obor a každý zvyk; řemeslníci se liší a pravidlo, které nejde změnit větou, je pro ně formulář navíc.

Vyhodnocení je deterministické a testovatelné:

```
signál → pravidla podle rozsahu (konkrétnější vyhrává: zakázka > člověk > skupina > role > firma)
       → podmínka + ověření reality
       → doménová akce
       → pevné hranice (můžou akci jen zastavit)
       → samostatnost (návrh, nebo krok)
       → krok do deníku
```

Pravidlo je typovaný strom z **pevného verzovaného katalogu** stavebních kamenů (signál, podmínky nad fakty s typovanými operátory a omezenou hloubkou, akce s parametry, rozsah). Co v katalogu není, pravidlem být nemůže a parťák řekne „tohle zatím neumím hlídat“. Model pravidla nikdy nevyhodnocuje. Převede větu na strukturu tak, že vyplní JSON Schema vygenerované z katalogu, a server ji validuje. **Větu k potvrzení skládá kód ze šablony katalogu**, ne model, protože řemeslník musí potvrdit přesně to, co poběží; model ji smí jen stylisticky učesat a kanonické znění zůstává pod ní. Model dál píše texty zpráv.

Každá změna pravidla je nová neměnná verze (`rule_versions` s `catalog_version`, původem, potvrzením a `valid_during`). Na stejné úrovni rozsahu nikdy neplatí dvě protichůdná pravidla: hlídá to `EXCLUDE` nad (firma, signál, akce, rozsah) a překryvem platnosti. Nové pravidlo staré nahradí až po potvrzení a staré se ukončí, nesmaže. Krok v deníku odkazuje na verzi pravidla, podle které parťák jednal. Změna katalogu má upcaster pro existující verze a test ticha běží pro každou verzi katalogu; protože je prostor pravidel konečný a typovaný, generuje test i náhodná pravidla z katalogu. Pravidlo, jehož kroky řemeslník třikrát v řadě zahodí, se samo vypne a parťák to řekne.

**Zametač** jednou denně projde, co žádné pravidlo nepokrývá, a navrhne jednorázový návrh, vždy na úrovni „zeptá se“. Když řemeslník stejný typ návrhu třikrát přijme, parťák nabídne udělat z něj pravidlo.

Z ADR 0027 zůstává: pravidla ticha (denní strop, cooldown, priority, pracovní doba), test ticha v CI a idempotence podle spouštěcí události.

## Considered Options

- Pravidla jako třídy v kódu s parametry per firma (ADR 0027): zamítnuto, každé nové pravidlo je release a řemeslník si nemůže říct vlastní.
- LLM agent, který firmu „sleduje“ a rozhoduje sám: zamítnuto, nepředvídatelné, netestovatelné a drahé.
- Volné štítky lidí pro rozsah: zamítnuto, řemeslník by je musel udržovat. Skupiny jsou jen vypočítané (stálý a nový zákazník).

## Consequences

- Nahrazuje navržený ADR 0027 (`docs/fable/adr-navrhy-v2/0027-hlidac-pravidla-nad-udalostmi.md`).
- Šablony oborů jsou data, ne kód; nový obor je nová sada šablon.
- Test ticha musí běžet nad šablonami i nad náhodně generovanými pravidly.
