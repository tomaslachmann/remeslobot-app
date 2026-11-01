# Definice hotovo

Platí pro každý ticket, i když to ticket výslovně neopakuje. Ticket je hotový, až když platí všechno níže.

## Kód a testy
- Jedno PR, které jde samostatně mergnout a nasadit. CI je zelené.
- Testy jdou přes šev, který ticket jmenuje (spec #1, Testing Decisions), ne přes vnitřek modulu. Model je v testech fake; kvalitu modelu měří eval sada.
- Tabulku testů u peněz a pevných hranic schválil zakladatel (ticket má štítek `needs-info`, dokud ji neschválí). Agent tabulku implementuje, nemění ji.
- Architektonické testy procházejí: zápis jen přes `Actions::run`, moduly jen přes rozhraní (ADR 0035).
- Test izolace firem prochází pro každou novou tabulku a akci: firma A proti ID firmy B dostane 404, RLS je zapnutá, cizí klíče v rámci firmy jsou složené (ADR 0038).
- Nový typ události má schéma payloadu bez osobních údajů a test proti seznamu zakázaných polí (ADR 0040).
- Peníze přes `DocumentTotals` a golden fixtures, nikdy vlastní výpočet (ADR 0039).
- Změna API se propsala do OpenAPI a vygenerovaného klienta v `packages/contracts` (ADR 0035).
- Migrace jsou dopředné a jdou spustit na prázdné i naplněné databázi.

## Chování
- Pojmy v kódu, UI a textech odpovídají `CONTEXT.md`.
- Parťák u zákazníka vždy řekne, že je AI, v první zprávě každého kanálu (ADR 0033).
- Pevné hranice platí: tiché hodiny 8–18 u zákazníků, strop zpráv na zákazníka, peníze nikdy nepotvrdí sám, slevu, storno, doklad ani eskalaci dluhu neudělá sám.
- Mlčení nikdy neznamená souhlas.
- Každá věc, kterou parťák udělal, je krok v deníku s původem.

## Mobil (u ticketů, které se mobilu týkají)
- Hlavní akce jde palcem jedné ruky a v rukavicích; nic není dostupné jen skrytým gestem.
- Velké systémové písmo nic nezkracuje a čtečka čte ve stejném pořadí jako oko.
- Funguje bez signálu: akce se zařadí do fronty, ID generuje telefon, konflikt vrátí „zastaralé“.
- iOS i Android, každý na skutečném zařízení aspoň jednou.

## Dokumentace
- Když ticket mění rozhodnutí, je k tomu ADR. Když zavádí nový pojem, je v `CONTEXT.md`.
