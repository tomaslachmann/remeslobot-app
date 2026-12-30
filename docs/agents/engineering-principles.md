# Engineering principles

Cílem je software, který bude snadné měnit i za několik let.
Každá změna se posuzuje také podle výsledného stavu systému.

## 1. Understand the system

Před změnou pochop skutečnou cestu vykonání od vstupu
po výstup, vlastníky dat a existující mechanismy.

Ticket popisuje požadovaný výsledek. Navržené technické
řešení lze zpochybnit, pokud existuje jednodušší cesta
respektující přijatá rozhodnutí a doménové invarianty.

## 2. Prefer simplicity

Hledej nejjednodušší dostatečné řešení.

Před přidáním nového mechanismu zvaž odstranění duplicity,
využití existujícího řešení nebo jeho zjednodušení.

Každá abstrakce musí mít konkrétní současnou odpovědnost.
Nevytvářej infrastrukturu pro hypotetické požadavky.

## 3. Fix causes

Při opravě chyby zjisti, proč ji současný návrh umožňuje.

Před přidáním další výjimky, příznaku, volitelného
parametru nebo následné kontroly posuď datový model
a rozdělení odpovědností.

Opakované výjimky jsou důvodem přehodnotit návrh.

## 4. Preserve information

Informace má jedno odpovědné místo.

Již získaná data předávej dál ve strukturované podobě.
Zachovej jejich identitu, původ a význam.

Nevytvářej text za účelem jeho pozdějšího rozebírání.
Nerekonstruuj informaci, která byla dostupná dříve.

Opakované získání dat musí mít důvod, například ověření
aktuálnosti, oprávnění, izolace nebo obnovu po pádu.

## 5. Keep changes local

Nová doménová funkcionalita má měnit především svůj modul.

Pokud přidání další varianty vyžaduje zásahy do několika
nesouvisejících částí jádra, přehodnoť hranice odpovědností.

Sdílej skutečně společná pravidla. Podobnost kódu
sama o sobě společnou abstrakci nevyžaduje.

## 6. Consider runtime cost

Posuzuj cenu celé cesty vykonání.

Sleduj opakovanou práci, databázové dotazy, růst
s objemem dat a počtem variant, volání modelu,
velikost kontextu a latenci.

Nová funkcionalita nemá bez doloženého důvodu
zdražovat všechny existující scénáře.

U důležitých cest ověř dopad měřením.

## 7. Protect behavior

Testy chrání požadované chování, kontrakty, doménové
invarianty a důležité provozní vlastnosti.

Změna vnitřní implementace má být možná
bez přepisování nesouvisejících testů.

Každé zjednodušení musí zachovat požadovanou správnost,
bezpečnost, izolaci, oprávnění a obnovitelnost.

## 8. Review the resulting system

Před dokončením posuď výsledný kód jako celek.

Odstraň nepotřebnou logiku, nahrazené mechanismy
a duplicity vzniklé změnou.

Zvaž, zda bys při znalosti všech nalezených problémů
navrhl dnešní výsledné řešení znovu stejným způsobem.

Pokud ne, přehodnoť návrh před další opravou.

Neprováděj nesouvisející refaktory mimo rozsah práce.

## 9. Model and backend responsibilities

Model odpovídá za interpretaci přirozeného jazyka, návaznost
konverzace, výběr relevantních informací, plánování
a rozhodnutí, zda potřebuje upřesnění.

Backend odpovídá za dostupnost dat, oprávnění, doménové
invarianty, integritu, schválení a provedení deklarovaných
operací.

Nástroje poskytují fakta a provádějí explicitně vyjádřený
záměr. Chybějící argument nesmí implicitně vyvolat obchodní
rozhodnutí.

Interpretace modelu sama nesmí vytvořit oprávnění
ani obejít požadované schválení.

Před přidáním programatického rozhodování ověř, zda problém
nevzniká nedostupností dat, nevhodným kontraktem nástroje
nebo nedostatečnou interpretací modelu.

Nevytvářej programatické náhrady schopností modelu, jako jsou
heuristiky pro interpretaci přirozeného jazyka, určování
návaznosti konverzace nebo výběr relevantního záznamu.
Výjimku zdůvodni konkrétní doménovou invariantou nebo
bezpečnostní hranicí.

Kvalitu interpretace ověřuj evaly. Správnost a vynucení
systémových hranic ověřuj deterministickými testy.

Když eval neprojde, nejdřív urči příčinu:

| Příčina | Kde ji řešit |
|---|---|
| Model nepochopil návaznost | Kontext, instrukce, model |
| Model neviděl existující záznam | Dostupnost dat a nástroje |
| Model zbytečně položil otázku | Instrukce, model |
| Model vybral cizí záznam | Backend musí přístup odmítnout |
| Model opakovaně provedl stejnou operaci | Idempotence backendu |
| Model obešel schválení | Autorizační mechanismus |
| Model vyvolal úkon vynecháním argumentu | Kontrakt nástroje |

Platí pro rozhovory, Hlídače, telefon i budoucí nástroje.
