# Definice hotovo

Platí pro každý ticket, i když to ticket výslovně neopakuje. Ticket je hotový, až když platí všechno níže.

## Kód a testy
- Jedno PR, které jde samostatně mergnout a nasadit. CI je zelené.
- Testy jdou přes šev, který ticket jmenuje (spec #1, Testing Decisions), ne přes vnitřek modulu. Model je v testech fake; kvalitu modelu měří eval sada.
- Fake model je slepý (#1661): id ve volání nástroje musí být z promptu; zná-li ho test oprávněně, `BlindFake::knows($id, 'důvod')`; seznam `apps/api/tests/blind-fake-exceptions.json` se jen zkracuje, a kdo svůj soubor opraví, smaže ho ze seznamu.
- Tabulku testů u peněz a pevných hranic schválil zakladatel (ticket má štítek `needs-info`, dokud ji neschválí). Agent tabulku implementuje, nemění ji.
- Architektonické testy procházejí: zápis jen přes `Actions::run`, moduly jen přes rozhraní (ADR 0035).
- Test izolace firem prochází pro každou novou tabulku a akci: firma A proti ID firmy B dostane 404, RLS je zapnutá, cizí klíče v rámci firmy jsou složené (ADR 0038).
- Nový typ události má schéma payloadu bez osobních údajů a test proti seznamu zakázaných polí (ADR 0040).
- Peníze přes `DocumentTotals` a golden fixtures, nikdy vlastní výpočet (ADR 0039).
- Změna API se propsala do OpenAPI a vygenerovaného klienta v `packages/contracts` (ADR 0035).
- Migrace jsou dopředné a jdou spustit na prázdné i naplněné databázi.
- Nový nástroj parťáka má režimy, odvozenou třídu rizika a případ v eval sadě; změna promptu, nástroje nebo schématu má zelený eval; rozpočet schémat na request prochází (ADR 0041).
- Žádné porozumění jazyku v kódu podle `CLAUDE.md` (ADR 0041).
- Struktura kódu splňuje pravidla z `CLAUDE.md`: jedna odpovědnost na soubor (délka je jen signál), jednoduchost, varianty jako moduly v registru ve vlastních podsložkách, žádná duplicitní logika, anglické názvy.

## Chování
- Pojmy v kódu, UI a textech odpovídají `CONTEXT.md`.
- Parťák u zákazníka vždy řekne, že je AI, v první zprávě každého kanálu (ADR 0033).
- Pevné hranice platí: strop zpráv drží jen zprávy, které parťák zákazníkovi zahajuje sám (`initiated_by = assistant`), tiché hodiny (doba zpráv firmy) je a zprávu, kterou místo řemeslníka pustí dohoda (ADR 0051); odpověď zákazníkovi a zpráva na pokyn řemeslníka odejdou hned v kterémkoli kanálu (ADR 0041). Kdy zpráva odejde, počítá jen `SendTime`. Natvrdo platí jen ochrana proti zákazníkovi (zeď 22–06 pro zprávy, které parťák odesílá sám; řemeslníkovo výslovné „hned“ odejde i v noci; strop zahajovaných zpráv; parťák řekne, že je AI; zákazník nezmění pravidla, ceník ani cizí data). Peníze a závazky dělá parťák jen s povolenou oblastí, jinak se zeptá; slevy a vlastní pravidla parťáka jsou vždy na potvrzení (třída rizika, ADR 0041).
- Mlčení nikdy neznamená souhlas.
- Každá věc, kterou parťák udělal, je krok v deníku s původem.

## Mobil (u ticketů, které se mobilu týkají)
- Hlavní akce jde palcem jedné ruky a v rukavicích; nic není dostupné jen skrytým gestem.
- Velké systémové písmo nic nezkracuje a čtečka čte ve stejném pořadí jako oko.
- Bez signálu aplikace ukáže poslední data a lišta říká, že není online; v mobilu nic nečeká kromě krátkého opakování odpovědi z oznámení a rozběhnutého zápisu přerušeného výpadkem (ADR 0043). Každý požadavek nese idempotenční klíč z telefonu.
- iOS i Android, každý na skutečném zařízení aspoň jednou.

## Dokumentace
- Když ticket mění rozhodnutí, je k tomu ADR. Když zavádí nový pojem, je v `CONTEXT.md`.
