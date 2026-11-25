---
status: accepted
---

# Krystalizace je strukturovaný výstup modelu po oknech a deterministický stabilizátor slotů v PHP

Řeč řemeslníka se přepisuje **jen na serveru**: telefon posílá audio přes tenkou gateway (ADR 0034) streamovanému přepisu a rozpoznávání v telefonu se nepoužívá. Na pauze v řeči (nejvýš každé 3 s, nejvýš 40 oken a 3 minuty na diktát) dostane model v režimu `dictation` (ADR 0041) finální segmenty přepisu s `segment_id`, předchozí blok se stavem slotů a kontext firmy s `id` položek ceníku a lidí. Vrátí **seznam změn slotů** ve strict schématu podle druhu věty, ne celý blok: první okno malé schéma `Router` nad registrovanými druhy, další okna schéma dané věty. Když model vrátí jiný druh věty, kód od dalšího okna přepne schéma a společné sloty ponechá. Okna jednoho diktátu se zpracovávají sériově podle `seq`, zastaralé okno se zahodí. POST okna vrací stav slotů synchronně, PHP nestreamuje. Tvar schémat a rozpočet unionů jsou v návrhu `docs/fable/system-nad-agentem.md` §3.

**Druh věty je modul.** Každý druh věty je samostatný modul za jedním rozhraním: schéma `<Veta>Delta`, pravidla nad hodnotou, převod hotového bloku na návrh a vlastní případy eval sady. Moduly se registrují v jednom registru a `Router` nabízí jen registrované druhy. Jádro (router, stabilizátor, okna, návrh) je obecné nad sloty a podle druhu věty se nevětví. Nový druh je nový modul a jeho registrace, jádro se nemění. Pilot má tři moduly: `Invoice` (faktura), `Item` (položka) a `Appointment` (termín); nabídka, zaměření s výměrou a zápisník přibudou po pilotu.

**Stabilizátor** (`App\Domain\Crystallization\Stabilizer`) je čistá funkce v PHP nad stavem slotů a změnou z okna:

- Slot je prázdný, kandidát, ztuhlý, nejasný, nebo zamčený (`CONTEXT.md`). Slot s hodnotou ztuhne, když beze změny přežije další okno; prázdný slot neztuhne nikdy.
- Ztuhlý slot se změní jen **opravou**, kterou model doloží odkazem na segment a rozsahem znaků; kód ověří, že segment existuje, přišel až po ztuhnutí, rozsah je uvnitř segmentu a nová hodnota je zároveň mezi změnami. Oprava mění právě jeden slot a nese předchozí hodnotu. Jinou změnu ztuhlého slotu kód zahodí a zapíše do tahu.
- Kód text nečte: normalizovat smí jen mezery a velikost písmen při porovnání citovaného rozsahu. Pravidla platí jen nad strukturovanou hodnotou (čas 0:00–5:59, čas v minulosti a množství ≤ 0 jsou nejasné sloty); patří modulu druhu věty, stabilizátor je jen volá.
- Nejasnost z modelu je nejasný slot; po domluvení z něj vznikne otázka. Zamčený slot (ťuknutí řemeslníka) kód nemění nikdy.
- Řádky mají stabilní `row_id` přidělené kódem; změna s neexistujícím `row_id` se zahodí.

**Peníze z ceníku, ne z řeči.** Model u položek ceníku vrací jen `polozka_id` a množství, nikdy částku, součet ani DPH. Řečená cena, která se liší od ceníku, je u diktátu položky ceníku vždy otázka, žádné pásmo věrohodnosti. Otázka na řečenou cenu i otázky termínu vznikají jako otázky nad blokem po konci diktátu (`blockQuestions`, #1147, #1162); K4 „vždy otázka“ platí jen u diktátu položky ceníku: ve faktuře se řečená cena jiná než ceník vezme bez otázky, platí jen pro tu fakturu (`origin: said`), řádek ji ukáže vedle ceny ceníku a potvrzením je schválení faktury (rozhodnutí zakladatele 18. 11. 2026, #1162: „Vzít 380 bez otázky a označit“). Vztah ceny k řádku (za jednotku, za řádek, nejasné) určuje jen pole modelu, nikdy předložky v textu. Jednotka je hodnota z pevného seznamu, který určí #123; běžné metry se nepoužívají. Náhled částek počítá PHP přes `DocumentTotals` (ADR 0039); výměru po pilotu `MeasurementTotals` se stejnými golden fixtures jen v PHP. Hotový blok jde vždy ke schválení jako návrh; faktura a nabídka s cenou chtějí podpis zařízení. Úzká výjimka (#1482, rozhodnutí orchestrátora k zakladatelovu „Zapsat a nechat potvrdit (Recommended)“): podklad bez dopadu ven, který zůstane nepotvrzený (volná položka z diktátu jako nepotvrzená položka ceníku), se zapíše hned při konci diktátu a ke schválení jde jen jeho potvrzení; hranici drží v kódu strop verdiktu (`VerdictCeiling::freeOnly()`), takže zápis projde jen jako volná akce.

**Degradace.** Po 40 oknech, nad měkkým rozpočtem firmy (100 Kč za LLM na kalendářní měsíc; nad tvrdým 300 Kč přejde firma do úsporného režimu; strop vlastní #117, podrobnosti navržený ADR 0030) a jako první škrt vize 10 se živost vypne a blok vznikne jen finálním průchodem po domluvení. Je to tentýž kód bez oken; stabilizátor se nepoužije, otázky zůstanou.

**Zbytkové riziko.** Kontrola opravy ověří jen to, že citovaný rozsah existuje a přišel po ztuhnutí, ne že jde opravdu o opravu. Model, který cituje náhodný pozdější segment, ztuhlý slot změní. Přijímáme to, protože oprava je v UI zvýrazněná s předchozí hodnotou, eval opravy ji měří a blok jde vždy ke schválení.

## Considered Options

- Balíček v TypeScriptu s parserem českých čísel a jednotek, fuzzy shodou a stavovým automatem (ADR 0037): zamítnuto, je to ručně psané porozumění češtině a bez rozpoznávání v telefonu nemá důvod běžet v mobilu.
- Každé okno vrací celý blok: zamítnuto, `null` by znamenalo zároveň „beze změny“ i „smazáno“ a sloty by blikaly.
- Rozpoznávání řeči v telefonu jako záloha bez signálu: zamítnuto, jedna cesta znamená jedny testy a nápovědu jmen a položek ceníku umí jen serverový přepis; aplikace je online (ADR 0043).
- Pásmo věrohodnosti řečené ceny proti ceníku: zamítnuto, u položky ceníku vždy otázka.
- Jádro s větvením podle druhu věty: zamítnuto, každý další druh by měnil stabilizátor a jeho testy.

## Consequences

- Nahrazuje ADR 0037. Balíček `packages/krystalizace` padá a s ním synchronizace ceníku a lidí do telefonu a gateway.
- Z práce na parseru (PR #93) se přebírají stavy slotu, oprava s předchozí hodnotou, minuty na tisíciny hodiny a 86 vět s tabulkou peněz jako první případy eval sady. Výklad předložek a holých částek se přesouvá z kódu do promptu a evalu.
- Šev 4 ze specu se testuje v PHP nad posloupností změn (tabulkové a property testy stabilizátoru) a eval sadou krystalizace, ne nad přepisy.
- Pilot podle vize (10) a rozhodnutí zakladatele 2. 11. 2026 zahrnuje tři věty (faktura, položka, termín), každou jako modul (#106).
- Provider přepisu je v navrženém ADR 0026; gateway a telefon sdílejí jedno rozhraní streamovaného přepisu.
