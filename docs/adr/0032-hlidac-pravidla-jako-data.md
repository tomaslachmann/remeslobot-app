---
status: accepted
---

# Hlídač: pravidla jsou data každé firmy, vyhodnocuje je čistá funkce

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

Model pravidla nikdy nevyhodnocuje. Jen převede větu na strukturu pravidla a strukturu zpátky na větu, kterou řemeslník potvrdí, a píše texty zpráv. Na stejné úrovni rozsahu nikdy neplatí dvě protichůdná pravidla: nové staré nahradí až po potvrzení a staré se ukončí, nesmaže. Pravidlo, jehož kroky řemeslník třikrát v řadě zahodí, se samo vypne a parťák to řekne.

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
