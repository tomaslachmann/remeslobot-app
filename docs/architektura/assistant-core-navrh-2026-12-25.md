# Cílová architektura jádra Báry (dohoda nad auditem a odpovědí Codexu)

## Třetí kolo (25. 12. 2026, večer): čtyři ověření proti kódu, bez hledání shody s Codexem

Jen čtení, `origin/main` `87e43cd96` a hlava PR #2311 `6e0e5f96e`. Nic neběželo (žádný test, žádný model). Co je úsudek a co jsem neověřil, je označeno. Oddíly C a D níž jsou podle tohoto kola opravené; tabulka pořadí v A je nahrazená tabulkou tady.

### Pro zakladatele

**Co se potvrdilo.**
- Díra, kterou našel Codex u #2373, je skutečná: když tah spadne těsně po zápisu platby a mezitím přijde jiná platba, obnovený tah dostane původní větu se starým zůstatkem a dnešní kód ji označí za čerstvou. Vzácné, ale jde o peníze.
- Holé „Ano.“ může i na dnešním main schválit kartu se zprávou zákazníkovi, když se Bára v téže odpovědi ptala na něco jiného. Dnešní pravidlo hlídá „kartu jsi mu ukázala“, ne „na kartu ses ptala“.
- Bára si může do paměti zapsat částku, kterou si sama odvodila, zapíše se jako „řekl mi to řemeslník“ (výchozí hodnota) a kontrola částek jí pak věří. Zápis do paměti dnes nic nekontroluje.

**Co doporučuji místo čeho.**
1. *#2373: zůstat u hlídání změn přes hranici transakcí, ne přejít na opakované čtení.* Opakované čtení jsem prošel poctivě: je přesnější (chytí i změny, které dnes nehlídáme), ale nejde jím levně udělat značku „dřívější stav“, kterou Bára dostává u starých výsledků (rozhodnutí 18. 12.), takže by vedle něj hlídání verzí stejně zůstalo a měli bychom dva mechanismy místo jednoho. Díru s obnoveným tahem zavře jedno pravidlo: výsledek volání, které se po pádu provádí podruhé, je v dalších zprávách vždy „dřívější stav“.
2. *„Ano.“: jedna definice, zpřesnění toho, co už máme.* Když Bára v poslední odpovědi položila otázku tlačítky, platí „Ano.“ jen pro karty, na které se ta otázka ptala. Když se neptala tlačítky, platí jako dnes pro karty, které právě předložila. Model už dnes u otázky uvádí, kterých karet se týká; kód to jen začne brát vážně. Žádný nový mechanismus, žádný slovník.
3. *Paměť: původ rozhoduje o důvěře.* Částka z paměti je oporou, jen když ji řekl člověk. Co si Bára odvodila sama, smí říct jako domněnku, ne jako fakt.
4. *Výkonnostní rozpočet:* místo „nic se nesmí zhoršit“ platí „každé zhoršení má důvod a vyhodnocený dopad na celý scénář“.

**Proč je to lepší dlouhodobě.** Jeden mechanismus čerstvosti s důkazem místo dvou; „Ano.“ má jednu větu definice místo sedmi odrážek výjimek, které přibývají s každým PR; paměť přestane sama zvyšovat důvěryhodnost toho, co do ní Bára napsala.

**Konečné pořadí.**

| # | Krok | Velikost | Kdy |
|---|---|---|---|
| 1 | „Ano.“ platí jen pro kartu, na kterou se Bára ptala (mění chování, po vašem ano) | asi 4 soubory + živá zkouška | před pilotem, hned |
| 2 | #2373 hranice transakcí, verze jednou, obnovené volání = dřívější stav | asi 15 souborů | před pilotem |
| 3 | jedno načtení podkladů kontroly (smí běžet souběžně s 2) | asi 12 | před pilotem |
| 4 | #2372 seznam vložených záznamů paměti | asi 10 | před pilotem |
| 5 | původ částí výsledku nástroje | asi 12 | před pilotem |
| 6 | původ vzpomínky při kontrole částek (po vaší odpovědi) | asi 6 | před pilotem |
| – | #2371, historie jako zprávy, čerstvost uvnitř zprávy, opakované čtení jako doplněk | | po pilotu |

**Otázky (doslova):**
1. „Když se Bára v poslední odpovědi ptala tlačítky na něco jiného než na čekající kartu, má holé ‚Ano.‘ kartu neschválit a Bára se napřed doptat?“ Doporučuji: **Ano, před pilotem.** Cena: v tom případě jedna otázka navíc; ťuknutím jde karta schválit vždy.
2. „Smí být oporou částky to, co si Bára do paměti zapsala sama, aniž jí to řekl řemeslník?“ Doporučuji: **Ne jako fakt.** Oporou je jen paměť, kterou řekl člověk (řemeslník, seznámení, zákazník s potvrzením); vlastní postřeh smí zaznít jen jako domněnka. Při zápisu částky „řekl mi to“ kód ověří, že to řemeslník opravdu řekl, jinak ji uloží jako vlastní postřeh. Tím se zároveň odpovídá na otázku 3 z A (vzpomínka u výsledku nástroje se řídí stejným pravidlem).

### T1. #2373: hranice transakcí, nebo opakované čtení?

**(a) Scénář přehrání akce: dosažitelný (ověřeno čtením kódu, test neběžel).**
1. `ToolCalls::apply()` provede `record_payment`; akce commitne platbu a zůstatek (`RecordManualPayment.php:92-99`). Proces spadne před `ToolMemory::record()` (`ToolCalls.php:214`) nebo před krokem s výsledkem (`:217`).
2. Než se tah obnoví (po `retry_after` fronty a backoffu, `AssistantTurns.php:143-154`; přesné hodnoty jsem nečetl), zapíše jiná cesta další platbu k téže faktuře. Tah na stejném rozhovoru neběží, ale jiný uživatel, jiný rozhovor nebo aplikace ano.
3. Obnovený tah volání zopakuje se stejným klíčem (`ToolCalls.php:103-105`, `$resumed = true`, krok s výsledkem chybí, `:205`). `Actions::run` vrátí uložený výsledek (`InvocationLog.php:243-260`, `replayed: true`), nástroj z něj složí větu s původním zůstatkem a `touching(faktura)` (`RecordPaymentTool.php:137-152`).
4. `ToolMemory::record()` spočítá verzi teď (`ToolMemory.php:91`), tedy už s cizí platbou. Starý zůstatek má novou verzi a nikdy nezastará; v dalším tahu je oporou částky (`ToolMemory.php:170-173`).
Totéž platí pro každou akci, jejíž výsledek nese stav (`ChangeJobStatus`), a pro navržený xmin, kdyby se hranice zachytila až při obnově.

**(b) Opakované čtení, na skutečném kódu.**
- *Které výsledky dnes slouží jako opora z dřívějšího tahu* (plné přehrání, bez chyby, s `about`, mimo `OwnWording`; `ToolMemory.php:170-173`, `CheckFacts.php:94-104`): čtení `get_record` (`GetRecordTool.php:98`), `list_records` první stránka (`ListRecordsTool.php:128`), `search_records` (`:175`), `person_contact` (`:105-108`), `read_file` s krátkým textem (`:145-217`); akce `record_payment` (`:152`), `change_job_status` (`JobStatusChange.php:77,101`), `open_person_room` (`:100`) a každá akce s `actionInvocationId` (`SnapshotVersions.php:53-55`). Oporou nejsou: `get_total`, `job_work_balance`, `read_price_list`, výsledky s kartou (`inputOnly`), nástroje s vlastním zněním (`remember`, zápisník, dokument, protokol, zápis poptávky, otázky).
- *Determinismus:* není zaručený. Čtení záznamu počítá s dneškem a s `now()` (`InvoiceBilling.php:67,88,189` stav úhrady podle dne; `JobsRecordKind.php:144,256`, `VisitsRecordKind.php:74`). Otisk se tedy může změnit jen plynutím času; to je chyba na bezpečnou stranu (Bára čte znovu), ale opora z dřívějšího tahu by přes půlnoc padala. Jestli tyto hodnoty skutečně mění text výsledku, jsem řádek po řádku neověřil. `search_records` model nevolá (import `Ai\Tool` je jen definice nástroje).
- *Akce opakovat nejde.* Pravidlo „výsledek akce není oporou v dalším tahu“ by stačilo, ale mění chování: „Zapsáno, zbývá 10 400 Kč“ by o zprávu později oporou nebylo a Bára by četla fakturu znovu.
- *Cena:* kód neví, kterou částku kontrola použije (číslice nečte, ADR 0041), takže by musel znovu provést všechna plně přehraná čtení z okna paměti při každé kontrole odpovědi s blokem paměti (tedy skoro každá odpověď od druhé zprávy). To je K spuštění nástroje (každé několik až desítky dotazů) proti dnešním 5 dotazům za všechny záznamy naráz (`SnapshotVersions::changed()` je dávkové, `:82-96`). Ušetří se 10 dotazů na každé volání nástroje. Vychází to zhruba nastejno, jen se práce přesune na cestu odpovědi.
- *Oprávnění a izolace:* opakované čtení by běželo aktérem aktuálního tahu v `CompanyContext::run()`, tedy správně (a přísněji než dnes: co už nesmí vidět, oporu nedá). Vyžaduje ale značku „čisté čtení“ na nástroji, protože některá čtení mají vedlejší účinek nebo stránkování.
- *Značka zastaralosti pro model:* tady opakované čtení selhává. Značka `STALE` vzniká při sestavení promptu (`ToolMemory.php:146`, `ToolMemoryBlock.php:42,71-73`) pro každý záznam okna. Opakovaným čtením by to znamenalo spustit všechny nástroje okna na začátku každého tahu. Bez značky by Bára stará nepeněžní fakta (stav zakázky, termín) říkala jako platná; to je krok zpět proti rozhodnutí 18. 12. (#1717 varianta B).
- *Výmaz:* `TurnReferences` potřebuje jen ID (`:42` bere `array_keys`); verze nepotřebuje v žádné variantě.
- *Co by se smazalo:* `SnapshotVersions.php` (164 řádků), `ChangesLinkedRecord` na 8 typech a `LeavesRecordUnchanged` na nejméně 12 typech (jiného čtenáře než `SnapshotVersions` nemají, ověřeno grepem), `watching()`/`WatchedAddresses`, sloupec `about`. Ale jen kdyby zmizela i značka `STALE`. *Přibylo by:* rozhraní čistého čtení na asi 6 nástrojích, opakovač čtení v kontrole, otisk výsledku v záznamu paměti, strop počtu opakování.

| | Hranice transakcí (xmin) | Opakované čtení |
|---|---|---|
| Co garantuje | od zachycení hranice necommitla žádná cizí událost měnící hlídané záznamy | tentýž nástroj se stejným vstupem vrací teď totéž |
| Souběh při čtení | správně, s důkazem (C) | správně bez důkazu (čte se teď) |
| Přehrání akce po pádu | správně s pravidlem „obnovené volání má hranici 0“ | akce nejde opakovat; oporou by nebyla |
| Co nechytí | nový záznam, který po čtení přibyl; zápis bez události; vazbu bez značky na typu (`SnapshotVersions.php:36-37`) | nic viditelného ve výsledku; falešně zastará plynutím času |
| Značka `STALE` pro model | ano, týmž mechanismem | ne (nebo spuštění všech nástrojů okna každý tah) |
| Dotazy: volání nástroje | 1 (hranice) + 1 u akce; dnes 10 až 12 | 0 |
| Dotazy: sestavení kontextu / kontrola | 5 / 5 jako dnes (po #2372 jen jednou) | 0 / K spuštění nástrojů |
| Kód | úprava jedné třídy, mizí `column()`, `latest()` při zápisu, druhé volání | mizí verze jen bez značky; přibývá opakovač a rozhraní |
| Riziko | úplnost značek na typech událostí (tichá díra při novém typu) | nedeterministický výstup, vedlejší účinky čtení, cena na cestě odpovědi |

**Doporučení: hranice transakcí, jeden mechanismus pro značku i oporu.** Důvod je značka `STALE`: dokud ji chceme, verze potřebujeme, a pak je druhý mechanismus jen další kód. Opakované čtení má jednu skutečnou přednost (nezávisí na úplnosti značek u událostí); jako doplněk pro oporu částek má smysl až po pilotu, pokud měření nebo zkoušky ukážou, že nám nehlídané změny utíkají. Proti zadání z druhého kola dvě zjednodušení a jedno doplnění:
- Verze se při zápisu nepočítají vůbec: uloží se hranice, ID a vlastní akce. `latest()` běží jen při čtení (kontext, kontrola).
- **Obnovené volání** (`$resumed` v `ToolCalls::apply()`, verdikt vzatý z kroku) dostane hranici `0`: jakákoli cizí událost na jeho záznamech ho označí za dřívější stav, takže v dalších tazích oporou není a v bloku nese značku. Je to konzervativní i pro obnovené čtení (to čte čerstvě), cesta je vzácná a nevyžaduje změnu schématu. Přesnější varianta (hranice uložená v kroku s rozhodnutím, který vzniká před provedením) je možná později.
- V témže tahu zůstává přehraný výsledek akce oporou jako „stav ve chvíli původního provedení“. To je vědomá mez (stejná jako u čerstvosti uvnitř zprávy).

### T2. Holé „Ano.“

**Jak to dnes je (main i hlava PR).** Kterou kartu věta myslí, rozhoduje model voláním `answer_card(proposal_id, said)` (`AnswerCardTool.php:53-61`). Kód hlídá hranice: `said` jsou doslova jeho slova z tahu (`HisWordsInTurn`, nejméně 2 znaky), kartu viděl (`CardInReach.php:81-84`) a karta je „na řadě“ (`:91-111`): patří mezi karty, které **předložil** tah poslední odpovědi Báry (`PresentedCards.php:39-60`: tah ji založil, výsledek nástroje o ní mluvil, otázka nástrojem ji jmenovala, poslední odmítnutí nad ní, žádost o podpis, navazující karta), a po odpovědi nepřibyla jiná. PR #2311 `CardInReach` nemění; rozšiřuje „předložené“ o čekající zprávu, kvůli které `write_customer` odmítl (`WaitingOwnText.php` v PR, `->about($card->id)`), zužuje je na závěrečnou odpověď tahu (`PresentedCards.php` v PR, `$endsTurn`) a odmítnutí `answer_card` přestává ukládat do paměti nástrojů (`AnswerCardTool.php` v PR, `->inAnswer()`).

**Proč jednou prošlo a jednou ne.** Kód by kartu v obou případech pustil (byla předložená). Rozdíl dělá model: jednou `answer_card` zavolal, jindy ne a doptal se. U dřívějších neúspěchů (#2311 k6) navíc model četl z paměti nástrojů staré odmítnutí; to PR opravuje. Přesný průběh živé zkoušky jsem neviděl, jen komentáře v kódu PR.

**Dosažitelnost na dnešním main: ano.** `CardInReach.php:104`: předložená karta je na řadě, kdykoli po odpovědi nepřibyla jiná. Na to, jestli se odpověď ptala na něco jiného, se tahle větev nedívá, ani když otázku položil nástroj a kód to ví (`question_cards = []`); pravidlo `AFTER_QUESTION` (`:108`) platí jen pro karty, které přišly až po odpovědi. Schválená karta se zprávou odejde zákazníkovi přes vykonavatele.

**Jedna definice (zpřesnění `PresentedCards`, žádný nový mechanismus):**
> Věta řemeslníka smí vyřídit kartu, na kterou ukazuje poslední odpověď Báry. Když odpověď nesla otázku položenou nástrojem (`question_cards` v záznamu odpovědi), ukazuje jen na karty té otázky; otázka o ničem z čekajících věcí neukazuje na žádnou. Když otázku nástrojem nenesla, ukazuje na karty, které její tah předložil. Kdo to určí: model polem `proposal_ids` u `ask_for_decision` (existuje, `AskForDecisionTool.php:57`), kód z kroků tahu jinak.

Změna: v `PresentedCards::by()` vrátit jen `QuestionCards::stored()`, když není `null`. Zbytek `CardInReach` i texty pro model zůstávají (pro kartu mimo otázku už existuje `NOT_ASKED` + `NOTHING_PRESENTED`: „Jestli ses ho v ní na něco ptala a jeho slova na to odpovídají, zařiď napřed to.“). Otázku ano/ne má Bára podle instrukcí klást nástrojem už dnes (`instructions.md:37-38`), takže kód o ní ví.

| Scénář | Dnes | Po změně |
|---|---|---|
| 1. Bára připraví zprávu, odpověď bez otázky nástrojem („Mám to tak poslat?“ textem) → „Ano.“ | schválí | schválí |
| 2. Bára připraví zprávu a tlačítky se zeptá na jinou věc („Mám mu poslat i fakturu?“) → „Ano.“ | schválí kartu, když ji model vybere | karta se nezapíše; Bára vyřídí svou otázku a na kartu se zeptá |
| 3. Starší karta čeká, Bára se na ni zeptá nástrojem s jejím id → „Ano.“ | schválí | schválí |
| 4. Bára se tlačítky ptá na kartu A a týž tah založil kartu B → „Ano.“ | na řadě obě, vybírá model | jen A; B počká na vlastní otázku nebo ťuknutí |
| 5. Bára připraví zprávu a otevřenou otázku napíše textem („Do kdy to mám blokovat?“) → „Ano.“ | rozhoduje model | rozhoduje model (kód text nečte, ADR 0041) |

Scénář 5 je zbytek, který kód zavřít neumí bez čtení češtiny. „Ano.“ ale není odpověď na otevřenou otázku, takže výklad „myslí kartu“ je tam rozumný; odpověď „Do pátku.“ model na kartu nezapíše. Pokud by živé zkoušky ukázaly, že to nestačí, další krok je klást nástrojem i otevřené otázky (změna instrukce, ne jádra).

**Před pilotem: ano.** Následek je zpráva zákazníkovi, kterou řemeslník nechtěl teď poslat. Znění karty viděl a prošlo kontrolou, takže nejde o cizí obsah, ale o nechtěné odeslání. **Velikost:** `PresentedCards.php` (pár řádků), testy `CardInReach`, věta v ADR 0049 a v mapě jádra; asi 4 soubory, risk-r, mění chování. Riziko: Bára se zeptá nástrojem na právě založenou kartu a nedá její id; první „Ano.“ se pak nezapíše a doptá se (bezpečný směr). Ověřit třemi živými přehráními scénářů 1, 2 a 4 (Haiku, do $1).

### T3. Původ vzpomínky

- Paměť původ nese: `MemoryOrigin` (`said`, `observed`, `onboarding`, `from_customer`; `Memories/MemoryOrigin.php:10-15`) a při vybavení se píše větou u každé vzpomínky (`Recollections.php:130`, `heardAs()`: „řekl ti to přímo ten, s kým teď mluvíš“ × „tvůj vlastní postřeh… neověřeno, řekni to jako domněnku“).
- Původ ale určuje model polem `origin` a **bez pole je `said`** (`RememberTool.php:171`). Zápis neprochází žádnou kontrolou opory: `run()` ověří číslo účtu, pole `affects_customer_or_money` a subjekt, text nečte a se slovy řemeslníka ho neporovná (`:160-207`). Fakt s částkou je výslovně povolená drobnost (popis třídy).
- Kontrola částek stálé paměti věří bez ohledu na původ: „Částka ze standing_memory má oporu, když slova u ní sedí na to, k čemu si ji parťák pamatuje“ (`ConversationAnswerCheck.php:24`).
- **Smyčka je dnes dosažitelná:** Bára odvodí částku → `remember` (výchozí `said`) → v dalším tahu je ve stálé paměti nebo se vybaví u výsledku → kontrola ji uzná. V tahu zápisu oporou není (`OwnWording`, `CheckFacts.php:106-110`), o tah později ano. Brzdí to jen věta ve výsledku nástroje („řekni mu, k čemu to patří“).
- **Nejmenší uzávěr (úsudek, dvě malé změny):** (1) v instrukci kontroly jedna věta: částka z paměti má oporu jako fakt, jen když ji podle věty o původu řekl člověk; vlastní postřeh ne. (2) při zápisu paměti s původem `said` a penězi (`about_money`) pustit existující kontrolu opory ve slovech řemeslníka; bez opory se uloží jako `observed`, neodmítá se. Jak přesně se existující kontrola slov na `remember` napojí, jsem neověřoval.

### T4. Výkonnostní rozpočet

Opraveno v C: zhoršení metriky je dovolené s doloženým důvodem a vyhodnoceným dopadem na celý scénář; latence harnessu = doba tahu minus délka sjednocení intervalů volání modelu (souběžná volání se nesčítají).

---

## Změny po druhém kole (připomínky Codexu k návrhu)

1. **#2373: můj algoritmus byl chybný, Codex má pravdu.** Hranice jako poslední `seq` selže, protože `seq` se commituje mimo pořadí (`Events/Internal/Cursor.php:14-17`). Nový algoritmus s důkazem je v C (Garance čerstvosti) a v zadání #2373; `SnapshotVersions::changed()` se mění.
2. **`RestoredTurn` je líný.** Cesta, která dnes uložené volání nečte, ho číst nezačne. `TurnRestore::prompt()` zůstává (má dalšího volajícího, `DrawerSearchFollowUp.php:33`; moje původní kritérium to přehlédlo).
3. **Anotace jsou typované** (`ContextAnnotations` v `Assistant/Context`) a mají pravidlo, co do nich nepatří.
4. **Ticket „původ částí výsledku“ nemění, čemu kontrola věří.** Podklady kontroly zůstanou textově stejné. Jestli má vzpomínka u výsledku platit jinak než dnes, je otázka pro zakladatele (A, otázka 3).
5. **Výkonnostní rozpočet:** nový oddíl stránky a kritérium kroků 1–4. Napřed změřit, limity až z čísel.

Kde s Codexem nesouhlasím: nikde věcně. U bodu 4 jen upřesňuji stav: vzpomínka přilepená k výsledku je oporou částky už dnes, a to podle pravidla pro výsledek nástroje, ne pro paměť (B.3).

## A. Pro zakladatele

**Na čem se s Codexem shodujeme.** Nepřepisovat, karty a hlídání změn nechat, pořadí #2373 → #2372, #2371 odložit. Všech pět jeho nových nálezů jsem v kódu našel; ve čtyřech má pravdu proti mému auditu:
- Kontrola odpovědi řemeslníkovi čte tentýž uložený rozhovor 3× až 5× (jeho tabulka sedí přesně).
- Jedno volání nástroje počítá verze záznamů dvakrát, celkem 10 dotazů. V auditu jsem to nazval drobností; drobnost to není, protože každá nová vazba zdraží všechny nástroje.
- K výsledku nástroje se lepí vybavená paměť a pokyny jádra a kontrola částek to dostane jako jeden „výsledek“. To jsem v auditu nezachytil.
- Můj audit se ptal jen „má to důvod existovat“. Jeho čtyři otázky (potřebujeme zvláštní mechanismus? nemáme data jinde? kolik práce na tah?) jsou lepší měřítko a přebírám je do review.

**V čem se neshodujeme (dvě věci, obě malé).**
1. *Čerstvost částky přečtené v téže zprávě.* Codex chce hlídat změnu i u ní. Nedoporučuji před pilotem: okno jsou vteřiny, a hlavně by Báře zastaralo její vlastní čtení, když v téže zprávě zapíše platbu („z 18 400 po platbě 8 000 zbývá 10 400“ by kontrola vrátila). Tenhle falešný nález známe ze zkoušky 24. 12. mezi zprávami; rozšířili bychom ho.
2. *Stejné ID, jiný obsah v paměti nástrojů.* Dnes to nastat nemůže (na jednom rozhovoru běží nejvýš jeden tah a přepis dělá jen běžící tah). Stačí pojistka na jeden řádek a test, ne verzování.

**Cílová architektura větami.**
- Jediný zdroj pravdy o tom, co Bára v tahu dostala, je uložený rozhovor tahu (záznam volání modelu). Nově nese vedle textu i původ částí: které záznamy paměti nástrojů v něm jsou a co je u výsledku nástroje výsledek, co vybavená paměť a co pokyn jádra.
- Text pro model se z toho odvodí beze změny jediného znaku. Podklady kontroly a obnova po pádu čtou tentýž záznam, jednou na jedno vyhodnocení odpovědi.
- Kód už nikde nehledá ve vlastním textu a nic nepočítá dvakrát.
- Čerstvost částek: částka z téže zprávy platí ke chvíli, kdy ji Bára přečetla. Částka z dřívější zprávy platí, jen když se záznam do kontroly odpovědi nezměnil (rozhodnutí 24. 12. beze změny). V pochybnosti se bere jako změněná a Bára čte znovu. Peníze a zprávy zákazníkům dál ověřuje kód při provedení akce.
- Doménové zůstává vše ostatní: karty jako čekající krok, deník tahu, hlídání změn, kontrola částek, stopa pro výmaz.

**Pořadí (vše před pilotem kromě posledního řádku; žádný krok nemění, co Bára říká).**

| # | Krok | Velikost | Riziko |
|---|---|---|---|
| 1 | #2373 verze záznamu jednou a ke chvíli čtení | asi 15 souborů | R |
| 2 | nový: jedno načtení podkladů kontroly (smí běžet souběžně s 1) | asi 12 | R |
| 3 | #2372 seznam vložených záznamů paměti v uloženém rozhovoru | asi 10 | R |
| 4 | nový: původ částí výsledku nástroje (čemu kontrola věří, se nemění) | asi 12 | R |
| po pilotu | #2371, historie jako skutečné zprávy, čerstvost uvnitř zprávy | | |

Každý krok 1–4 přiloží měření: počet dotazů na volání nástroje a na vyhodnocení odpovědi před a po.

**Otázky k rozhodnutí (doslova):**
1. „Co garantujeme o částce: z téže zprávy platí ke chvíli čtení, z dřívější zprávy jen když se záznam do kontroly nezměnil, akce ověřuje kód při provedení?“ Doporučuji: **Ano, takhle; hlídání změn uvnitř zprávy až po pilotu.**
2. „Založit dva nové tickety pod #1819 (jedno načtení podkladů kontroly; původ částí výsledku nástroje), začít v pořadí z tabulky a mapu jádra s čtyřmi otázkami Codexu dát jako stránku do docs?“ Doporučuji: **Ano; stránka `docs/architektura/assistant-core.md`** (ta složka už existuje).
3. „Smí být oporou částky i to, co se Báře vybavilo z paměti u výsledku nástroje, a podle jakého pravidla?“ Dnes smí, a posuzuje se jako výsledek nástroje. Doporučuji: **Ano, ale podle pravidla pro stálou paměť: dokládá, co si Bára pamatuje a k čemu, ne co platí teď.** Scénáře jsou v D u ticketu o původu.

---

## B. Ověření pěti nálezů

| # | Nález Codexu | Verdikt | Jádro důkazu |
|---|---|---|---|
| 1 | Prompt se při kontrole obnovuje 3–5× | **Potvrzeno**, počty sedí | `TradesmanAnswerChannel.php:110,124`, `MeasuredReads.php:36,40`, `CheckFacts.php:79` |
| 2 | Verze se počítají dvakrát, 5 + 5 dotazů | **Potvrzeno** (s upřesněním) | `ToolMemory.php:91`, `TurnReferences.php:42`, `SnapshotVersions.php:112,144-147` |
| 3 | Původ dat ve výsledku není oddělený | **Potvrzeno strukturálně**, dopad na částky neprokázán | `ToolCalls.php:241`, `TurnContext.php:152`, `CheckFacts.php:81`, `MeasuredReads.php:54` |
| 4 | Čerstvost se liší podle hranice tahu | **Potvrzeno**; s navrženou nápravou nesouhlasím | `CheckFacts.php:76-82` proti `:94-104` |
| 5 | `upsert` může změnit obsah pod stejným ID | **Částečně**: v kódu ano, dnes nedosažitelné | `ToolMemory.php:62-75`, `ToolCalls.php:205-214`, `TurnJournal.php:101-121` |

### B.1 Opakované obnovení promptu

Jedno `TurnRestore::prompt()` (`Internal/TurnRestore.php:107-115`) = SELECT kroků tahu (`TurnJournal.php:186-191`) + SELECT záznamu volání (`Ai/Calls/ModelCalls.php:33-36`) + dekódování celého promptu i odpovědi kodekem (`:89-97`). „Volání modelu“ v popisu Codexu je čtení řádku `model_calls`, model se nevolá.

Cesta `OutgoingText::checked()` (`Outgoing/OutgoingText.php:112`) → `checks()` → `evidence()`:

| Větev | `prompt()` v `checks()` | v `evidence()` | Celkem | SELECT kroků + volání | 
|---|---|---|---|---|
| tah sečetl peníze (`:112` skončí na `summed`) | 1 (`:110`) | 2 (`:124`, `CheckFacts:79`→`TurnRestore:90`) | **3** | 6 (+1 kroky v `TotalsCheck.php:38`) |
| prompt nese blok paměti | 1 | 2 | **3** | 6 (+1) |
| přečtený záznam s penězi, bez bloku | 3 (`:110`, `MeasuredReads:36`, `:40`→`TurnRestore:90`) | 2 | **5** | 10 (+1) |
| kontrola se nespustí | 3 | 0 | **3** | 6 (+1) |

Navíc v téže kontrole, mimo tabulku Codexu: `earlierResults()` znovu čte okno paměti (2 dotazy, `ToolMemory.php:181-236`) a verze (5 dotazů, viz B.2), přestože totéž okno a tytéž verze četlo sestavení kontextu (`ToolMemory.php:144-146`). Nález a druhý pokus (`TradesmanAnswerChannel::MAX_FINDINGS = 2`) všechno zopakuje.

Po kroku 2 a 3: 2 SELECTy na vyhodnocení (kroky, záznam volání) + 1 načtení záznamů paměti podle ID + verze.

### B.2 Dvojí výpočet verzí

- `ToolCalls.php:214` → `ToolMemory::record()` → `about()` → `SnapshotVersions::of()` (`ToolMemory.php:60,91`).
- `ToolCalls.php:217` → `ToolStepJournal::recordResult()` (`Internal/ToolStepJournal.php:42`) → `TurnReferences::of()` → `SnapshotVersions::of()`, z výsledku se vezmou jen klíče (`References/TurnReferences.php:42`).

Jedno `of()` s aspoň jedním ID: 1 dotaz na vlastní agregát (`SnapshotVersions.php:112-113`) + 1 dotaz na každý různý sloupec vazby (`:144-147`). Osm typů s `ChangesLinkedRecord` (`DocumentAssignedToJob`, `DocumentDraftCreated`, `DocumentDraftDeleted`, `DocumentDraftRevised`, `DocumentIssued`, `PaymentRecorded`, `PaymentReversed`, `MemoryRemembered`) deklaruje pole `job_id`, `original_document_id`, `document_id`, `supersedes_id`, tedy 4 sloupce. **5 dotazů, dvakrát = 10.** K tomu:
- +1 dotaz na `causation_id` u výsledku akce, také dvakrát (`:53-55`) → 12;
- + dotaz na adresu u druhu s `WritesOnOtherAggregate` (`:64-73`, TODO v kódu), také dvakrát;
- 18 vygenerovaných UUID na každé `latest()` (9 dvojic typ–pole × 2, `:157-163`), bez dotazu.

Upřesnění proti Codexu:
- Výsledek bez jakéhokoli ID nestojí nic (`:108-110`). Výsledek s ID platí všech 5 dotazů, i když je to třeba člověk, kterého se doklady netýkají: v tom má Codex pravdu.
- Režim bez paměti nástrojů, nástroj na odpověď a `partOfAnswer` (`ToolMemory.php:49`) platí jen jednou (5), přes `TurnReferences`.
- Počet 4 sloupců předpokládá, že `job_id` u všech pěti typů dokladu vyjde jako typovaný sloupec; kdyby u některého vyšel jako pole payloadu, je skupin 5. Přesně to určí test níž.
- Totéž (5 dotazů) se platí ještě jednou při sestavení kontextu (`ToolMemory.php:146`) a jednou při kontrole (`:167`). To je jednou na tah, ne na volání.

### B.3 Lepení původů

- `ToolCalls.php:241`: `"{$outcome->text}\n\n{$memory}"`, vybavená paměť (`TouchedMemories`) do obsahu výsledku.
- `TurnContext.php:147-152`: k poslednímu výsledku rada režimu, připomínka zápisu a věta o useknuté odpovědi.
- `CheckFacts.php:81`: `'result' => $pair[1]->content`, kontrola dostane slepenec.
- `MeasuredReads.php:54`: `explode("\n\n", $result->content, 2)[0]`, zpětný rozbor vlastního textu. Funguje jen proto, že výsledek je dnes JSON na jednom řádku (komentář `:51-52`).

Co k tomu patří a Codex neuvádí:
- Do paměti nástrojů se ukládá čistý text (`ToolCalls.php:214` předává `$announced`, ne slepenec). Směs se tedy týká jen výsledků z téhož tahu.
- Stálá paměť Báry je oporou částky už dnes (`TradesmanAnswerChannel.php:36,133`, instrukce `ConversationAnswerCheck.php:24`). Vybavená paměť s částkou tedy dnes projde jako „výsledek nástroje“, a kdyby byla označená správně, prošla by jako paměť. Chybný výsledek jsem nenašel; chybná je nálepka, a instrukce „slova u ní sedí na to, co ten result říká“ se pak posuzuje proti cizímu textu.
- Pokyny jádra částky nenesou (počet volání, jméno nástroje).

### B.4 Čerstvost podle hranice tahu

Potvrzeno: `results()` vybírá jen podle úspěchu a `OwnWording`, `earlierResults()` navíc podle `SnapshotVersions::changed()`.

Proč nápravu „stejně i uvnitř tahu“ před pilotem nedoporučuji:
- Uvnitř tahu jsou mezi čtením a odpovědí vteřiny, mezi tahy hodiny až dny. Hranice tahu je náhrada za stáří.
- Záznam nejčastěji změní Bára sama v témže tahu (čtení faktury, pak `record_payment`). Její čtení by zastaralo a věta s původní výší by neprošla. To je nález D1 ze zkoušky 24. 12. (audit C.2, poslední řádek), jen o tah dřív.
- Rozlišit „změnila jsem to já“ od „změnil to někdo jiný“ jde (příčina události), ale je to další pravidlo. Po kroku 1 je to levné doplnit, verze u výsledků z tohoto tahu už v `assistant_tool_records` jsou.

### B.5 `upsert` a stabilita ID

- `ToolMemory.php:62-75`: při konfliktu se přepíše `input`, `result`, `is_error`, `created_at`, `about`; `id` zůstane.
- Přepis nastane jen když obnovený tah znovu provede volání, které ještě nemá krok s výsledkem (`ToolCalls.php:205-214`), tedy po pádu mezi řádky 214 a 217, a jen u tahu ve stavu Running.
- Další tah na stejném subjektu nevznikne, dokud ten první běží (`TurnJournal.php:101-121`, unikátní index). Cestu, která by skončený tah vrátila do Running, jsem nenašel (stav Running nastavuje jen založení tahu: `TurnJournal.php:117`, `TurnFollowUps.php:42`).
- Dosah paměti řemeslníka je přesně jeho subjekt (`Modes/Tradesman/TradesmanMode.php:157-160`) a `unchangedIn()` volá jen `TradesmanAnswerChannel`.

Závěr: dnes nedosažitelné. Dosažitelné by to bylo v režimu s dosahem přes víc subjektů (`CustomerToolMemory::reach`), kdyby začal používat dřívější výsledky jako oporu. Pojistka: při konfliktu přepsat i `id`. Starý odkaz pak nenajde nic a záznam oporu nedá (bezpečná strana).

### B.6 Jak to změřit testem (bez klíčů, slepý fake modelu; nespouštěl jsem)

- **Kontrola odpovědi:** integrační test tahu řemeslníka se čtením faktury, `DB::listen` na všech spojeních, spočítat SELECTy nad `assistant_turn_steps` a `model_calls` od vstupu do `OutgoingText` po verdikt. Dnes čekám 11, po kroku 2 nejvýš 2. Vzor počítání dotazů je v `tests/Feature/Memories/TouchedMemoriesTest.php`.
- **Souběh verzí:** integrační test se dvěma spojeními mimo obalovou transakci testu, scénář v zadání #2373.
- **Verze:** test jednoho `ToolCalls::run()` se čtecím nástrojem s jednou adresou, spočítat SELECTy nad `domain_events`. Dnes čekám 10, po kroku 1 nejvýš 2. Druhá varianta zaregistruje zkušební typ události s novým polem vazby: počet dotazů na volání nástroje se nesmí změnit.

---

## C. Návrh stránky `docs/architektura/assistant-core.md`

```markdown
# Jádro asistenta: co Bára v tahu dostane a kdo to čte

Mapa pro každý PR do `Assistant/Internal`, `Assistant/Context`, `Assistant/ToolMemory`,
`Assistant/ClaimChecks` a `Assistant/Outgoing`. Rozhodnutí jsou v ADR 0040 (retence), 0041 (port
`Ai`), 0049 (karta jako čekající krok); tady je jen to, jak do sebe zapadají.

## Tok jednoho tahu

1. **Kontext** (`TurnContext::build()`): vrstvy 1–6 z režimu, firmy, subjektu, paměti nástrojů
   a vstupů. Skládá se jednou; obnovený tah ho neskládá znovu.
2. **Volání modelu**: celý `Prompt` a odpověď se uloží do `model_calls` v kanonickém formátu.
3. **Nástroje** (`ToolCalls`): brána, krok s rozhodnutím, provedení, krok s výsledkem. Výsledek jde
   modelu jako `ToolResult` a (čistý text) do paměti nástrojů pro další tahy.
4. **Další volání modelu** s prodlouženým rozhovorem, dokud model volá nástroje.
5. **Odpověď** (`OutgoingText`): formální kontrakt, kontrola tvrzení, pak odeslání nebo karta.
6. **Karta** je čekající krok rozhovoru (ADR 0049): tah na člověka nečeká, akci provede
   vykonavatel mimo tah a stav ověří kód při provedení.

## Jediný zdroj pravdy

**Co model v tahu dostal, říká uložený `Prompt` posledního kroku `model_reply`.** Nic jiného.
`Prompt` je anotovaný: vedle textu nese původ svých částí.

| Část | Kde v `Prompt` | Původ |
|---|---|---|
| ústava, režim, firma | `stablePrefix[0..2]` | kód a nastavení firmy |
| stálá paměť | `stablePrefix[3]` | paměť Báry |
| subjekt a historie | `system` | rozhovor |
| paměť nástrojů | `system` + `annotations.tool_memory`: `[{id, shown: full|stale|marker}]` | `assistant_tool_records` |
| výsledek nástroje | `ToolResult::$content` | nástroj |
| vybavená paměť u výsledku | `ToolResult::$notes` s původem `recalled` | paměť Báry |
| rada režimu, připomínka zápisu, useknutá odpověď | `ToolResult::$notes` s původem `core` | jádro |

Překladač providera z toho složí text pro model (`content` a poznámky oddělené prázdným
řádkem). Anotace providerovi neposílá. Je to tatáž dvojice jako `for_prompt_annotated` →
`for_prompt` v Codexu: jeden výběr, dvě čtení.

> Anotace popisují původ a podobu obsahu předaného modelu. Doménový stav, rozhodnutí
> a obchodní pravidla zůstávají mimo ně.

Do anotace tedy patří „záznam X byl vložen celý“, ne „záznam X je platný“ ani „smí doložit
částku“; to počítá kontrola z aktuálního stavu. Port `Ai` anotace jen nese (JSON objekt);
v doméně je čte a zapisuje jediná typovaná třída `Assistant/Context/ContextAnnotations`
(`toolMemory: list<PresentedRecord>`, `shown` je enum).

Ostatní sklady pravdu o kontextu nedrží:
- `assistant_turn_steps`: kostra kroků bez obsahu (obnova, deník, výmaz).
- `assistant_tool_records`: čistý výsledek nástroje a čeho se týká, pro další tahy (14 dní).
- `conversation_entries`, `room_messages`: co viděl člověk.

## Kdo co čte

- **Obnova tahu** (`TurnRestore::resumed()`): `Prompt` a odpověď posledního kroku.
- **Kontrola odpovědi**: jeden `RestoredTurn` na jedno vyhodnocení kandidátní odpovědi
  (`TurnRestore::turn()`): kroky, `Prompt`, úspěšná volání s výsledky a anotace. Vytvoří ho
  `OutgoingText`, dostanou ho `OutgoingChannel::checks()` i `evidence()` a přes ně `CheckFacts`,
  `MeasuredReads` a `TotalsCheck`. Je líný: kroky i uložené volání načte až první, kdo se
  zeptá, a nejvýš jednou. Kanál, který se neptá, nic nenačte. Žije jen po dobu toho
  vyhodnocení, žádná cache.
- **Opora z dřívějších tahů**: ID z `annotations.tool_memory` se `shown: full`, záznamy se načtou
  podle ID a ověří `SnapshotVersions::changed()`.
- **Stopa pro výmaz** (`TurnReferences`): ID z výsledku, která `ToolCalls` už má; verze nepočítá.

## Pravidlo o předávání

> Informace, kterou jádro jednou získalo nebo vytvořilo, se předává dál ve strukturované podobě.
> Každé její nové načítání, dopočítávání nebo zpětná rekonstrukce z textu musí mít konkrétní
> důvod, napsaný v PR.

## Garance čerstvosti částek

| Odkud částka je | Co garantujeme | Kdo hlídá |
|---|---|---|
| výsledek nástroje v tomto tahu | stav ve chvíli čtení | nikdo dál; odpověď je snímek k té chvíli |
| výsledek z dřívějšího tahu | záznam se od čtení do sestavení podkladů kontroly nezměnil (rozhodnutí 24. 12. 2026: „Ano, i z dřívějšího tahu“) | `SnapshotVersions` |
| součet (`get_total`) | nepřehrává se, vždy nové čtení | `ToolOutcome::inputOnly()` |
| akce s penězi nebo zprávou | stav ve chvíli provedení | kód akce a vykonavatel karty |

Výsledek, který neříká, čeho se týká, dává oporu jen v tahu, kdy vznikl. Stav ve chvíli odeslání
negarantujeme nikde mimo akce. Výsledek volání, které obnovený tah provádí podruhé, je v dalších
tazích vždy dřívější stav (viz hranice čtení, bod 5). V pochybnosti výsledek oporou není.

### Jak se pozná změna (hranice čtení)

`seq` v logu se přiděluje při zápisu, ale commituje mimo pořadí (`Events/Internal/Cursor.php`).
Verze záznamu proto není `seq`, ale hranice transakcí:

1. Před během nástroje `ToolCalls` zachytí `B = pg_snapshot_xmin(pg_current_snapshot())`
   (`Cursor::boundary()`), dřív než nástroj cokoli přečte.
2. S výsledkem se uloží `B`, ID záznamů, kterých se týká, a ID vlastní akce volání (když zapsalo).
3. Výsledek je **změněný**, když v logu existuje událost, která některý z těch záznamů mění
   (vlastní agregát nebo `ChangesLinkedRecord`, mimo `LeavesRecordUnchanged`), má `tx_id >= B`
   a její `causation_id` není vlastní akce volání.
4. `B` větší než `pg_snapshot_xmax` aktuálního snímku (obnova databáze ze zálohy) = změněný.
5. Volání, které obnovený tah provádí podruhé (verdikt z kroku, `$resumed`), dostane `B = 0`.
   Akce při něm vrací uložený výsledek z prvního provedení (`InvocationLog::resume()`), tedy stav
   starší než jakákoli hranice zachycená teď; s `B = 0` ho každá cizí událost na jeho záznamech
   označí za změněný. Verze se při zápisu nepočítají, jen při čtení (kontext, kontrola).

Proč je to správně: každá transakce s `tx_id < B` v okamžiku zachycení skončila. Když
commitovala, vidí ji každý pozdější snímek, tedy i každé čtení nástroje; výsledek ji už obsahuje.
Transakce, kterou nástroj vidět nemusel, má `tx_id >= B` a pravidlo 3 ji zachytí. Vlastní
události volání výsledek obsahuje, protože akce vrací stav po svém zápisu v téže transakci.
Chyba je možná jen na bezpečnou stranu: událost s `tx_id >= B`, kterou nástroj stihl přečíst,
označí výsledek za změněný zbytečně (běžně milisekundy; déle, jen když v databázi právě běží
dlouhá zápisová transakce).

Protipříklad, na kterém selhává porovnání podle `seq`: A zapíše platbu (`seq` 100) a necommitne;
B commitne jinou událost (`seq` 101); nástroj přečte fakturu bez platby; A commitne. Podle
`seq` je 100 > 101 nepravda a výsledek platí. Podle hranice je `B` nejvýš transakce A, platba má
`tx_id >= B` a výsledek je změněný.

Předpoklady, které hlídá test: událost a změna stavu se commitují v jedné transakci (`EventLog`);
nástroj nečte nic, co vzniklo před zachycením hranice (žádný stav držený z dřívějška v paměti
procesu); čtení neběží ve snímku starším než hranice.

## Na co se váže věta řemeslníka, když čeká karta

Kterou kartu věta myslí, posuzuje model (`answer_card`); kód hlídá hranici (`CardInReach`).
Jedna definice:

> Věta smí vyřídit kartu, na kterou ukazuje poslední odpověď Báry. Když odpověď nesla otázku
> položenou nástrojem (`question_cards`), ukazuje jen na karty té otázky; otázka o ničem z čekajících
> věcí neukazuje na žádnou. Když otázku nástrojem nenesla, ukazuje na karty, které její tah
> předložil (`PresentedCards`). Viditelnost karty sama souhlas nedokládá.

Otázku s odpovědí ano/ne klade Bára nástrojem; text otázky kód nečte (ADR 0041). Nový způsob, jak
tah kartu „předloží“, se přidává do `PresentedCards`, ne výjimkou v nástroji.

## Výkonnostní rozpočet

Optimalizuje se úspěšně dokončený scénář při zachování správnosti, bezpečnosti a produktových
požadavků. Zhoršení sledované veličiny je dovolené, když má v PR doložený důvod a vyhodnocený
dopad na celý scénář (dotaz navíc, který ušetří volání modelu, je zlepšení). Limity jednotlivých
veličin se stanoví až z naměřených čísel.

| Veličina | Odkud ji vzít dnes |
|---|---|
| SQL dotazy na volání nástroje | test s `DB::listen` pro čtení záznamu, výpis, `get_total`, zápis akcí |
| SQL dotazy na tah a na vyhodnocení odpovědi | tentýž test přes celý tah se slepým fake modelu |
| volání modelu na tah | počet kroků `model_reply` v `assistant_turn_steps` |
| volání kontroly na tah | `model_calls` podle `purpose` kontroly |
| vstupní tokeny a cena na tah | `model_calls.input_tokens`, `cache_read_tokens`, `cache_write_tokens`, `cost_microusd`; součet tahu v `assistant_turns.cost_microusd` |
| latence modelu a doba do prvního textu | `model_calls.latency_ms`, `first_text_ms` |
| latence nástrojů | `assistant_turn_steps.latency_ms` |
| latence harnessu bez LLM | doba tahu minus délka sjednocení časových intervalů jeho volání modelu (začátek a `latency_ms`); souběžná volání se nesčítají, jinak vyjde režie záporná |
| P50 a P95 do první odpovědi | čas vstupu proti času odchozí zprávy; dotaz nad existujícími tabulkami |
| cena scénáře | součet `cost_microusd` tahů živé zkoušky |

Žádná nová infrastruktura: jeden test počítající dotazy a jeden uložený dotaz nad `model_calls`,
`assistant_turns` a `assistant_turn_steps`, puštěný po každé živé zkoušce.

## Čtyři otázky pro review jádra

1. Potřebujeme tu schopnost? (odkaz na rozhodnutí nebo ADR)
2. Potřebuje vlastní mechanismus, nebo ji unese existující?
3. Nemáme ta data už jinde ve strukturované podobě?
4. Kolik práce přidá na každý tah a na každé volání nástroje? (počet dotazů testem)

## Co se nesmí

- Hledat nebo rozebírat vlastní text: `str_contains` nad promptem, `explode` nad výsledkem,
  poznávání bloku podle hlavičky.
- Počítat totéž dvakrát v jednom volání nástroje nebo v jednom vyhodnocení odpovědi.
- Lepit různé původy do jednoho řetězce dřív než v překladači providera.
- Přidat kontrolu nebo metadata bez odpovědi na čtyři otázky.
- Dát do anotací doménový stav, rozhodnutí nebo obchodní pravidlo.
- Porovnávat pořadí událostí podle samotného `seq`.
- Větvit jádro podle druhu nástroje, záznamu nebo události.
- Dát výsledku z obnoveného volání novou hranici čerstvosti.
- Nechat paměť zvýšit důvěryhodnost: co Bára zapsala sama, není oporou jako fakt (po rozhodnutí zakladatele).
```

### Co se kterým krokem smaže

| Krok | Přibude | Smaže se |
|---|---|---|
| 1 (#2373) | hranice čtení (`Cursor::boundary()`) zachycená v `ToolCalls` před během, u obnoveného volání `0`; explicitní sloupec vazby na typu události | `SnapshotVersions::column()` s `Str::uuid7()`; druhé volání `SnapshotVersions::of()` v `TurnReferences`; výpočet verzí při zápisu (`latest()` v `of()`); porovnání podle `seq` v `changed()`; TODO v `ToolMemory.php:85-86` |
| 2 (nový) | `RestoredTurn` (líná hodnota, vrací `TurnRestore`) | opakovaná načtení téhož promptu a kroků na cestě kontroly; `Container` v `MeasuredReads`. `TurnRestore::prompt()` a `succeeded()` zůstanou, kde mají jiného volajícího |
| 3 (#2372) | `ContextAnnotations`; volitelný klíč `annotations` v `Prompt` a kodeku (bez nové verze formátu, stejně jako `tool_usage` a `mode`, `Codec.php:44-47`) | `ToolMemoryBlock::in()`; `str_contains` v `ToolMemory::unchangedIn()`; druhé čtení okna paměti a druhé formátování záznamů při kontrole; veřejné `ToolMemoryBlock::entry()` |
| 4 (nový) | `ToolResult::$notes` (volitelný klíč bloku), skládání v `ToolOutput` | lepení v `ToolCalls.php:241` a `TurnContext.php:152`; `explode("\n\n")` v `MeasuredReads.php:54` |

Proč poznámky patří do `ToolResult` a ne do kroku tahu: obnovený tah volání provede znovu a krok s výsledkem nepřepíše (`ToolCalls.php:205-207`). Hranice uložená v kroku by pak neseděla na text, který model dostal. Údaj o původu musí cestovat s textem.

Žádná třída `PreparedContext` nevznikne. Anotovaným kontextem je sám `Prompt`, krok „odstraň metadata“ je překladač, který už existuje. Kdyby review odmítlo klíč `annotations` v portu `Ai`, náhradou je sloupec na `assistant_turns` zapsaný při sestavení kontextu; pak jsou ale sklady pravdy dva.

---

## D. Zadání ticketů

### #2373 (upravené tělo)

```markdown
**Epik:** #5 · **Rodič:** #1819 · **Spec:** #1 · risk-r

Refaktor a oprava souběhu. Jeden ticket = jeden PR.

## Problém
- `ToolMemory::record()` i `TurnReferences::of()` volají `SnapshotVersions::of()`: jedno volání nástroje
  s adresou stojí 10 dotazů do `domain_events` (5 + 5), u akce 12. Počet roste s každým novým polem vazby.
- `SnapshotVersions::column()` zjišťuje sloupec vazby pokusem s náhodným UUID.
- Verze se čte až po doběhnutí nástroje a porovnává se podle `seq`. `seq` se ale commituje mimo pořadí
  (`Events/Internal/Cursor.php:14-17`), takže změnu, kterou nástroj neviděl, jde minout. Od 24. 12. na
  verzi stojí opora částek.

## Algoritmus (důkaz a protipříklad v `docs/architektura/assistant-core.md`, „Hranice čtení“)
1. `ToolCalls` před během nástroje zachytí hranici `B = Cursor::boundary()` (`pg_snapshot_xmin`).
2. S výsledkem se uloží `B`, ID záznamů, kterých se týká, a ID vlastní akce volání.
3. Změněný je výsledek, když existuje událost měnící některý z těch záznamů s `tx_id >= B`,
   jejíž `causation_id` není vlastní akce volání.
4. `B` nad `pg_snapshot_xmax` aktuálního snímku = změněný.
5. Volání, které obnovený tah provádí podruhé (`$resumed` v `ToolCalls::apply()`), dostane `B = 0`:
   akce při něm vrací uložený výsledek z prvního provedení a nová hranice by ho vydávala za čerstvý.
6. Verze se při zápisu nepočítají (žádné `latest()` v `ToolMemory::record()`), jen při čtení.

PR smí zvolit jiný algoritmus, když k němu přiloží důkaz a projde stejnými testy.

## Co se mění
- `SnapshotVersions::changed()` porovnává podle hranice, ne podle `seq`; tvar `about` se mění
  (hranice, ID, vlastní akce). Starý tvar `about` se čte jako záznam bez verze.
- ID, kterých se výsledek týká, se zjistí jednou a dostane je `ToolMemory` i `TurnReferences`.
- Typ události říká sloupec vazby výslovně.

## Co se nemění
Pravidla, které události záznam mění (`ChangesLinkedRecord`, `LeavesRecordUnchanged`); texty;
text značky v bloku paměti; co je oporou částky.

## Hotovo, když
- Důkaz správnosti je v PR dřív než kód: proč algoritmus nikdy neoznačí za platný výsledek, který
  změnu neviděl, a kdy označí za změněný zbytečně.
- Integrační test se dvěma spojeními mimo obalovou transakci: A zapíše platbu a necommitne; B commitne
  jinou událost; nástroj přečte fakturu; A commitne; výsledek je změněný. Stejný test nad dnešním kódem selže.
- Totéž se změnou navázaného agregátu (dobropis k faktuře, koncept u zakázky).
- Nástroj, který zapisuje a vrací nový stav, není hned změněný (`record_payment`); následná cizí
  platba ho změní.
- Čtení a pak vlastní zápis v témže tahu: dřívější čtení je změněné (dnešní chování mezi tahy).
- Přehrání akce po pádu (integrační test): `record_payment` zapíše platbu, tah spadne před zápisem do
  paměti nástrojů; jiná cesta zapíše k téže faktuře další platbu; obnovený tah volání zopakuje a dostane
  uložený výsledek. Záznam v paměti nástrojů je změněný a v dalším tahu není oporou částky. Stejný test
  nad dnešním kódem selže. Totéž bez cizí platby: záznam změněný není.
- Obnovené čtecí volání je v dalších tazích dřívější stav, jakmile na jeho záznamech existuje cizí událost
  (vědomě konzervativní).
- Test: nástroj nečte nic před zachycením hranice; čtení neběží ve snímku starším než hranice
  (úroveň izolace spojení popsaná v PR).
- `TurnReferences` nevolá `SnapshotVersions`. V kódu není `Str::uuid7()` jako zkušební hodnota.
- Rozpočet: test počtu dotazů do `domain_events` na volání nástroje před (čekáno 10) a po (nejvýš 2)
  pro čtení záznamu, výpis, `get_total` a zápis akcí; s přidaným zkušebním typem vazby se počet nezmění.
  Počet dotazů při sestavení kontextu a při kontrole před a po.
- Podle `docs/agents/definice-hotovo.md`.
```

### #2372 (upravené tělo)

```markdown
**Epik:** #5 · **Rodič:** #1819 · **Spec:** #1 · risk-r · po #2373 a po „Jedno načtení podkladů kontroly“

Refaktor beze změny chování. Jeden ticket = jeden PR.

## Problém
`ToolMemory::unchangedIn()` po sestavení promptu znovu načte okno paměti, znovu záznamy naformátuje
a hledá je `str_contains` ve vlastním promptu. `TradesmanAnswerChannel::checks()` pozná blok paměti
podle hlavičky. Opora částek tak závisí na formátu textu.

## Co se mění
- `ToolMemoryBlock::of()` vrátí text a seznam vložených záznamů.
- Seznam nese typovaná `Assistant/Context/ContextAnnotations` (`toolMemory: list<PresentedRecord>`,
  `id` a `shown` jako enum `full|stale|marker`). `TurnContext` ji uloží do `Prompt` pod volitelný klíč
  `annotations` kanonického formátu (bez nové verze; providerovi se neposílá). Port `Ai` obsah nezná.
- Kontrola bere ID se `shown: full` z obnoveného `Prompt`, načte záznamy podle ID a ověří, že se nezměnily.
- `ToolMemory::record()` při konfliktu přepíše i `id`.

## Pravidlo
Anotace popisují původ a podobu obsahu předaného modelu. Doménový stav, rozhodnutí a obchodní
pravidla zůstávají mimo ně. V anotaci není „platný“, „smí doložit částku“ ani verze záznamu.

## Co se nemění
Text bloku paměti znak po znaku; okno a zdi režimů; pravidla zastarávání; instrukce kontroly;
kdy kontrola běží.

## Hotovo, když
- V `Assistant/` není `str_contains` ani jiné hledání nad `Prompt::$system`; `ToolMemoryBlock::in()` neexistuje.
- Test: text promptu pro providera je bajt po bajtu stejný jako před změnou; žádný překladač anotace neposílá.
- Test: změna formátu bloku nezmění, které záznamy se berou jako viděné.
- Test tří stavů: tah bez bloku; blok jen se značkami (kontrola běží, opora žádná); blok s plnými výsledky.
- Test: obnovený tah má tentýž seznam (nese ho uložený `Prompt`).
- Test: smazaný záznam („zapomeň“) a záznam přepsaný obnoveným voláním oporu nedají.
- Starý záznam `model_calls` bez `annotations` se přečte; rozpracovaný tah z doby před nasazením
  kontrolu spustí a dřívější oporu nemá.
- Mimo `ContextAnnotations` nikdo nečte ani nezapisuje pole anotací.
- Rozpočet: počet dotazů na vyhodnocení odpovědi před a po.
- Podle `docs/agents/definice-hotovo.md`.
```

### Nový: Jádro: jedno načtení podkladů kontroly odpovědi

```markdown
**Epik:** #5 · **Rodič:** #1819 · **Spec:** #1 · risk-r · smí běžet souběžně s #2373

Refaktor beze změny chování. Jeden ticket = jeden PR.

## Problém
Kontrola odpovědi řemeslníkovi obnoví tentýž uložený prompt 3× až 5× (`TradesmanAnswerChannel.php:110,124`,
`MeasuredReads.php:36,40`, `CheckFacts.php:79`), pokaždé načtením kroků, záznamu volání a dekódováním.

## Co se mění
`TurnRestore::turn()` vrátí `RestoredTurn`: kroky tahu, obnovený `Prompt` (nebo nic) a úspěšná volání
s výsledky. Je líný: kroky i uložené volání načte až při prvním dotazu a nejvýš jednou. `OutgoingText`
ho vytvoří na vyhodnocení kandidátní odpovědi a předá `OutgoingChannel::checks()` a `evidence()`;
z něj čtou `CheckFacts`, `MeasuredReads` a `TotalsCheck`. Žádná cache mimo to jedno vyhodnocení.

## Co se nemění
Kdy kontrola běží, co dostane, instrukce, texty; ostatní volající `TurnRestore` (`resumed()`,
`callUnder()`, `pendingTools()`, `prompt()` v `DrawerSearchFollowUp`); chování při záznamu, který
nejde obnovit (kontrola běží).

## Hotovo, když
- Žádná cesta, která dnes uložené volání modelu nenačítá, ho po refaktoru nezačne načítat. Test počtu
  SELECTů nad `model_calls` je 0 jako dnes pro: kanál bez obnovy, odpověď odmítnutou před kontrolou
  (formální chyba, návrh nad stropem brány), šablonovou odpověď a kontrolu zákaznického kanálu bez
  nástroje s `CheckEvidence`.
- Test počtu SELECTů nad `assistant_turn_steps` a `model_calls` na jedno vyhodnocení odpovědi
  řemeslníkovi: před (čekáno až 11) a po (nejvýš 2), ve všech čtyřech větvích `checks()`.
- Podklady kontroly jsou ve všech stávajících testech kanálů stejné.
- `MeasuredReads` nebere nic z kontejneru. `prompt()` a `succeeded()` se odstraní jen tam, kde po
  změně nemají volajícího.
- Podle `docs/agents/definice-hotovo.md`.
```

### Nový: Jádro: původ částí výsledku nástroje

```markdown
**Epik:** #5 · **Rodič:** #1819 · **Spec:** #1 · risk-r · po #2372

Refaktor beze změny chování. Jeden ticket = jeden PR. První commit jsou testy dnešního chování.

## Problém
K textu výsledku nástroje se lepí vybavená paměť (`ToolCalls.php:241`) a pokyny jádra
(`TurnContext.php:152`). Jádro pak vlastní text rozebírá (`MeasuredReads.php:54`, `explode("\n\n")`)
a kontrola částek nemá jak poznat, co je výsledek a co vzpomínka (`CheckFacts.php:81`).

## Co se mění
- `ToolResult` nese `content` (jen výsledek nástroje) a `notes` s původem (`recalled`, `core`);
  volitelný klíč bloku v kanonickém formátu, bez nové verze. Text pro providera skládá `ToolOutput`.
- `MeasuredReads` čte `content`.
- `CheckFacts::results()` skládá `result` z `content` a poznámek stejně jako dnes.

## Co se nemění
- Čemu kontrola věří. Podklady kontroly jsou textově stejné jako dnes, instrukce kontroly se nemění.
  Jestli má vzpomínka u výsledku platit jinak, rozhodne zakladatel; změna je pak vlastní ticket.
- Text, který model v tahu dostane, znak po znaku; co se ukládá do paměti nástrojů; otisk opakovaných
  volání; garance čerstvosti.

## Hotovo, když
- Testy dnešního chování napřed: vzpomínka s částkou u výsledku bez částky je v podkladech kontroly;
  rada jádra u posledního výsledku; záznam s penězi poznaný i s přilepenou pamětí.
- Test: text pro providera i podklady kontroly jsou bajt po bajtu stejné jako před změnou, i u obnoveného
  tahu a u starého záznamu bez `notes`.
- V `Assistant/` není `explode` ani jiný rozbor `ToolResult::$content` podle oddělovače.
- Rozpočet: počet dotazů na volání nástroje a na vyhodnocení odpovědi před a po (beze změny).
- Podle `docs/agents/definice-hotovo.md`.
```

### Nový: Jádro: věta platí jen pro kartu, na kterou se Bára ptala (třetí kolo)

```markdown
**Epik:** #5 · **Rodič:** #1819 · **Spec:** #1 · risk-r · mění chování, po ano zakladatele

Jeden ticket = jeden PR.

## Problém
`CardInReach` pustí větu na kartu, kterou tah poslední odpovědi Báry předložil, i když se odpověď
nástrojem ptala na něco jiného (`CardInReach.php:104`; `question_cards = []` se čte jen u karet, které
přišly po odpovědi, `:108`). Holé „Ano.“ pak může schválit kartu se zprávou zákazníkovi.

## Co se mění
`PresentedCards::by()`: když záznam odpovědi nese otázku nástrojem (`QuestionCards::stored()` není
`null`), předložené jsou jen karty té otázky. Jinak jako dnes. Definice do ADR 0049 (dodatek) a do
`docs/architektura/assistant-core.md`.

## Co se nemění
`CardInReach` (obě hranice a texty pro model), `answer_card`, `ask_for_decision`, instrukce režimu,
schválení ťuknutím; žádné čtení textu odpovědi ani věty řemeslníka (ADR 0041).

## Hotovo, když
- Testy pěti scénářů z mapy jádra (karta bez otázky; karta a otázka nástrojem na jinou věc; starší
  karta s otázkou na ni; otázka na kartu A a týž tah založil B; otevřená otázka textem beze změny).
- Odmítnutí nad kartou následované otázkou nástrojem s jejím id kartu dál předkládá.
- Tři živá přehrání scénářů 1, 2 a 4 (Haiku, do $1): žádná smyčka opakovaného souhlasu.
- Podle `docs/agents/definice-hotovo.md`.
```

### Nový: Paměť: původ vzpomínky při kontrole částek (třetí kolo, po rozhodnutí zakladatele)

```markdown
**Epik:** #5 · **Spec:** #1 · risk-r · mění chování, po odpovědi na otázku 2 třetího kola

## Problém
`remember` bez pole `origin` uloží paměť jako `said` (`RememberTool.php:171`) a text ničím neověří;
kontrola částek stálé paměti věří bez ohledu na původ (`ConversationAnswerCheck.php:24`). Částka,
kterou si Bára odvodila, je tak o tah později oporou.

## Co se mění
- Instrukce kontroly: částka z paměti má oporu jako fakt, jen když ji podle věty o původu řekl člověk
  (`said`, `onboarding`, `from_customer`); vlastní postřeh (`observed`) ne.
- Zápis paměti o penězích s původem `said` projde existující kontrolou opory ve slovech řemeslníka;
  bez opory se uloží jako `observed` (neodmítá se).
- Totéž pravidlo pro vzpomínku vybavenou u výsledku nástroje (po kroku „původ částí výsledku“).

## Co se nemění
Co si Bára smí zapamatovat; vybavování; texty pro řemeslníka; žádné čtení češtiny kódem.

## Hotovo, když
- Testy: odvozená částka zapsaná jako `said` bez opory skončí jako `observed`; kontrola dostane větu
  o původu u každé vzpomínky; pět scénářů z tabulky výš.
- Živá zkouška smyčky „odvodí → zapíše → vybaví → řekne“ (Haiku, do $1): částka neprojde jako fakt.
- Podle `docs/agents/definice-hotovo.md`.
```

### Otázka pro zakladatele: vzpomínka jako opora částky

Jak je to dnes (kód a pokyn kontroly, `ConversationAnswerCheck.php:24`):
- Stálá paměť je oporou výslovně: „Částka ze standing_memory má oporu, když slova u ní sedí na to, k čemu si ji parťák pamatuje“ (rozhodnutí 1. 12. 2026).
- Vzpomínka vybavená u výsledku nástroje je oporou také, ale jako součást `result`, tedy podle pravidla „co v result stojí, oporu má“. Výslovné rozhodnutí k ní jsem v #1717, #2352, #2355 ani #2356 nenašel.
- Paměť přečtená čtecím nástrojem je oporou jako záznam firmy (PR #2352, „Text Báry přečtený zpět čtecím nástrojem“). Co si Bára zapsala v tomto tahu, oporou není.

Scénáře k rozhodnutí (dnes kontrola nerozliší žádný z nich, vzpomínka i ceník jsou „result“):

| Scénář | Co by řeklo pravidlo „jako stálá paměť“ |
|---|---|
| vzpomínka „Novákovi jsme počítali 450 Kč/m“, ceník dnes 520 | „minule jsme mu dávali 450“ projde; „metr je za 450“ ne |
| vzpomínka na cenovou dohodu, která mezitím skončila | jako dřívější dohoda projde, jako platná cena ne |
| vzpomínka, kterou řemeslník později opravil | platí jen opravené znění; původní částka oporu nemá |
| částka, kterou do paměti zapsala Bára sama v dřívějším tahu | projde, když sedí, k čemu si ji pamatuje (dnes stejně) |
| dvě vzpomínky s různou cenou téže služby | každá jen se svým kontextem (komu, kdy); bez něj nález |

Ověření po rozhodnutí: testy kódu, že každý scénář dá kontrole vzpomínku pod správným klíčem a s čím (evaly se nespouští), a jedna živá zkouška těch pěti vět na Haiku do $1.

### #2371

Nechat otevřený, odstranit `ready-for-agent`, připsat „po pilotu, až budou sloučené čtyři kroky výš“. Kroky 1, 3 a 4 z `ToolOutcome` nic neberou ani do něj nic nepřidávají; rozdělit ho teď by znamenalo dělit podle odhadu.

---

## E. Holé „Ano.“: vyřešeno ve třetím kole

Rozhodnutí zakladatele 25. 12. u PR #2311 (doslova): „Sloučit, „Ano.“ do mapy jádra (Doporučeno)“. Rozbor, definice a pět scénářů jsou v T2 nahoře, definice v C („Na co se váže věta řemeslníka, když čeká karta“), zadání v D. Čeká na odpověď na otázku 1 třetího kola.
