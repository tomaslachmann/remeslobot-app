---
status: accepted
---

# Dohody řídí chování Báry: aktivita, samostatnost a komunikace

Rozhodl zakladatel 27. 12. 2026 (epik #2533; scénáře v `docs/architektura/dohody-scenare.md`). Upřesňuje ADR 0044 v části o dohodách jako oprávněních. Popisuje cílový stav; zavádí se po etapách a do té doby platí dnešní kód.

## Kontext

Dohody jsou oprávnění (ADR 0044, dodatek 5. 12. 2026). Kód je ale čte na několika místech a každé po svém: brána přes `AreaPermissions`, fronta odchozích zpráv přes `CustomerStop`, karty přes `AnswerCardByAgreement`, oznámení řemeslníkovi skoro vůbec. Z toho plynou tři díry:

- Všechny vynucené druhy míří na zákazníka nebo na čas. „Tohle mi neříkej“ nebo „tohle vůbec nedělej“ skončí jako volná věta, kterou kód nečte. V úsporném režimu, kde se model nevolá, taková dohoda neplatí.
- Úroveň samostatnosti „sama“ (`alone`) míchala dvě otázky: jestli smí Bára jednat bez ptaní a jestli o tom má říct. Respektovala ji jen dvě oznámení.
- Co Bára dělá sama od sebe (měsíční balík pro účetní, týdenní shrnutí), nejde dohodou vypnout. Koncept nabídky balíku (#2503) to řešil skokem přes myšlení modelu.

Zásada zakladatele, doslova: „dohody jsou autorizace pro báru na všechny tooly atd“.

## Rozhodnutí

Odpovědi zakladatele 27. 12. 2026 doslova:

1. K samostatnosti a komunikaci: „Dvě úrovně + komunikace (Recommended)“.
2. K tomu, že chybějící dohoda o aktivitě znamená vypnuto, k výjimkám z „neruš“, k nejistému rozsahu a k oknu pro push až po pilotu: „Ano, dopsat a založit tikety (Recommended)“.
3. K otázce, co s konceptem #2503: „Nechat otevřený, přepracovat (Recommended)“.
4. Dříve k větě, kterou Bára nezatřídí do struktury: „Uložit a říct to (Recommended)“. K úrovni „sama“: „Nemá provést a oznámit co udělala?“

### Tři dimenze

Každá dohoda odpovídá na jednu ze tří nezávislých otázek. Každá dimenze má vlastní druh dohody ve stejném úložišti (`rules`, `rule_versions`).

| Dimenze | Otázka | Druh | Hodnoty | Bez dohody |
|---|---|---|---|---|
| Aktivita | Má se tím Bára vůbec zabývat? | `activity` (nový) | zapnuto, vypnuto | vypnuto |
| Samostatnost | Smí to provést sama? | `autonomy`, `never_initiate`, `customer_replies` | `autonomy`: zeptat se (`ask`), sama (`act`) | zeptá se |
| Komunikace | Má kvůli tomu řemeslníka vyrušit? | `notify` (nový) | `alert`, `quiet`, `log` | `alert` |

- Samostatnost a komunikace jsou nezávislé. „Vyřizuj si to sama“ neznamená „neinformuj mě“: Bára jedná sama a řekne to. Ticho je jen výslovná dohoda o komunikaci.
- Úroveň `alone` zaniká. Dnešní `do_and_tell` je `act`. Existující dohoda `alone` se převede na `act` a dohodu `notify` s hodnotou `log` na téže oblasti a rozsahu, aby se chování, které si řemeslník domluvil, nezměnilo.
- `alert` je karta nebo oznámení a push. `quiet` je vidět v aplikaci (čekající rozhodnutí, Šuplík), bez push a bez věty v rozhovoru. `log` je jen deník.
- Dohoda o komunikaci nikdy nezruší čekající rozhodnutí. Karta, bez které se úkon neprovede, vznikne vždy; smí být tichá.
- Deník se píše vždy.

### Úkon a rozhodnutí

Jedno místo (`Authorization`) dostane popis úkonu a vrátí rozhodnutí. Model se při tom nevolá.

Úkon (`Act`) deklaruje typ akce, šablona, časovač, karta nebo telefon:

| Pole | Význam |
|---|---|
| `effect` | `internal` (činnost Báry), `outward` (zákazník, účetní), `inward` (člen firmy) |
| `activity` | jméno volitelné činnosti |
| `areas` | oblast typu úkonu a všechna témata obsahu; téma, které u vlastního textu určil model, je označené jako nedůvěryhodné |
| `people` | všichni dotčení: příjemce, zákazník místnosti, kontaktní osoba, za koho píše |
| `jobId`, `scopeCertain` | zakázka ze záznamu, o kterém úkon je; nikdy z ohniska tahu ani z textu |
| `initiator` | Bára, člen firmy, zákazník, systém |
| `consent` | kdo souhlasil (člen, dohoda) a k čemu: otisk obsahu, příjemce, částka, revize, podpis, nebo jednorázová výjimka pro jednu zprávu |
| `executor`, `at` | kdo provádí a kdy |

Rozhodnutí (`Decision`) nese čtyři věci najednou, ne jeden verdikt:

- `execution`: `allow`, `require_approval`, nebo `deny` (s příznakem, jestli zákaz řemeslník smí jednou pustit, nebo jestli se Bára má zeptat na rozsah);
- `notBefore`: čas, před kterým úkon nesmí proběhnout; po jeho uplynutí se rozhoduje znovu, nikdy se nepovoluje předem;
- `inform`: `alert`, `quiet`, `log`;
- `reasons`: dohody a výchozí stavy, které rozhodly, s větou pro řemeslníka; příznak střetu.

### Invarianty

1. Oprávnění se počítá nad skutečným účinkem úkonu (komu co odejde, čeho se týká), ne nad kontextem přemýšlení.
2. Když rozsah nejde bezpečně určit, Bára nezíská vyšší samostatnost. Může-li u některé možné zakázky platit nepřekročitelný zákaz, platí zákaz a Bára se zeptá na rozsah; karta ho nezmění v běžnou žádost o schválení. Může-li platit „zeptej se“, vznikne karta. Povolení užšího rozsahu se nepoužije.
3. Téma vlastního textu od modelu není důvěryhodné: drží ho každý zákaz.
4. Souhlas platí jen pro otisk, ke kterému vznikl. Jiný obsah, příjemce, částka nebo revize chce nový souhlas.
5. Čekající rozhodnutí nikdy nezmizí.
6. Konkrétnější rozsah vyhrává, užší oblast má přednost před širší, oblasti, které se kříží, dávají přísnější výsledek a na témž rozsahu platí poslední slovo. To se nemění (ADR 0044).
7. Výslovný pokyn řemeslníka vypnutou aktivitu jednou obejde; dohoda zůstává.
8. Nová funkce nesmí existující firmě sama rozšířit oprávnění Báry vůči vnějšímu světu: směrem ven začíná na „zeptej se“. Migrace doplní výchozí dohodu jen tam, kde žádná její verze nikdy neexistovala; co si člověk vědomě vypnul, neobnoví.
9. Zdroj pravdy pro „vynucuje kód“ je registr druhů (`RuleKind::enforced()`); nový sloupec nevzniká. Žádná výpust nejmenuje druh dohody, ptá se `Authorization`.

### Volitelná a systémová činnost

Činnost (`Activity`) je věc, kterou Bára dělá sama od sebe a kterou řemeslník umí pojmenovat a chtít změnit. Registr činností nekopíruje registr nástrojů: jedna činnost může používat deset nástrojů. Činnost je modul v registru se jménem, oblastí, větou a výchozím stavem.

Činnost je volitelná (jde vypnout dohodou), když její vypnutí neztratí data, neporuší slib zákazníkovi ani lhůtu, bezpečnost, právo nebo smlouvu s námi. Jinak je systémová a dohoda ji nevypíná.

| Volitelné | Systémové |
|---|---|
| měsíční balík pro účetní, týdenní shrnutí, ranní a večerní porada, hlídání faktur po splatnosti, připomínání nabídek, uvolnění nepotvrzeného termínu, připomenutí karty, další zastávka, nabídky naučení a vyšší samostatnosti | lhůty termínů a srážky, fronta odchozích zpráv, karanténa, výmazy a úklid souborů, předplatné a úsporný režim, registr a kurz, potvrzení přijetí v úsporném režimu |

Seznam volitelných činností je návrh z kódu; každou potvrdí její tiket. Nová firma dostane za každou volitelnou činnost výchozí dohodu „zapnuto“, viditelnou v Šuplíku.

### Složená karta

Jedna věta řemeslníka smí jednou kartou a jedním potvrzením uložit víc dohod. „Balíky účetní posílej sama a vůbec mě s tím neotravuj.“ vede ke kartě s výsledným chováním („Každý měsíc je připravím a odešlu účetní bez tvého potvrzení. Nebudu tě o tom informovat. Kdyby se odeslání nepovedlo, dám ti vědět.“) a po potvrzení se v jedné transakci uloží aktivita zapnuto, samostatnost `act` a komunikace `log`.

- Text karty skládá kód z vět jednotlivých částí.
- „Upravit“ umí jednu část odmítnout a zbytek potvrdit.
- Části jsou samostatné verze dohod se společným původem (karta), takže každou jde později změnit nebo zrušit zvlášť.
- Chce-li některá část podpis zařízením, chce ho celá karta.

### Kdy Bára vyruší i přes „neruš“

Odděluje se „má vědět“ od „má zabzučet“. Přes `quiet` a `log` zabzučí jen:

- bezpečnost účtu;
- nepovedený schválený úkon, až když Bára vyčerpala pokusy, které bezpečně zopakuje sama, nebo když hrozí lhůta (dočasný výpadek e-mailu nikoho nebudí);
- zákazník čeká a lhůta vyprší dřív, než by se řemeslník jinak dozvěděl;
- poslední den lhůty ze smlouvy s námi.

Ostatní provozní věci jsou vidět v aplikaci potichu.

### Věta, kterou Bára nezatřídí

Uloží se jako volná dohoda a karta i Šuplík to řeknou: „hlídám jen já při přemýšlení“. V pilotu tak skončí i „o víkendech mi nepiš“, protože okno pro push s rozsahem člen přijde až po pilotu.

### Co do `Authorization` nepatří

Tarif a kanál, pevné hranice a vůle zákazníka (výpust je ověří dřív), třídy rizika (`RiskPolicy` zůstává a povolení si bere z `Authorization`), limity a stropy, plánování a fronta, opakování pokusů, životní cyklus karet, doručení a souhrn push, kontrola tvrzení, texty pro uživatele a zápis dohod.

## Etapy

| Etapa | Tiket | Co |
|---|---|---|
| 1 | #2536 | charakterizační testy dnešního rozhodování, bez produkční změny |
| 2 | #2537 | `Act`, `Decision` a `Authorization` nad existujícími druhy; dvě úrovně samostatnosti a druh `notify` pro oznámení po úkonu; nejistý rozsah |
| 3 | #2538 | balík pro účetní celý: druh `activity`, registr činností, výchozí dohoda, složená karta, komunikace, úsporný režim (přepracování #2503) |
| 4 | #2539 | komunikace všude: jedna výpust směrem k řemeslníkovi, push čte `inform` |
| 5 | #2540 až #2543 | samostatné změny: ostatní volitelné činnosti; okno pro push (po pilotu); telefon; smazání starých cest |

## Considered Options

- **Jeden druh „nikdy mi neoznamuj“ jako zrcadlo `never_initiate`.** Zamítnuto: zákaz oznámení by zastavil i kartu, bez které se úkon neprovede, a neřeší „vůbec to nedělej“.
- **Tři úrovně samostatnosti (`alone` zůstane).** Zamítnuto zakladatelem: míchá samostatnost s komunikací a argument „dvě dohody jsou dvě karty“ je omezení implementace, které řeší složená karta.
- **Sloupec `enforced` v datech.** Zamítnuto: zdvojuje registr druhů, který už hlídá test schématu.
- **Sloučit #2503 a přepsat později.** Zamítnuto zakladatelem: nabídka přes myšlení modelu by se v etapě 3 mazala.
- **Okno pro push v pilotu.** Odloženo: s jedním uživatelem ve firmě většinu problému řeší `quiet` a `log`.

## Consequences

- Dohoda směrem k řemeslníkovi platí i v úsporném režimu, protože ji čte kód.
- Přibudou dva vynucené druhy a `EXCLUDE` nad `rule_versions` se o ně rozšíří.
- `propose_rule` přijme víc dohod najednou; karta dohody má složenou podobu.
- Úroveň `alone` zmizí z kódu, z výběru na kartě i z vět; existující dohody se převedou.
- Kteří členové smějí dohodu dát a komu chodí upozornění, řeší epik #2505 po pilotu; kontrakt s tím počítá (oprávnění při zápisu, `notify` na rozsahu člena).
- Riziko: model zařadí zákaz jako volnou dohodu. Obrana je poctivý popisek na kartě a evaly klasifikace, ne další pole od téhož modelu.
