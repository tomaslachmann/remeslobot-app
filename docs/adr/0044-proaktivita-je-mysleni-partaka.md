---
status: accepted
---

# Proaktivita je myšlení parťáka; pravidla jako data jsou jen dohody

Parťák se ozývá, protože se nad věcí zamyslel, ne protože sepnulo pravidlo. Proaktivita je **myslící tah** v režimu `watcher` (ADR 0041): model dostane složku subjektu (člověk, zakázka, nebo celá firma), to, co už k tomu řekl a rozhodl, a dohody s řemeslníkem, a vrátí rozhodnutí: zprávu zákazníkovi ze šablony, otázku nebo oznámení řemeslníkovi, návrh ke schválení, „podívám se znovu v …“, nebo „mlčím, protože …“. Rozhodnutí provede kód přes bránu nástrojů a `Actions::run` pod stejnými pevnými hranicemi jako každý jiný tah. Katalog pravidel chování (signál → podmínka → akce) z ADR 0032 nevzniká.

**Podnět.** Myšlení budí jen kód: událost v logu, kterou její typ označí jako podnět (`Cueing`: vrátí subjekt), vypršení lhůty agregátu zapsané jako událost, vlastní „podívej se znovu“ z dřívějšího tahu a čas porady. Podněty jsou v `assistant_cues` (UNIQUE na zdroj), slučuje je jen zámek subjektu: tah vezme všechny čekající podněty subjektu, podnět během tahu založí další tah. Každá událost budí hned; „podívám se za tři dny“ nikdy událost nezdrží (rozhodnutí zakladatele 3. 11. 2026). Stropy počtu tahů na subjekt a firmu a den a dávkování nad měkkým stropem útraty chrání cenu, ne chování.

**Složka.** Skládá ji deterministický kód jako vrstvu 5 kontextu tahu: kdo, otevřené věci (termíny, nabídky, doklady, čekající návrhy), poslední zprávy se stavem, kroky deníku a dřívější rozhodnutí k subjektu, paměť, dohody s rozsahem, čas, pracovní doba, tiché hodiny, kolik zahajovaných zpráv dnes odešlo, úsporný režim. Zákaznický obsah jen v obalu se zdrojem.

**Rozhodnutí.** Tah skončí právě jedním z: akce (nejvýš jedna zpráva zákazníkovi podle invariantu odchozí zprávy, nejvýš jeden návrh řemeslníkovi na subjekt a tah), `revisit_at`, nebo `stay_silent`; bez rozhodnutí kód udělá jedno volání s výstupním schématem rozhodnutí, pak zapíše mlčení. Zákazník z myšlení nikdy nedostane šablonu předání ani volný text modelu; v pilotu jen šablony z kódu s tvrzeními a oznámením AI. Rozhodnutí jsou v `assistant_decisions` (druh, důvod z výčtu, poznámka, `revisit_at`, tah) a v deníku se mlčení skládá do jednoho řádku za den.

**Porada.** Myslící tah nad celou firmou ráno a večer v čase z dohody (podrežim `background`): projde otevřené věci, složí přehled dne nebo uzávěrku, nabídne vyšší samostatnost s důkazem, stáhne, co už neplatí. Je záchytnou sítí pro to, co podněty propásly, a nahrazuje zametač. Noční běh konsolidace paměti zůstává.

**Co drží kód a model nerozhoduje:** pevné hranice (peníze a podpis, parťák nepotvrdí termín ani platbu (úzká výjimka: čas, který řemeslník sám schválil, na „ano“ zákazníka v rozhovoru, #1083 v ADR 0041), strop tří zahajovaných zpráv, tiché hodiny a zeď 22–06, oznámení AI, okno na vrácení, RLS); lhůty a časovače agregátů (lhůta termínu, splatnost, platnost nabídky, okno a dohledání zprávy, navazující kroky návrhů), které jen mění stav a zapisují události; adresát, kanál, částky, časy a tvrzení; stráže ceny a frekvence.

**Dohody.** Věta řemeslníka s původem a rozsahem (firma, role, skupina, člověk, zakázka; konkrétnější vyhrává), uložená jako neměnná verze (`rule_versions`, `EXCLUDE` na stejné úrovni) a potvrzená řemeslníkem. Kód vynucuje jen čtyři druhy: nikdy nezahajuj zprávu (rozsah, volitelně druh), samostatnost pro oblast a rozsah, okno zahajovaných zpráv, čas porad. Ostatní dohody jsou věty v kontextu, které model následuje; žádná věta není „tohle zatím neumím hlídat“. Autonomie je po oblastech (termíny, peníze, zprávy) na třech úrovních a parťák si o vyšší říká s důkazem. Volná věta, jejíž kroky řemeslník třikrát v řadě zahodí, se sama vypne a parťák to řekne; samovypnutí zůstává z ADR 0032 (rozhodnutí zakladatele 4. 11. 2026: „Ponechat“) a platí jen pro volné věty. Zakladatel 4. 11. 2026 zvolil možnost „Jen volné věty (Doporučeno)“ s popisem „Samo se vypíná jen dohoda, kterou následuje model (volná věta). Čtyři vynucené druhy (nikdy nezahajuj, samostatnost, okno zpráv, čas porad) se nikdy samy nevypnou; Bára se může jen zeptat v poradě.“ Funguje to i opačně (zakladatel 4. 11. 2026: „ono to hlavne ma fungovat i opacne, trikrat jsi mi rekl, ze mam udelat toto stejne navrhne pravidlo a remeslnik bud potvrdi nebo zrusi“): když řemeslník třikrát řekne, ať parťák udělá totéž stejně, parťák navrhne dohodu (`origin: proposal`) a řemeslník ji potvrdí, nebo zruší; bez potvrzení dohoda nevzniká. Oba směry implementuje #433.

**Test ticha a eval.** Pevné hranice, podněty a stráže se testují deterministicky. Kvalitu rozhodnutí měří eval sada „složka → rozhodnutí“ nad strukturovaným výstupem; test ticha běží nad 90denní simulací s nahraným modelem a vedle něj deterministický horní odhad ze stráží.

**Upřesnění z implementace (#533): sloučení do porady.** Stráž může podnět sloučit do porady. V jedné transakci se najde nebo založí podnět `clock` a sloučený podnět na něj dostane `merged_into`: cizí klíč potřebuje, aby porada existovala, a zápis konzumenta je jedna transakce (ADR 0038). Je to upřesnění pravidla „agregát = jedna transakce“ pro podnět (rozhodnutí manažera k review #662). Odkazy se při změně stropu nepřepisují; kdo čte sloučené podněty, následuje `merged_into` přes všechny kroky (večerní porada nad měkkým i tvrdým stropem odkazuje na ranní). Nad měkkým stropem je to běžný stav: večerní porada tam neběží a sloučí se do ranní (#1137).

**Upřesnění z implementace (#1200): vlastní krok z tahu zákazníka.** Věta „každá událost budí hned“ má jednu výjimku z důvodu chování, ne ceny (rozhodnutí z #1196 a #1200, 18. 11. 2026). Událost, kterou způsobil krok Báry v tahu režimu `customer` (příkaz s klíčem tahu, předání, vnořený příkaz parťáka bez uživatele těsně po tahu zákazníka), je vlastní krok: řemeslník už dostal kartu nebo oznámení a Hlídač by položil druhou otázku na totéž (zkouška scénáře 11). Stráž `customer_step` takový podnět odloží o pevný čas `assistant.cues.customer_step_minutes` (výchozí 60 minut) a pak ho vezme tah, nic se neztratí. Pevný čas je provedení místo „lhůty časových podnětů“ z ticketu: stráž je obecná a lhůtu podle druhu události nezná; schválil zakladatel. Časovače termínu (`appointment.hold_expiring`, `appointment.unconfirmed`) zapisuje aktér `system`, takže budí hned. Totéž platí pro krok Báry za řemeslníka a krok Hlídače. Odkládá se i předání po selhání (`customer_notified: false`) a `proposal.settled` ve stavu `failed`, protože jsou to také vlastní kroky z tahu zákazníka.

## Considered Options

- Katalog pravidel jako data firmy (ADR 0032): zamítnuto zakladatelem, „místo 1000 % pravidel“ má asistent vyhodnocovat sám; pravidlo, které nejde říct větou mimo katalog, je formulář navíc.
- Myslící tah na každou událost bez slučování a bez porady: zamítnuto, nejdražší cesta a bez záchytné sítě pro věci bez události.
- Jen periodická porada nad celou firmou: zamítnuto, velká složka zhoršuje rozhodnutí a latenci a prázdné porady stojí peníze.
- Levný model na triáž podnětů: zamítnuto v pilotu, tah na Haiku stojí setinu koruny a triáž by byla druhé místo rozhodování.

## Consequences

- Nahrazuje jádro ADR 0032; z něj zůstávají dohody s rozsahem, neměnné verze s původem a potvrzením, kanonická věta kódem, pravidla ticha jako stráže a test ticha v CI, idempotence a samovypnutí volné dohody (ne vynuceného druhu) po třech zahozených krocích (#433).
- Upřesňuje ADR 0041: režim `watcher` je myslící tah s podněty, složkou, rozhodnutím a zálohou výstupním schématem; podrežim `background` je porada a noční konsolidace.
- Upřesňuje ADR 0038: tabulky `assistant_cues` a `assistant_decisions`; `watcher_firings` nevzniká; časovače agregátů jen mění stav a zapisují události.
- Tabulky testů šablon Hlídače (#41, #53, #55, #56) se stávají eval případy „složka → rozhodnutí“; šablony zpráv z kódu a fakty do složky zůstávají.
- Konzumenti, kteří dnes posílají připomínky a zakládají otázky natvrdo (termíny, PR #185), jsou dočasní do myšlení.
- Rizika: nedeterminismus chování (mírní dohody vynucené kódem, eval jako trend, deník s „proč“), spam a cena (stráže, strop tří zpráv, paměť rozhodnutí), testovatelnost jako trend místo zelené.
