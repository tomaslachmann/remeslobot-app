---
status: accepted
---

# Karta je čekající krok rozhovoru: jeden zápis odpovědi, jeden výsledek, jeden tah

Rozhodl zakladatel 6. 12. 2026. K připomínkám z téhož dne („Schvaleni by melo jit i textem a projevit se i na karte, ne?“, „nemeli bychom dávat i něco jako je tady na odpovedi jen ciste misto textu? jak mi davas na vyber bud checkboxy nebo select atd ?“) řekl: „jo ale nechci at se ti tickety vytvari tak ad hoc, tohle musí být vytvorene jako soucast architektury  - jádra. tzn plynulá konverzace - karta je součást ní, ne ?“ a „potrebujeme nastolid spravny smer ktery se NEBUDE menit“. Směr níže schválil výběrem „Schvaluji směr (Doporučeno)“ po třech nezávislých návrzích, oponentuře, prototypu dvou variant se živou zkouškou a návrhu systémového architekta.

## Kontext

Na `main` (6. 12. 2026) ťuknutí na kartu, podpis i provedení fungují a Bára po ťuknutí odpoví jednou. Odpověď větou uměly jen karty termínu (#1604). Zobecnění v PR #1812 přineslo dvojí odpověď, ticho vynucované pokynem modelu a kartu zavřenou nesouvisející větou; nesloučilo se. Prototyp ukázal dvě cesty, jak Báře doručit výsledek karty už v tomtéž tahu:

- provést příkaz karty přímo z tahu: obchází pořadí a odložení zpracování firmy, řetěz provede v jedné transakci místo po krocích a u odmítnutého příkazu hrozí dvojí provedení;
- zapsat odpověď a v tahu počkat na vykonavatele: záruky zůstávají, živě dvakrát ze dvou jedna odpověď Báry (čekání 4 až 5 s).

## Rozhodnutí

1. Na kartu se odpovídá jedním zápisem, ať odpověď přijde ťuknutím, větou, hlasem, podpisem nebo z oznámení.
2. Co z odpovědi plyne, provádí jeden vykonavatel mimo tah; tah Báry příkaz karty nikdy neprovádí sám.
3. Tah nečeká na člověka; na výsledek odpovědi, kterou sám zapsal, krátce počká, a když se nedočká, řekne po pravdě „zapsáno“.
4. Výsledek karty je záznam od systému, který říká, co se doopravdy stalo a co ne, a dostane ho právě jeden tah.
5. Kód nikdy nepíše slova za člověka; za jeho slova platí jen to, co sám napsal nebo řekl.
6. Ke které kartě věta patří, posuzuje Bára; kód hlídá hranice a češtině nerozumí.
7. Peníze chrání podpis zařízení vázaný na obsah; karta si o něj řekne sama při vzniku a věta ho nenahradí. Nahradí ho jen dohoda „faktury vystavuj sama“, kterou řemeslník předem podepsal, a jen u vystavení faktury (dodatek 22. 12. 2026).
8. Čeká jen to, na čem něco visí (příkaz, podpis, zákazník, myšlení); oznámení a rychlé odpovědi nečekají a nemají stav.
9. Zákazník nemá karty ani nástroj odpovědi; jeho slova ani ťuknutí nic neschválí.
10. Co se stane mimo rozhovor, se Báře říká jednou cestou: záznamem od systému v rozhovoru toho, kdo to smí vidět.
11. Co Bára smí sama, řídí dohody; odpověď na kartu je neobchází.

Měnit se smí provedení: délka čekání, názvy, pořadí kroků, vzhled karet a tlačítek a to, které události se do rozhovoru přihlásí.

Další volby zakladatele z 6. 12. 2026, které zásady zpřesňují:

- Odpověď větou platí pro „Ano, všechny karty“; u karty s podpisem „Věta + Face ID“.
- Face ID hned i u karty, kterou Bára právě založila z jeho pokynu: „Ano, hned“ (zásada 7).
- Oznámení nečekají na potvrzení: „Ne, stačí zobrazit“ (zásada 8).
- Po ťuknutí místo věty zapsané za řemeslníka: „Stav na kartě, žádná bublina“ (zásada 5).
- Zákazník ve výloze dostane možnosti k ťuknutí: „Ano, hlavně časy termínů“ (zásada 9: ťuknutí je jeho zpráva).
- Co když měření ukáže, že nesouvisející věta umí zavřít kartu: „uvidime a potom domyslime je to todo“. Zásada 6 platí do té doby tak, jak je.

## Dodatek 22. 12. 2026: podepsaná dohoda (#1617)

Zakladatel 5. 11. 2026 (#275) rozhodl, že podepsané povolení oblasti nahradí podpis u faktury, a 25. 11. 2026, že ceník a mazání jdou „Vždy kartou s Face ID (Doporučeno)“. Zásada 7 proto má jednu výjimku: fakturu, o kterou si řemeslník v tahu řekne, schválí místo něj dohoda, kterou potvrdil Face ID nebo kódem telefonu. Karta vznikne stejně a provede ji týž vykonavatel (zásady 1 a 2). Má-li Bára otázku nebo upozornění, řemeslník o vystavení neřekl nebo dohoda neplatí, karta čeká a telefon si o podpis řekne ve chvíli, kdy čekat zůstane.

## Dodatek 24. 12. 2026: věta platí pro kartu, která je na řadě

K „uvidime a potom domyslime“ výše: živá zkouška (#2311, kolo 2) ukázala, že nesouvisející věta kartu zavřít umí. Bára se zeptala jen v odpovědi na zprávu pro jednu zákaznici, řemeslník řekl „Ano.“ a model ho zapsal na čekající kartu o jiné zákaznici, kterou mezitím založil Hlídač. Zásada 6 zůstává (kterou kartu myslí, posuzuje Bára) a kód k ní hlídá jednu hranici navíc, faktem rozhovoru, ne čtením slov (`CardInReach`).

Rozhodnutí zakladatele 24. 12. 2026, doslova:

- Otázka: „…věta jde zapsat jen na kartu, která je v rozhovoru ‚na řadě‘ (vznikla po poslední Bářině odpovědi, nebo se jí týkal tah, který tu odpověď napsal). U starší karty se Bára napřed zeptá, jestli myslíte ji – tedy o jednu otázku víc, i když starší kartu sám zmíníte. Jak to chcete?“ Odpověď: „Napřed se zeptat (Doporučeno)“.
- Otázka: „Bára se Vás na něco zeptá (třeba ‚Mám napsat paní Svobodové, že…?‘), vzápětí do rozhovoru naskočí nová karta (třeba připomínka pro paní Tichou od Hlídače nebo žádost zákazníka) a Vy řeknete jen ‚Ano.‘. … Má se Bára v tom případě napřed zeptat, co z toho myslíte?“ Odpověď: „Ano, napřed se zeptat (Doporučeno)“ („‚Ano.‘ platí bez ptaní jen když je jasné, na co odpovídáte. … Ťuknutí na kartu funguje vždy hned.“).

Jedna definice „na řadě“:

- Před řemeslníkem stojí dvě skupiny čekajících karet: karty, které mu **předložil poslední tah Báry** (tah, který napsal její poslední odpověď v jeho rozhovoru), a karty, které **přišly až po té odpovědi**. Karta je na řadě, když patří do jedné skupiny a ve druhé nic nečeká.
- Karta, která přišla po odpovědi, na řadě není ani tehdy, když se ho Bára v té odpovědi nástrojem (`ask_for_decision`) ptala na něco, co kartou není: jeho slova můžou patřit k její otázce.
- „Předložil“ je fakt z dat, ne z textu odpovědi (`PresentedCards`): tah kartu založil; výsledek jeho nástroje o čekající kartě mluvil (i když tatáž už čekala); Bára se na ni zeptala otázkou s jejím id (`ask_for_decision` s `proposal_ids`, i na víc karet najednou: „kterou myslíš“) a ta otázka s odpovědí doopravdy odešla (záznam odpovědi ji nese jako `question_cards`; otázka z pokusu, který kontrola vrátila, ani z odpovědi nahrazené jinou větou se nepočítá); odmítnutí nad kartou bylo to poslední, co tah nástroji udělal (Bára po něm už nic nezařizovala, jen odpověděla, tedy se doptala; odmítnutí, po kterém tah zkusil cokoli dalšího, nepředkládá); výsledek jeho nástroje zapsal žádost o podpis karty, která po ní dál čeká („Potvrď mi to ještě v telefonu.“); nebo karta vznikla z provedení karty (`proposals.follows_id`), kterou ten tah vyřídil nebo jejíž výsledek dostal jako vstup („Zrušeno. Mám mu to napsat?“, „Poslat nabídku?“ po slevě, upomínka po vyřízení), a byla tu už ve chvíli té odpovědi (co vznikne až po ní, patří mezi karty, které přišly po odpovědi).
- Na kartu, která na řadě není, se věta nezapíše. Bára řekne, o co v kartě jde, a zeptá se otázkou s jejím id; jeho další věta ji vyřídí. Ťuknutím jde vyřídit každá karta vždy.

Známé okraje:

- **Otázka jen textem.** Když se Bára zeptá jen textem (ne nástrojem) a vzápětí naskočí nová karta, pouhé „Ano.“ může pořád schválit tu novou: kód text číst nesmí (ADR 0041) a z faktů takovou otázku nepozná. Druhé rozhodnutí zakladatele je tedy splněné pro otázku položenou nástrojem a pro předložené karty, ne pro otázku psanou jen textem. Starší kartu otázka textem neotevírá; proto se Bára na čekající kartu ptá otázkou s jejím id (pokyn režimu a výsledek odmítnutí jí to říkají), jinak stojí odpověď o jednu otázku víc.
- **Karta a otázka nástrojem v jednom tahu.** Když tah založí kartu a zároveň se nástrojem zeptá bez jejího id, „Ano.“ kartu neschválí (dodatek 25. 12. 2026), ani když se Bára ptala právě na ni; doptá se a stojí to jednu otázku navíc.
- **Zpráva mezi tím.** Poslední odpovědí Báry je i poznámka Hlídače, hláška o útratě nebo ohlášení výsledku jiné karty. Karta, na kterou se Bára ptala těsně předtím, tím přestane být na řadě a „Ano.“ stojí otázku navíc. Stejně dvě karty z jednoho tahu: po větě „Tu první pošli.“ a odpovědi Báry stojí druhá otázku navíc.
- Karta ze stejné sekundy jako odpověď Báry se za novější nebere (čas karty má celé sekundy).
- **Místo po smazané odpovědi** (výmaz člověka, #1569) platí za poslední odpověď Báry a nepředkládá nic: karta starší odpovědi ani karta smazaného tahu se větou neotevře (otázka navíc). Karta, která přišla až po smazaném místě, je na řadě jako po zprávě od systému; na co se Bára ve smazané odpovědi ptala, se už neví.

Cena definice: starší karta, souběh dvou skupin a karta po otázce nástrojem stojí větou o jednu otázku víc.

## Dodatek 24. 12. 2026: jedna odpověď řemeslníka, jeden odesílatel k zákazníkovi

Živé přehrání (#2336) ukázalo, že jedna odpověď řemeslníka na žádost zákazníka měla k zákazníkovi dva odesílatele: po ťuknutí na slevu vznikla karta „Poslat nabídku?“ a k ní z navazujícího tahu zpráva „slevu udělá“ (nebo nové předání téže žádosti); po slevě větou vznikla zpráva z tahu řemeslníka a skoro stejná z navazujícího tahu. Zakladatel 24. 12. 2026: „Ano, opravit hned jako jádro (Doporučeno)“, „chce to vyresit duvod a ne lepit hot fix“.

Kdo zákazníkovi po odpovědi řemeslníka píše, se rozhoduje z faktů, ne podle druhu karty:

- Když provedení odpovědi samo založí kartu, která po souhlasu pošle zákazníkovi zprávu (`proposals.follows_id`, `CarriesMessageText`), je odesílatelem ta karta a navazující tah nevznikne (`CustomerFollowUp::relaysNow()`, `RelayedAnswers::sentByCard()`). Jinak odpověď předá navazující tah. S překážkou navazující tah nevznikne a zákazníkovi píše Bára z rozhovoru s řemeslníkem jako dřív.
- Ať je odesílatelem kdokoli, jedno místo (`AnswerRelay`) říká, že zákazníkovi k odpovědi řemeslníka zpráva odchází nebo čeká: odpověď se teprve předává (navazující tah ji má předat a neskončil, nebo její příkaz ještě běží), nebo z ní čeká zpráva na řemeslníka (z navazujícího tahu i z provedení). Dokud to platí, vlastní zpráva Báry témuž zákazníkovi (`write_customer` z tahu řemeslníka i z myšlení) neodejde ani se nepřipraví a model dostane fakt proč (`WaitingOwnText`). Čekající zpráva drží podle stavu karty, ne podle hodin.
- Tah zákazníka z téhož místa ví, že řemeslník odpověděl, které věci se to týká (id a `topic_kind` předání) a že zpráva neodešla a o jejím odeslání rozhodne řemeslník (`in_flight.answers_waiting_to_send`); co odpověděl a znění zprávy nedostane. Platí to stejně, ať zprávu nese karta z provedení, nebo navazující tah. Když zákazník chce znovu totéž, nevznikne druhá otázka: řemeslník dostane jen oznámení, že se zákazník ozval, jako u otázky, která ještě čeká. Totéž je jen žádost se stejným tématem, stejnou slevou (procento, nebo částka v korunách, #2444), kterou model poslal nástrojem (`requested_discount_bp` nebo `requested_discount_amount` a `quote_id` v tvrzení `handoff` i v `ask_tradesman`), a toutéž verzí téže nabídky. Žádost bez výše slevy, žádost bez nabídky i žádost, se kterou odpadl jiný dotaz zákazníka, je vždy nová: pochybnost vede k otázce, ne k tichu (`AnsweredRequest::of()`). Na novou zprávu zákazníka Bára odpovídá dál a hotové šablony jdou taky, drží se jen její vlastní zpráva.
- Kdo odpověď nese, říká tahu řemeslníka už výsledek zápisu odpovědi (`answer_card`: předá ji sama v samostatné zprávě, když navazující tah vznikne) a fakt o čekající zprávě říká, z jaké odpovědi vznikla. Živé přehrání PR #2361: bez toho Bára zprávu zkoušela psát sama a řemeslníkovi pak tvrdila, že ji systém odmítl, nebo že v nabídce sleva není.
- Kterou větou na kterou kartu odpověděl, zapíše sama odpověď karty (`Answer::ENTRY`, ID záznamu rozhovoru), z `answer_card` i `close_handoff`; později se to z deníku tahu nedohledává. Věta tak v podkladech kontroly nese znění a zákazníka své karty, věta ke kartám různých zákazníků žádného z nich.
- Jestli odpověď zákazník dostal, poznává Hlídač podle vazby zprávy na kartu nebo navazující tah, ne podle času. Zpráva bez vazby je jen „nějaká zpráva odešla“. Totéž má u vyřízené karty v historii i tah řemeslníka (`outcome.relay`) a u slevy z předání i volbu, kterou ťukl (`outcome.choice`): živě tah viděl jen „zodpovězeno“ a Bára mu tvrdila, že neodpověděl, nebo že slevu předala, když zpráva čekala na něj.
- Vazba navazujícího tahu na návrh je jen jeho první krok (`TurnFollowUps`). Předání, které navazující tah založil sám jako zálohu, předané není: když ho řemeslník zavře se vzkazem, vznikne k němu nový navazující tah.

Známé okraje: když zákazníkovi už čeká vlastní zpráva Báry z rozhovoru s řemeslníkem (nebo ji tah řemeslníka připraví dřív, než jeho odpověď na kartu zapíše), navazující tah ji nevidí a druhá zpráva vzniknout může; kartu „Poslat nabídku?“, kterou řemeslník odmítne, žádná zpráva o slevě nenahradí; co chtěl řemeslník zákazníkovi napsat navíc v době, kdy se odpověď předává, neodejde a musí to říct znovu; navazující tah, který do hodiny od odpovědi nevznikne ani neskončí, další zprávu přestane držet, jenže jeho opakování při výpadku modelu nebo fronty trvá déle (asi tři hodiny), takže může doběhnout až po ní a zákazník pak dostane zprávy dvě; v sekundách mezi ťuknutím a provedením příkazu tah zákazníka o odpovědi ještě neví nic (`write_customer` v té době čeká) a řemeslníkův tah dostane fakt „předáváš v samostatné zprávě“, i když slevu nakonec ponese nabídka.

## Dodatek 25. 12. 2026 – přednost položené otázky (#2375)

Rozhodnutí zakladatele 25. 12. 2026, doslova: „Ano, před pilotem a jako první krok (Doporučeno)“. U volby stálo: když se
Bára ptala tlačítky na něco jiného, „Ano.“ kartu neschválí a Bára se doptá (jedna otázka navíc); ťuknutím jde karta
schválit vždy; otázku psanou jen textem kód nevidí, tam dál rozhoduje model.

Pro první skupinu karet v dodatku z 24. 12. rozhoduje otázka, která s poslední odpovědí skutečně odešla.
Když záznam obsahuje `question_cards`, předložené jsou výhradně karty v tomto seznamu. Prázdný seznam
znamená otázku, která žádnou čekající kartu nejmenuje. „Ano.“ pak nemůže schválit ani zprávu připravenou ve stejném tahu.
Když se Bára ptá na kartu A a zároveň založila B, větou lze vyřídit jen A. Na B se může doptat s jejím id.

Když pole chybí, platí dosavadní pravidla pro karty předložené tahem. Otázku psanou pouze textem
posuzuje model (ADR 0041). Vyřízení ťuknutím zůstává stejné.

Totéž platí pro kartu, která přišla až po odpovědi s otázkou položenou nástrojem: „Ano.“ ji nevyřídí, ať se Bára
ptala na čekající kartu, nebo na něco jiného. Dřív to platilo jen pro otázku, která žádnou kartu nejmenovala, a po
otázce na věc, na kterou se větou neodpovídá (předání), mohla věta schválit novou kartu.

## Důsledky

- Výsledek karty zapisuje systém jako záznam rozhovoru (`proposal_outcome`) s fakty o tom, co se provedlo a co ne, a je vstupem tahu. Větu za řemeslníka kód nepíše.
- Nástroj pro odpověď větou odpověď zapíše a na výsledek čeká se stropem; příkaz v tahu neprovádí. Když se nedočká, výsledek dostane další tah.
- Výzva k podpisu vzniká s kartou; u karty, o které má napřed rozhodnout dohoda, až když zůstane čekat.
- Oznámení nejsou čekající karty.
- Rychlé odpovědi jsou nabídka u poslední zprávy; ťuknutí je zpráva toho, kdo ťukl, s vyznačeným původem.
- Nový kanál, role, telefonní hovor, „schválit vše“ a odpověď z oznámení přidávají cestu k témuž zápisu, ne nový mechanismus.

## Odchylka od Claude Code

Dotaz na uživatele v Claude Code tah zastaví, dokud uživatel neodpoví. Tady tah na člověka nečeká: řemeslník odpoví za hodinu nebo vůbec, čeká víc věcí naráz a karty zakládá i myšlení mimo rozhovor. Platí „návrh je odložený příkaz, ne zastavený agent“ (`docs/fable/system-nad-agentem.md`, ADR 0041). Shodné zůstává, že odpověď se Báře vrací jako výsledek kroku a že mluví jednou.

## Dodatek 22. 12. 2026: K5, úkon řemeslníka v aplikaci (#2196)

Zásada 10 platí i pro to, co řemeslník udělá přímo v aplikaci mimo kartu (zakladatel 22. 12. 2026: „přímo, ale musí to mít v kontextu nějak, ne ? jinak to může působit problémy“).

- **Jedna cesta:** typ události se přihlásí rozhraním `TellsConversation` a vrátí fakta, jeden konzument (`AppActionEntries`) zapíše do rozhovoru toho, kdo úkon udělal, záznam `app_action` s odkazem na událost. Událost, o které typ nic neřekne, záznam nedostane. Fakta se čtou znovu při čtení rozhovoru; typ je bere jen z payloadu, takže popisují tehdejší úkon a nenesou osobní údaje ani částky. Čas úkonu k nim přidá jádro z události a jako první pole pevné sdělení, že úkon udělal řemeslník sám a Bára ne: bez něj si ho v živé zkoušce připsala (#2174).
- **Původ v logu:** `domain_events.direct` říká, že aktér jednal bez stropu verdiktu. Schválená karta běží také za řemeslníka, takže druh aktéra úkon v aplikaci od karty nerozliší; o kartě a svých krocích Bára ví z jejich výsledku. Ze stejného důvodu má výslovný strop i kód, který jedná za řemeslníka bez jeho požadavku: registrace, ukázková data, konzument (`Actor::onBehalfOfTradesman`, #2201). Bez stropu ho skládá jen požadavek z aplikace.
- **Není to vstup tahu ani jeho slova** (zásady 4 a 5): záznam tah nespustí, nic neposílá a neopře se o něj žádné tvrzení. Bára ho čte v kontextu dalšího tahu.
- **Za historií, ne v ní:** model úkon nedostane jako záznam historie s autorem, ale jeho fakta ve vlastním seznamu `tradesman_in_app` hned za ní. Mezi záznamy historie si ho Bára připisovala, ať u něj stál autor `assistant`, `system`, `tradesman` nebo žádný (přehrání živé zkoušky #2174). Říká to druh sám (`OutsideHistory`); kdo záznam píše, co spouští tah a čí slova to jsou, se tím nemění. Shrnutí rozhovoru dostává úkon stejným dělením; věta o změnách ho nenese, není to věc dne. Pořadí úkonu vůči větám historie model pozná jen z časů a starší vlastní větu o stavu, který úkon změnil, bez dalšího zopakuje. Údaj o pořadí u položky seznamu (čas posledního záznamu historie před úkonem) ani značka u starší Bářiny věty to nespravily a úkon Báře znovu připisovaly, proto v seznamu ani v historii nejsou. Místo toho úkon říká, čeho se týká (`affects`, třeba dny), a jádro to za všechny úkony v historii tahu dá k poslednímu vstupu tahu pod `tradesman_in_app_affects` (dostane ho jen model tahu, věta o změnách ani kontrola odpovědi ne): o takovém dni pak Bára neodpoví ze starší věty (přehrání #2241, kolo 3).
- **Zpoždění** je zpoždění konzumenta jako u výsledku karty: tah spuštěný hned po úkonu ho ještě nemusí vidět. Stav (kalendář, doklady) Bára dál čte nástroji.
- **Ne synchronně v `Actions::run`:** úkon by držel zámek rozhovoru, chyba zápisu do rozhovoru by vrátila i úkon a jádro akcí by muselo znát rozhovor.

## Dodatek 25. 12. 2026: zpráva z karty neodešla

Když řemeslník kartu se zprávou zákazníkovi odmítne nebo stáhne, příkaz neprojde, nebo se schválená odpověď nakonec neodešle, Bára dostane dvě fakta: zpráva neodešla (`message.status`) a jestli zákazník na odpověď čeká (`customer_waiting`) a odkdy (`customer_waiting_since`). Zakladatel 25. 12. 2026 k „ne“ na kartě: nic nejde automaticky z kódu; ke schválené a neodeslané zprávě: „Stejně jako po „ne“ (Doporučeno)“.

- Definice je jedna (`UnsentMessages`). Tah řemeslníka a historie ji mají ve výtahu karty (`CardOutcomes`), Hlídač ve složce.
- Zákazník čeká, když se ptal a nikdo mu od té doby neodpověděl (`RoomResponses::answeredBeside()`). Odpověď je zpráva s původem, který zákazníkovi odpovídá (`MessageOrigins::answering()`): od řemeslníka kdykoli po dotazu, od Báry až po vyřízení karty. Co Bára napsala, dokud karta čekala („odpověď připravuju“), odpovědí není: kdyby kartu nahradila, karta by byla stažená. Připomínka, kterou Bára zahájila, čekání nemění.
- Na co se zákazník ptal, říká vazba karty na jeho zprávu, i přes předanou odpověď řemeslníka (odmítnutá karta „Poslat nabídku?“ po ťuknuté slevě). U karty bez vazby (zprávu začal řemeslník nebo Hlídač) klíč chybí: neví se, jestli zákazník čeká.
- Znění zprávy, která neodešla, je text Báry, ne slovo řemeslníka: model ho v tahu má, kontrola odpovědi ne.
- Schválená karta „Poslat nabídku?“, jejíž zpráva se pak stáhla nebo vrátila, tahle fakta zatím nemá: zpráva nenese odkaz na kartu. Doplní to navazující krok (#1819).
- Co se po „ne“ zákazníkovi posílá, tenhle krok nemění: šablonu „ozve se vám sám“ zatím posílá kód dál. Změní to navazující krok (#1819).
- Když řemeslník po „ne“ mlčí, hlídá zákazníka Hlídač (zakladatel 25. 12. 2026, případ 4: „Po čase mu Bára napíše, že to ještě ověřuje, a Hlídač řemeslníkovi připomene, že zákazník čeká bez odpovědi.“). Která karta to je, říká jedna definice (`RelayedAnswers::answerNotSent()`): nese zprávu, odkazuje na zprávu zákazníka a neprovedla se (`CustomerLeftWaitingType`). Podnět z jejího vyřízení vznikne i tehdy, když výsledek dostane tah řemeslníka (výjimka z „jedna karta, jedna reakce“: tah se ptá, co dál, podnět hlídá, že se to stalo). Stráž `unsent_answer` ho odloží o `assistant.cues.customer_step_minutes` od vyřízení karty. Kód ho nezahazuje, ani když zákazník mezitím odpověď dostal: Hlídač to má ve složce a posoudí sám, i s tím, co k ní řemeslník řekl větou (`said`): když řekl, co dál, řídí se tím a mlčení to není. Řemeslníka se ptá otázkou, na kterou jde odpovědět, a mimo okno zpráv zákazníkovi nepíše, vrátí se k němu, až okno začne. V noci se neptá ani řemeslníka (zakladatel 25. 12. 2026: „Počkat na ráno (Doporučeno)“); od #2472 to platí pro všechny podněty a drží to stráž `night` (ADR 0044). Odmítnutá karta „Poslat nabídku?“ po ťuknuté slevě do definice nepatří a podnět nemá: visí na rozhovoru řemeslníka, ne na místnosti zákazníka. Případ 6 (sleva) pokryje navazující krok (#1819).
- Zeptá-li se zákazník znovu, zatímco odpověď čeká u řemeslníka, řekne mu Bára sama, že ji připravuje („Bára odpoví sama, že odpověď připravuje (Doporučeno)“).
