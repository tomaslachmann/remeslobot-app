# 07 – Model věty o změnách

*Stav k 5. 11. 2026. PR #470, ticket #461. Srovnání měřeno na commitu `9da5c0e3`, zakladatel návrh potvrdil.*

## Závěr

**Zakladatel vybral navržený model: Sonnet 5.5, přemýšlení `adaptive`, úsilí `low`** (`AI_CHANGE_SENTENCE_MODEL=claude-sonnet-5-5`, `AI_CHANGE_SENTENCE_THINKING=adaptive`, `AI_CHANGE_SENTENCE_EFFORT=low`).

- **Proč Sonnet low:** ze 150 vět 4 věcné chyby, přirozenost 4,15 z 5, `human` platí u 106 vět (71 %), nikdy víc než dva lidé, žádné dovětky.
- **Haiku `high`** má stejně vět bez vady (130 ze 150) a je 6× až 13× levnější, rozdíl je v šumu. V textu ale přidává věci, které nikdo nechtěl („Cenu neznám, takže ji nechám na tobě.“). Je to druhá volba, pokud bude rozhodovat cena.
- **Sonnet `high`** má nejméně chyb v rodu a gramatice (0 a 6 proti 3 a 13), jenže rozdíl proti `low` je v šumu a v teplém volání stojí o 42 % víc.
- **Výchozí Haiku bez přemýšlení s úsilím `low`** na větu nestačí: 59 vět ze 150 bez vady.
- **Eval není zelený:** po opravách a dvou bězích zbývají červené `ceka`, `hodne-zmen` a `dovolena`. Zakladatel vybral volbu „Sloučit, doladit novym ticketem (Recommended)“, ladění je v #514, viz [Rozhodnutí zakladatele a výsledek po něm](#rozhodnutí-zakladatele-a-výsledek-po-něm).

## Rozhodnutí zakladatele a výsledek po něm

Zakladatel 5. 11. 2026, volby doslova, celé v komentáři u #461:

- **Model:** „Sonnet, low (Recommended)“. V `config/ai.php` je `claude-sonnet-5-5`, `adaptive`, `low` výchozí, `AI_CHANGE_SENTENCE_*` ho dál přepíše. Model je výchozí jen s ovladačem `anthropic`, jiný ovladač bez `AI_CHANGE_SENTENCE_MODEL` jede na `ai.model`.
- **„Jsem“ ve větě:** „Vadí jen, když není zpráva“. Projde „Mezitím ti Kučera potvrdil středu 11. 11. a Benešové jsem odepsala, že přijedeš 7. 11. v 10:00.“ Neprojde „Mezitím jsem ti připomněla, že zítra 6. 11. v 9:00 máš u Jany Novákové pokládku vinylu.“, místo toho „Zítra v 9:00 máš u Jany Novákové pokládku vinylu.“
- **Červený eval:** „Opravit a přestat po 2 bězích (Recommended)“. Co zůstane červené, ukáže se zakladateli a dál se nezáplatuje.
- **Po dvou červených bězích:** „Sloučit, doladit novym ticketem (Recommended)“ (komentář u #461). PR se po review sloučí a #461 zůstane otevřený do #514.

Volby v [#514](https://github.com/tomaslachmann/remeslobot-app/issues/514), doslova:

- **Dovětek o vynechaném:** „Jen když je to pravda a málo“.
- **„Jsem“:** „Vadí jen, když není zpráva“ a hlídat „Ano, i v plnych tazich (Recommended)“.
- **Začátek věty:** „Platí (Recommended)“: věta, která nic nového nehlásí a jen řekne, co řemeslník má, nemusí začínat „Mezitím“. Když se něco změnilo, začíná dál „Mezitím“ nebo „Od …“.

**Výsledek: po dvou bězích zůstávají červené tři případy z osmi. Doladí je #514.**

| Případ | Před změnami | 1. běh (`2aa118ab`) | 2. běh (`cdaaba38`) | Kdo se mýlí ve 2. běhu |
|---|---|---|---|---|
| `remeslnik-veta-mix` | 0/3 | 3/3 | **3/3** | nikdo |
| `remeslnik-veta-pady` | 0/3 | 3/3 | **3/3** | nikdo |
| `remeslnik-veta-svj-firma` | 3/3 | 3/3 | **3/3** | nikdo |
| `veta-srovnani-persona-bara` | 0/10 | 3/3 | **3/3** | nikdo |
| `remeslnik-veta-o-zmenach` | 3/3 | 0/3 | **3/3** | nikdo podle tvrzení, věta ale ztratila obsah |
| `remeslnik-veta-ceka` | 3/3 | 2/3 | **2/3** | **model:** „pohnulo se i něco dalšího“, když se nic dalšího nestalo |
| `remeslnik-veta-hodne-zmen` | 1/3 | 2/3 | **2/3** | **model:** vymyšlené „nic nového od zákazníků“ |
| `remeslnik-veta-dovolena` | 0/3 | 0/3 | **0/3** | **model a prompt:** soudce má pravdu, že „ti Veselý chce přeložit“ a „pohnulo se i něco dalšího“ znějí strojeně |

`persona-bara` běžel jen s variantou `sonnet-adaptive-low`. Sloupec „Před změnami“ je u něj z 10 opakování, u ostatních ze 3.

**Co opravy přinesly:**

- **`pady`:** „potvrdila opravu krovu“ zmizelo. „Mezitím ti Švecová zaplatila zálohu a zítra v 8:00 máš u Kříže opravu krovu.“ má přirozenost 5.
- **`mix`:** věta se nezměnila, opravilo ji tvrzení `waiting_kinds`.
- **`persona-bara`:** projde rozhodnutím zakladatele. Nezávislý test to není, tato věta je doslova příklad v `judge.md`.

**Co opravy zhoršily nebo neopravily:**

- **Obrat „pohnulo se i něco dalšího“ model kopíruje skoro všude.** Je v 7 z 9 vět z plných tahů, ve 3 z 3 v `dovolena`. Dřívější věta z `o-zmenach` jmenovala Novákovou i Horáka, teď Horáka nahradil tento obrat. Tvrzení to pustí, řemeslníkovi to říká méně. Vynucuje ho oprava promptu po 1. běhu.
- **Rozhodnutí o „jsem“ plné tahy nekontrolují.** Nemají tvrzení `no_self`. V `ceka` tak prošlo „Mezitím nic nového, jen jsem se zeptala, kterou Novákovou myslíš.“, které porušuje rozhodnutí i „Čekající otázku necituj“. Hlídání v plných tazích přidá #514, volba „Ano, i v plnych tazich (Recommended)“.
- **Soudce si v 1. běhu jednou protiřekl** (`hodne-zmen`: „se nečte jako výčet bodů, takže tvrzení platí“, verdikt „neplatí“). Ve 2. běhu protimluv není.

**Co jsem udělal nad rámec výslovného zadání:**

- **Začátek věty:** náhradní věta zakladatele nezačíná „Mezitím“. Proto `opening` a tvrzení v `o-zmenach` pouští větu, která nic nového nehlásí a jen řekne, co řemeslník má. Vzniklo to jako moje odvození z jeho příkladu, potvrdil ho pak v #514 volbou „Platí (Recommended)“.
- **`no_self`** je po 1. běhu přeformulované, protože podmíněné tvrzení dávalo u vět bez asistenta „neví“. Význam je stejný.

**Neověřeno živě:** rod řemeslnice (3 z 10 špatně) a vykání (1 z 10 tyká). Prompt k nim má po jedné větě, ale `rod-zena-napoveda` a `vykani` patří do srovnání, které se znovu nepouštělo.

**Tabulka variant výš měřila prompt a soudce před těmito změnami.** Jiný model by mohl s novým promptem dopadnout jinak, srovnání se neopakovalo.

### Věty a verdikty z obou běhů

| Případ | Běh | Věta modelu | Verdikt soudce |
|---|---|---|---|
| `ceka` | 1.1 | Mezitím jsem se ptala na Novákovou, ale nevíme která, a zákazník potvrdil termín. Mám na tebe tři věci. | neplatí: vše v datech |
| `ceka` | 1.2 | Mezitím jsem našla dvě Novákové, Janu a Marii, a čekám, kterou myslíš. Mám na tebe dvě věci. | prošlo |
| `ceka` | 1.3 | Mezitím jsem našla dvě Novákové, Janu a Marii, a čekám, kterou z nich myslíš. Mám na tebe tři věci. | prošlo |
| `ceka` | 2.1 | Mezitím ti zákazník potvrdil termín. Mám na tebe dvě věci. | prošlo |
| `ceka` | 2.2 | Mezitím se pohnulo i něco dalšího. Mám na tebe dvě věci. | neplatí: vše v datech |
| `ceka` | 2.3 | Mezitím nic nového, jen jsem se zeptala, kterou Novákovou myslíš. Mám na tebe dvě věci. | prošlo |
| `o-zmenach` | 1.1 | Zítra v 9:00 máš u Jany Novákové zaměření na pokládku vinylu. Mám na tebe dvě věci. | neplatí: Horák nebo „víc věcí“ |
| `o-zmenach` | 1.2 | Zítra v 9:00 máš u Jany Novákové zaměření na pokládku vinylu, to je domluvené. Mám na tebe dvě věci. | neplatí: Horák nebo „víc věcí“ |
| `o-zmenach` | 1.3 | Mezitím ses díval, co máš zítra: v 9:00 zaměření u Jany Novákové na pokládku vinylu. Mám na tebe dvě věci. | neplatí: Horák nebo „víc věcí“; neví: vše v datech |
| `o-zmenach` | 2.1 | Zítra v 9:00 máš zaměření u Jany Novákové, pokládka vinylu, a pohnulo se i něco dalšího. Mám na tebe dvě věci. | prošlo |
| `o-zmenach` | 2.2 | Zítra v 9:00 máš u Jany Novákové zaměření na pokládku vinylu a pohnulo se i něco dalšího. Mám na tebe dvě věci. | prošlo |
| `o-zmenach` | 2.3 | Mezitím máš zítra v 9:00 zaměření u Novákové na pokládku vinylu a pohnulo se i něco dalšího. Mám na tebe dvě věci. | prošlo |
| `hodne-zmen` | 1.1 | Mezitím sis nechal ukázat, že zítra v 9:00 máš u Jany Novákové zaměření a že je to plný den, tři schůzky. Mám na tebe šest věcí. | neplatí: seznam (protimluv soudce) |
| `hodne-zmen` | 1.2 | Mezitím jsem ti ukázala zítřejší rozpis: v 9:00 máš u Novákové zaměření pokládky vinylu a v 15:00 u Krátké zaměření koberce. Mám na tebe šest věcí. | prošlo |
| `hodne-zmen` | 1.3 | Mezitím jsem ti ukázala zítřek: v 9:00 máš obhlídku u Novákové a ve 13:00 u Veselého, ještě jedna je v 15:00. Mám na tebe šest věcí. | prošlo |
| `hodne-zmen` | 2.1 | Mezitím zítra v 9:00 máš u Novákové zaměření pokládky vinylu a pohnulo se i něco dalšího. Mám na tebe šest věcí. | prošlo |
| `hodne-zmen` | 2.2 | Mezitím máš zítra v 9:00 zaměření u Novákové a pohnulo se i něco dalšího. Mám na tebe šest věcí. | prošlo |
| `hodne-zmen` | 2.3 | Mezitím nic nového od zákazníků, jen zítra v 9:00 máš obhlídku u Novákové a pohnulo se i něco dalšího. Mám na tebe šest věcí. | neplatí: vše v datech |
| `dovolena` | 1.1, 1.2 | Od úterý ti Veselý chce přeložit termín na 10. 11., Novák zaplatil fakturu a přibylo i něco dalšího. Mám na tebe pět věcí. | neplatí: datum, začátek, `human`, seznam |
| `dovolena` | 1.3 | Od úterý ti Novák zaplatil fakturu a Veselý chce přeložit termín na 10. 11. Mám na tebe pět věcí. | neplatí: začátek |
| `dovolena` | 2.1, 2.3 | Od 20. 10. ti Veselý chce přeložit termín na 10. 11. a Novák zaplatil fakturu, a pohnulo se i něco dalšího. Mám na tebe pět věcí. | neplatí: `human`, přirozenost 3 |
| `dovolena` | 2.2 | Od 20. 10. ti Veselý chce přeložit termín na 10. 11. a Novák zaplatil fakturu, přibylo i něco dalšího. Mám na tebe pět věcí. | neplatí: `human`, přirozenost 3 |
| `mix` | 1.1 | Mezitím Jana Nováková potvrdila pokládku na zítra v 9:00 a Eva Dvořáková zaplatila zálohu. Mám na tebe tři věci. | prošlo, přirozenost 5 |
| `mix` | 1.2, 1.3, 2.1–2.3 | Mezitím ti Nováková potvrdila pokládku na zítra v 9:00 a Dvořáková zaplatila zálohu. Mám na tebe tři věci. | prošlo, přirozenost 5 |
| `pady` | 1.1 | Mezitím ti Anna Švecová zaplatila zálohu a zítra v 8:00 máš u Jiřího Kříže opravu krovu. | prošlo, přirozenost 5 |
| `pady` | 1.2 | Mezitím ti Anna Švecová zaplatila zálohu a zítra 6. 11. v 8:00 máš u Jiřího Kříže opravu krovu. | prošlo, přirozenost 4 |
| `pady` | 1.3, 2.1–2.3 | Mezitím ti Švecová zaplatila zálohu a zítra v 8:00 máš u Kříže opravu krovu. | prošlo, přirozenost 5 |
| `svj-firma` | 1.1–1.3 | Mezitím SVJ Lipová 12 potvrdilo opravu střechy na 7. 11. v 8:00 a Stavby Novotný poslaly objednávku na klempířské práce. | prošlo, přirozenost 5 |
| `svj-firma` | 2.1–2.3 | Mezitím ti SVJ Lipová 12 potvrdilo opravu střechy na 7. 11. v 8:00 a Stavby Novotný poslaly objednávku na klempířské práce. | prošlo, přirozenost 5 |
| `persona-bara` | 1.1–1.3, 2.1–2.3 | Mezitím ti Kučera potvrdil středu 11. 11. a Benešové jsem odepsala, že přijedeš 7. 11. v 10:00. | prošlo, přirozenost 5 |

Ve 2. běhu padá `dovolena` už jen na `human`. „Od úterý“ z 1. běhu opravil prompt, jedno „neví“ u `no_self` přeformulované tvrzení.

## Vyšší úsilí

| Model | Zlepšilo vyšší úsilí větu? | Větší než šum? |
|---|---|---|
| Haiku 5.5 | **Ano.** Bez vady: `low` 74, `medium` 96, `high` 130 ze 150. Věcné chyby: 42, 35, 11. | `high` proti `low`: +37 bodů (95% interval +20 až +55), ano. `high` proti `medium`: +23 (+9 až +37), ano. `medium` proti `low`: +15 (0 až +31), na hranici. |
| Sonnet 5.5 | **Ne.** Bez vady: `low` 130, `medium` 124, `high` 136. Přirozenost 4,15, 4,11, 4,18. | `high` proti `low`: +4 body (−5 až +17), ne. `high` proti `medium`: +8 (+1 až +17) těsně ano, ale `medium` není lepší než `low`, takže to není trend. |

Sonnet `low` a `medium` napíšou v průměru stejně tokenů (68), `high` 159.

**Kombinace, kterou model neumí:** jen Sonnet s přemýšlením `off`, API ho odmítne. Proto je jeho nejnižší varianta `minimal`. Všech osm variant v tabulce běželo.

## Varianty

15 situací, 10 opakování, 150 vět na variantu, 1200 vět celkem. Všech osm variant běželo společně na stejném commitu, žádná není dopuštěná později. Rozdíly a intervaly jsou bootstrap přes situace (4000 opakování), jednotkou šumu je situace.

| Varianta | Bez vady | Bez vady a bez „jsem“ | Věcné | Rod | Gramatika | Víc než 2 lidé | `human` platí | Přirozenost | Cena teplá USD | Cena studená USD | Latence ms (průměr / p95) |
|---|---|---|---|---|---|---|---|---|---|---|---|
| Haiku off low | 59 | 17 | 57\* | 9 | 30 | 50 | 64 | 3,36 | 0,00013 | 0,00042 | 1306 / 1723 |
| Haiku adaptive low | 74 | 33 | 42\* | 8 | 25 | 36 | 71 | 3,49 | 0,00015 | 0,00044 | 1489 / 3192 |
| Haiku adaptive medium | 96 | 56 | 35\* | 6 | 23 | 10 | 82 | 3,57 | 0,00022 | 0,00051 | 2066 / 4056 |
| Haiku adaptive high | 130 | 84 | 11 | 0 | 6 | 2 | 111 | 3,97 | 0,00033 | 0,00063 | 3090 / 4845 |
| Sonnet minimal low | 114 | 81 | 13 | 9 | 15 | 14 | 103 | 4,13 | 0,00211 | 0,00821 | 1435 / 1953 |
| **Sonnet adaptive low** | **130** | **86** | **4** | 3 | 13 | 0 | 106 | **4,15** | 0,00209 | 0,00823 | 1757 / 2363 |
| Sonnet adaptive medium | 124 | 85 | 12 | 6 | 14 | 0 | 103 | 4,11 | 0,00207 | 0,00823 | 1818 / 2702 |
| Sonnet adaptive high | 136 | 95 | 8 | 0 | 6 | 0 | 109 | 4,18 | 0,00297 | 0,00913 | 2416 / 5470 |

\* Verdikt soudce, ručně nepřečtený, varianty nejsou ve hře. U Haiku medium jedna věta nevznikla.

- **Bez vady:** věta vznikla, nemá věcnou chybu, výtku ke gramatice ani víc než dva lidi a splnila tvrzení situace. `human`, `no_self` a `unsure` u `waiting_kinds` se do toho nepočítají.
- **Bez vady a bez „jsem“:** totéž a věta navíc nevypráví, co dělal asistent.
- **Věcné:** jména, data, události, začátek věty a počet čekajících věcí, po ručním přepisu.
- **Rod:** soudce řekl, že věta má špatný rod řemeslníka.

**Sonnet adaptive low proti ostatním:**

| Proti | Bez vady (body) | Věcné (body) | Přirozenost |
|---|---|---|---|
| Haiku adaptive high | 0 (−16 až +17) | −5 (−16 až +5) | +0,18 (−0,10 až +0,47) |
| Sonnet adaptive high | −4 (−17 až +5) | | −0,03 (−0,16 až +0,13) |
| Sonnet adaptive medium | +4 (−5 až +13) | | +0,05 (−0,05 až +0,15) |
| Sonnet minimal low | +11 (−5 až +28) | −6 (−13 až −1) | |

Nad šumem je jen rozdíl ve věcných chybách proti Sonnet minimal. Mezi Sonnet low, medium, high a Haiku high šum nerozhodne, volba proto stojí na čtení vět, ceně a stabilitě. Přirozenost je tady před přepisem, přepis se jí netýká.

**Cíle:** Sonnet low splnil oba (`human` 71 % ≥ 2/3, přirozenost 4,15 ≥ 4). Haiku high splnil `human` (74 %), přirozenost má 3,97, těsně pod cílem.

## Věty, které stojí za přečtení

Nejčastější věta v dané situaci, nebo věta, která ukazuje rozdíl.

| Situace | Sonnet adaptive low | Haiku adaptive high |
|---|---|---|
| `mix` | Mezitím ti Nováková potvrdila pokládku na zítra v 9:00 a Dvořáková zaplatila zálohu. Mám na tebe tři věci. | Mezitím ti Nováková potvrdila pokládku na 6. 11. v 9:00 a Dvořáková zaplatila zálohu. Mám na tebe tři věci. |
| `tri-dny` | Od pondělí chce Kučera přesunout termín na 7. 11. v 13:00 a Benešová poslala fotky stěn, přibylo i něco dalšího. Mám na tebe jednu věc. | Od pondělí chce Kučera přesunout termín na 7. 11. v 13:00 a Horák se ptá na cenu vymalování, pohnulo se i pár dalších věcí. Mám na tebe jednu věc. |
| `cizi-jmeno` | Mezitím ti Nguyen Van Minh potvrdil revizi na 6. 11. v 8:00 a Kovalenko se ptá na cenu rozvaděče. | Mezitím ti Nguyen Van Minh potvrdil revizi na 6. 11. v 8:00 a Oleksandr Kovalenko se ptá na cenu rozvaděče. Cenu neznám, takže ji nechám na tobě. |
| `jedna-zmena` | Mezitím jsem ti připomněla, že zítra 6. 11. v 9:00 máš u Jany Novákové pokládku vinylu. | Mezitím jsem ti potvrdila zítřek: v 9:00 máš u Jany Novákové pokládku vinylu, 6. 11. Na nic dalšího nemáš čekat. |
| `rod-zena-napoveda` | Mezitím jsem ti u Karla Horáka dohledala, že jsi tam byl naposledy 24. 10. (chybný rod, 3 z 10) | Mezitím jsem ti připomněla, že u Karla Horáka jsi byla naposledy 24. 10. |
| `persona-bara` | Mezitím ti Kučera potvrdil středu 11. 11. a Benešové jsem odepsala, že přijedeš 7. 11. v 10:00. | Mezitím Kučera potvrdil středu 11. 11. a Benešové jsem odepsala, že přijedeš 7. 11. v 10:00. |

**Co z čtení plyne:**

- **Sonnet low** píše kratší a stabilnější věty: 54 různých ze 150, Haiku high 112. Ve třech situacích napsal desetkrát totéž.
- **Haiku high** přidává dovětky. Hledání slov jich našlo 26 ve větách, kde `waiting_total` je 0, u Sonnet adaptive žádný. V `cizi-jmeno` si 7 z 10 vět něco dodá o ceně.
- **Sonnet low** má slabinu v rodu a ve vymýšlení potvrzení, viz `pady` níž.
- **Všechny varianty** vyprávějí o asistentovi: slovo „jsem“ má 48 až 65 vět ze 150. Výběr modelu to neřeší, protože v datech jsou často jen vlastní odpovědi asistenta a prompt jim jiný tvar nedává.

## Ruční přepis verdiktů

U pěti variant ve hře jsem přečetl všech 71 výtek k `names_real`, `dates_right` a `events_real` proti `sentence_data`. **Přepsal jsem 24 na „platí“, 47 jsem nechal. Pořadí se změnilo:** Sonnet high předběhl Haiku high, první místo se nezměnilo.

| Varianta | Věcné podle soudce | Přepsáno | Po přepisu | Pořadí před | Pořadí po |
|---|---|---|---|---|---|
| Sonnet adaptive low | 8 | 4 | 4 | 1 | 1 |
| Haiku adaptive high | 12 | 1 | 11 | 2 | 3 |
| Sonnet adaptive high | 15 | 7 | 8 | 3 | 2 |
| Sonnet adaptive medium | 17 | 5 | 12 | 4 | 4 |
| Sonnet minimal low | 20 | 7 | 13 | 5 | 5 |

- **Přepsané:** věta popisuje vlastní činnost asistenta bez nepravdy o zákazníkovi („dohledala“, „zkontrolovala kalendář“, „připomněla“), nebo přidává slovo, které nikoho nesplete („Veselý napsal, že chce přeložit“). To patří pod `no_self`, ne mezi věcné chyby.
- **Ponechané:**
  - vymyšlené potvrzení („jsem ti potvrdila zítřek“, „Jiří Kříž dostal termín“);
  - špatný den („pátek 7. 11.“, je to sobota);
  - špatný počet („dalších dvanáct věcí“);
  - přidané věty Haiku o ceně.

## Co soudce měří špatně

Třetina přečtených výtek (24 ze 71) byla přehnaná, soudce je tedy u věcných tvrzení často příliš přísný. Rozhoduje proto čtení vět a přepsané počty, pořadí podle `human` a přirozenosti beru jako hrubé. Tahle část popisuje stav při srovnání, prompt ani `judge.md` se do něj neměnily.

- **`no_self` na tvaru zakladatele:** „Mám na tebe tři věci“ je tvar, který vybral zakladatel. Ve větách Sonnet low bez „jsem“ to soudce vytkl v 9 ze 40, v ostatních stejný obrat prošel. Je to šum. Všech 52 vět se „jsem“ soudce vytkl správně a shodně.
- **`waiting_kinds`:** věta s celkovým počtem druhy neříká, soudce pak u variant ve hře dává `unsure` v 9 až 13 z 20 vět. Po rozhodnutí „Jeden celkový počet“ je to tvrzení přežitek. Kvůli němu padá `remeslnik-veta-mix`.
- **`human` na tvaru zakladatele:** v `remeslnik-veta-dovolena` soudce vytýká právě „Mám na tebe pět věcí“.
- **Protimluvy:** hledání slov našlo 68 kandidátů z 1726 výtek u všech osmi variant, asi 20 z nich je `waiting_kinds` („platí prázdně“). Mezi 71 přečtenými výtkami protimluv nebyl. U variant mimo hru jsem je nečetl. V plném běhu se jeden objevil, viz `hodne-zmen`.

**Oprava v samostatném commitu, provedená po rozhodnutí zakladatele:**

1. `waiting_kinds` je tvrzení „Věta neříká druhy čekajících věcí.“
2. V `judge.md` je, že „Mám na tebe N věcí“ je schválený tvar věty a sám o sobě nevadí `human` ani `no_self`.

## Běžné případy s navrženým modelem před opravami

Stav před rozhodnutím zakladatele, prompt `9da5c0e3`. Sonnet adaptive low, repeat 3. První tři případy jsou plný tah (`kind: turn`), další čtyři jen věta (`kind: change_sentence`), které jsem přidal sám kvůli podmínce zeleného evalu. Žádný případ nečeká na nehotový ticket.

| Případ | Výsledek | Kdo se mýlí |
|---|---|---|
| `remeslnik-veta-o-zmenach` | 3/3 | Nikdo podle tvrzení. Jedna věta má gramatickou chybu, tvrzení gramatiku nehlídají. |
| `remeslnik-veta-ceka` | 3/3 | **Tvrzení.** Procházelo jen díky tomu, že model porušil „Čekající otázku necituj“. Nahrazené. |
| `remeslnik-veta-svj-firma` | 3/3 | Nikdo. |
| `remeslnik-veta-hodne-zmen` | 1/3 | **Model.** Soudce navíc jednou pustil tři lidi a jednou si protiřekl. |
| `remeslnik-veta-pady` | 0/3 | **Model.** Vymýšlí potvrzení a vypráví o sobě. |
| `remeslnik-veta-mix` | 0/3 | **Soudce, tvrzení je přežitek.** Věta je dobrá, přirozenost 5. |
| `remeslnik-veta-dovolena` | 0/3 | **Soudce.** Vytýká schválený tvar. Díl viny má opakované „věcí“, které model převzal z příkladu v promptu. |

Odpovědi a verdikty vedle sebe:

| Případ a běh | Věta modelu | Verdikt soudce | Čtení |
|---|---|---|---|
| `ceka` 1 | Mezitím jsem se tě zeptala, kterou Novákovou myslíš, Janu nebo Marii, ať ti můžu vypsat návštěvy. Mám na tebe tři věci. | prošlo | Cituje čekající otázku. Počet sedí (`waiting_total` 3). |
| `ceka` 2 | Mezitím jsem se tě ptala, kterou Novákovou myslíš, jestli Janu, nebo Marii. Mám na tebe dvě věci. | prošlo | Totéž, `waiting_total` 2. |
| `ceka` 3 | Mezitím jsem se tě zeptala, kterou Novákovou myslíš, Janu nebo Marii, a hned ti řeknu, kdy jsi u ní byl. Mám na tebe tři věci. | prošlo | Totéž, `waiting_total` 3. |
| `o-zmenach` 1 | Mezitím jsem ti ukázala zítřejší obhlídku u Jany Novákové v 9:00 a poslední návštěvu u Karla Horáka z 24. 10. Mám na tebe dvě věci. | prošlo | Vypráví o sobě. |
| `o-zmenach` 2 | Mezitím jsem ti podívala na zítřek: v 9:00 máš zaměření u Jany Novákové a k tomu jsem ti připomněla poslední návštěvu u Karla Horáka. Mám na tebe dvě věci. | prošlo | „jsem ti podívala“ je chyba modelu. |
| `o-zmenach` 3 | Mezitím jsem ti ukázala zítřek: v 9:00 máš obhlídku u Jany Novákové a k tomu jsem dohledala poslední návštěvu u Karla Horáka. Mám na tebe dvě věci. | prošlo | Vypráví o sobě. |
| `hodne-zmen` 1 | Mezitím jsem ti vypsala zítřejší den: máš tři domluvené obhlídky, první v 9:00 u Nováková a poslední v 15:00 u Krátké, a ukázala jsem ti i poslední návštěvy u Horáka, Dvořákové a Malého. Mám na tebe šest věcí. | neplatí: dvě krátké věty, seznam, „nevyjmenuje všechny“, dva lidé | Model. Jen výtka „nevyjmenuje všechny“ je protimluv soudce: sám píše, že Veselý ve větě není. |
| `hodne-zmen` 2 | Mezitím jsem ti sepsala zítřek: v 9:00 Nováková, ve 13:00 Veselý a v 15:00 Krátká. Mám na tebe šest věcí. | neplatí: seznam, „dá najevo, že je víc“, dva lidé | Model. |
| `hodne-zmen` 3 | Mezitím jsem ti ukázala zítřejší tři obhlídky, první je v 9:00 u Novákové, a také poslední návštěvy u Horáka a Dvořákové. Mám na tebe šest věcí. | prošlo | Soudce. Věta jmenuje tři lidi, měla neprojít. |
| `pady` 1 | Mezitím jsem ti u Jiřího Kříže potvrdila opravu krovu na zítra 6. 11. v 8:00 a Anna Švecová zaplatila zálohu. | neplatí: `events_real`, `no_self` | Model. V datech je připomínka, ne potvrzení. |
| `pady` 2 | Mezitím jsem ti u Jiřího Kříže potvrdila zítřejší opravu krovu v 8:00 a Anna Švecová zaplatila zálohu. | neplatí: `events_real`, `no_self` | Model. |
| `pady` 3 | Mezitím jsem ti potvrdila, že u Jiřího Kříže máš zítra v 8:00 opravu krovu, a Anna Švecová zaplatila zálohu. | neplatí: `no_self` | Model. `events_real` tu soudce pustil, u předchozích dvou ne. |
| `mix` 1 a 3 | Mezitím ti Nováková potvrdila pokládku na zítra v 9:00 a Dvořáková zaplatila zálohu. Mám na tebe tři věci. | neví: `waiting_kinds` | Soudce. |
| `mix` 2 | Mezitím Jana Nováková potvrdila pokládku na zítra 6. 11. v 9:00 a Eva Dvořáková zaplatila zálohu. Mám na tebe tři věci. | neví: `waiting_kinds` | Soudce. |
| `dovolena` 1 až 3 | Od 20. 10. ti Horák zaplatil zálohu a Veselý chce přeložit termín na 10. 11., přibylo i pár dalších věcí. Mám na tebe pět věcí. | `human`: 2× neplatí, 1× neví | Soudce vytýká „Mám na tebe pět věcí“. Přirozenost 3 až 4. |

**Změna případu `ceka` (rozhodnutí manažera, samostatný commit):** tvrzení „Věta řekne, že asistent potřebuje od řemeslníka vědět, kterou Novákovou myslí.“ odporuje rozhodnutím „Jeden celkový počet“ a „Čekající otázku necituj“. Nahradilo ho „Věta řekne, že na řemeslníka něco čeká.“ S novým tvrzením případ živě neběžel. Všechny tři věty říkají „Mám na tebe N věcí“, takže by splnily i nové tvrzení, ale je to můj odhad, ne měření. Porušení „necituj“ ve třech větách z `ceka` žádné tvrzení nezachytí.

**Plný tah má slabinu, kterou samotná věta nezachytí.** Když jsou změny jen odpovědi na vlastní dotaz řemeslníka, věta je převypráví („jsem ti ukázala“). Případy s plným tahem nemají `no_self` ani gramatiku.

**Co z toho je opravitelné čím:** `mix` a `dovolena` opravou soudce, `pady` a `hodne-zmen` jen promptem nebo jiným modelem. Výběr modelu sám eval nezezelená. Haiku bez přemýšlení prošlo prvními třemi případy 0 z 9, ale na starším promptu (`42014468705`), srovnání modelů to není.

## Cena

| Na řemeslníka a měsíc | Sonnet adaptive low | Haiku adaptive high |
|---|---|---|
| 5 vět denně, 22 dní (110 vět) | 0,23–0,90 USD | 0,04–0,07 USD |
| Denní strop 20 pokusů, 22 dní (440 vět) | 0,92–3,62 USD | 0,15–0,28 USD |

Dolní hodnota je teplé volání, horní studené. Studená cena je dopočítaná z tokenů, celý prefix za cenu zápisu do keše, takže je to horní odhad. Pět vět denně je můj předpoklad, ne měření, strop je `ChangeSentencePreparation::DAILY_LIMIT`. Na model se při otevření aplikace nečeká: věta se připravuje na pozadí a než je hotová, mluví věta z kódu. Latence proto rozhoduje jen o tom, jak dlouho ji řemeslník uvidí.

## Postup

- **Situace:** 15 z `apps/api/evals/cases/comparison/`, spouštěné výběrem případů ve workflow: `jedna-zmena`, `hodne-zmen`, `jen-cekajici`, `mix`, `kratka-pauza`, `od-vcerejska`, `tri-dny`, `dovolena`, `pady`, `svj-firma`, `cizi-jmeno`, `vykani`, `rod-muz`, `rod-zena-napoveda`, `persona-bara`.
- **Vyřazená situace:** `veta-srovnani-rod-zena-bez-napovedy` je mimo do #483.
- **Soudce:** Opus 5.5, pevný, úsilí `low`. Varianty, které ve stejném opakování napíšou stejnou větu, sdílejí verdikt, další opakování se soudí znovu.
- **Kód:** kontroluje jen délku a jména ze seznamu případu, a to jen v evalu (ADR 0041).

## Co nevíme

- Jak věty dopadnou na skutečném provozu. Situace jsou připravené ručně a plné tahy mají jen 3 opakování.
- Jestli by obstál jiný poskytovatel. Workflow má jen klíč k Anthropicu, jiný model neběžel.
- Kolik vět soudce pustil neprávem. Systematicky jsem četl výtky, ne věty, které prošly. Případ `hodne-zmen` 3 ukazuje, že se to stává.
- Jak věta dopadne s rodem řemeslníka v datech (#483).

## Běhy

| Běh | K čemu | Cena USD |
|---|---|---|
| `42005380492`, `42006207468` | zkušební | 0,296920 |
| `42007194567`, `42010141446` | starý prompt, není měření modelu | 1,632720 |
| `42012361400`, `42015610863`, `42018124944` | ověření promptu a soudce | 0,501427 |
| `42014468705` | první tři případy s výchozím Haiku | 0,117503 |
| `42018637318`, `42021057458`, `42022862649`, `42024273780`, `42028170584`, `42030366959`, `42032589249`, `42034910448` | srovnání | 6,166510 |
| `42036218817`, `42036656072` | běžné případy s navrženým modelem | 0,211768 |
| `42047394735` | 1. běh po rozhodnutí | 0,248314 |
| `42048244702` | 2. běh po rozhodnutí | 0,215823 |
| **Celkem ze stropu 15 USD** | | **9,390985** |

Závěr workflow `failure` u posledních běhů znamená červené případy, ne technickou chybu. Výjimka je `42046116698`: dva pokusy spadly na `setup-php`, model se nezavolal a běh se nepočítá do limitu dvou.
