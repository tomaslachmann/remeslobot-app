# Remeslobot

Remeslobot je provozní vrstva mezi řemeslníkem a jeho zákazníky. Řemeslník (OSVČ nebo malá firma) dělá svou práci a jeho parťák, AI s jménem, které si zvolí, mluví se zákazníky, hlídá peníze a papíry a ozve se, když potřebuje rozhodnutí. Zákazník řemeslníka se nikdy neregistruje: píše do výlohy, volá nebo dostane odkaz do portálu.

Pojmy v UI jsou česky. V kódu se používá anglický název uvedený u každého pojmu (_Kód_).

Jak orchestrátor agentů hledá pravidlo za ticketem, rozděluje práci a předkládá rozhodnutí zakladateli, popisuje `docs/agents/orchestrator.md`.

## Firma a předplatné

**Firma**:
Řemeslník nebo řemeslnická firma, která Remeslobot používá a platí. Pracovní data patří právě jedné firmě; osobní data uživatele patří uživateli.
_Kód_: Company
_Avoid_: tenant, organizace, účet, workspace

**Uživatel**:
Člověk, který se do Remeslobota přihlašuje.
_Kód_: User
_Avoid_: účet, login

**Ochranná lhůta**:
30 dní od žádosti uživatele o smazání účtu, po které se účet smaže; do té doby ho přihlášením a potvrzením obnoví. Žádost potvrzuje podpisem a hned ho odhlásí ze všech zařízení. Firma, ve které mají účet ke smazání všichni, je v úsporném režimu a po lhůtě se smaže celá; firma, ve které je ještě někdo další, běží dál a uživatel z ní po lhůtě zmizí.
_Kód_: AccountDeletion (`account_deletions`), RequestAccountDeletion, RestoreAccount
_Avoid_: deaktivace, pozastavení účtu, zrušení firmy

**Členství**:
Vztah uživatele k firmě s jednou rolí: vlastník, nebo člen. Pozvánka čeká na přijetí pozvaným; teprve přijaté členství umožňuje přístup.
_Kód_: Membership

**Vlastník**:
Role s plným přístupem včetně dokladů, plateb, nastavení a předplatného.
_Kód_: Owner
_Avoid_: admin, majitel

**Člen**:
Role pracovníka s vlastním přihlášením. Vidí jen zakázky, ke kterým je přiřazený, a nevidí finance. Výjimkou je zatím ceník a ceny v diktátu, viz #523. Do zavedení oprávnění podle rolí (#596) může aktivní člen stejně jako vlastník číst celou místnost a historii, psát zákazníkovi přes „Píšu sám“ a vrátit čekající zprávu (#456).
_Kód_: Member
_Avoid_: zaměstnanec, technik, uživatel, pomocník

**Výchozí místo**:
Bydliště nebo dílna, odkud člen firmy vyjíždí za zákazníky: adresa, jak ji řekl, a poloha pro výpočet dojezdů. Patří členství a zákazník ho nikdy nevidí.
_Kód_: HomeBase
_Avoid_: domov, sídlo, základna, adresa řemeslníka

**Zařízení**:
Telefon, na kterém je uživatel přihlášený do aplikace. Nese platformu a token pro oznámení.
_Kód_: Device
_Avoid_: telefon (jako záznam), klient

**Způsob přihlášení**:
Jak uživatel prokáže, kdo je: telefon s kódem z SMS, Apple, nebo Google. Telefon musí mít každý uživatel; po přihlášení přes Apple či Google se na něj aplikace doptá.
_Kód_: SignInMethod

**Souhlas při registraci**:
Povinný souhlas, bez kterého registrace neskončí: obchodní podmínky a pravidla fungování AI asistentky. Souhlas s pravidly znamená, že uživatel bere na vědomí, že parťák je AI, a pověřuje ho jednat v rozsahu, který nastaví (ADR 0033); kroky, které podle pevných hranic vyžadují schválení, schvaluje dál řemeslník. Přijetí nemění samostatnost ani kanály. Souhlas se váže ke znění právního dokumentu: k přijetí se ukládá verze, otisk a jazyk znění, čas a verze a otisk krátkých textů obrazovky registrace, u kterých ho uživatel odškrtl. Registrace se starším nebo jiným zněním neprojde.
_Kód_: Consent
_Avoid_: souhlas (bez upřesnění; souhlas zákazníka s nabídkou je jiný pojem)

**Právní dokument**:
Text, který uživatel vidí při registraci: obchodní podmínky, pravidla fungování AI asistentky, informace o zpracování údajů a krátké texty obrazovky registrace (políčka, tlačítko). Má verze ve tvaru `2026-11-03.1` (den vydání a pořadí). Každé znění je v repu jako soubor, vydané znění se nemění a změna textu je nová verze; otisk znění (SHA-256) počítá kód.
_Kód_: LegalDocument, znění LegalText
_Avoid_: doklad (Document je doklad pro zákazníka)

**Informace o zpracování údajů**:
Právní dokument o tom, jak provozovatel pracuje s údaji uživatele. Není to souhlas: obrazovka registrace pod souhlasy nabídne samostatný odkaz „Zásady ochrany osobních údajů“ (text odkazu dodá API) a u každé registrace se u uživatele zapíše zobrazení: které znění (verze, otisk, jazyk) mu obrazovka nabídla a zvlášť které si otevřel, s časem. Přihlášený uživatel si ji otevře z účtu odkazem, jehož text dodá API, a u něj se zapíše otevřené znění s časem; opakované otevření téhož znění jen posune čas. Zobrazení nic neblokuje a mezi souhlasy není.
_Kód_: PrivacyNotice (dokument k přečtení ReadableDocument), zobrazení DocumentViews
_Avoid_: souhlas se zpracováním údajů

**Předplatné**:
To, co firma platí za Remeslobot. Nikdy to nezaměňuj s fakturací řemeslníka jeho zákazníkům. Firma, která zaplatila už ve zkušebním období, se vede jako platící od jeho konce.
_Kód_: Subscription
_Avoid_: billing, fakturace

**Tarif**:
Co firma za předplatné dostane, třeba minuty hlasu v ceně. Dnes je jen jeden tarif „Parťák“, bez modulů.
_Kód_: Plan

**Cenový bod**:
Měsíční cena tarifu, kterou firma platí. V pilotu má tarif tři cenové body a každá firma dostane jeden losem; obsah tarifu je ve všech stejný. Ukládá se bez DPH, řemeslníkovi se ukazuje s DPH.
_Kód_: PricePoint

**Období platby**:
Na jak dlouho firma předplatné platí: měsíc, nebo rok. Roční platba jsou dva měsíce zdarma.
_Kód_: BillingPeriod
_Avoid_: fakturační období

**Předplacené období**:
Od kdy do kdy má firma předplatné zaplacené. Otevře ho přijatá platba; další platba před jeho koncem prodlouží konec a začátek nechá. Není to měsíc minut: minuty jsou měsíční i při roční platbě.
_Kód_: paid period (`paid_period_start`, `paid_period_end`)
_Avoid_: období platby (to je délka, ne zaplacený úsek)

**Nezaplacené předplatné**:
Platba předplatného neprošla a skončilo, co měla firma zaplacené nebo zdarma. Bára řekne řemeslníkovi, co se kdy stane, a od toho upozornění běží lhůty: 7 dní splatnost a dalších 7 dní do úsporného režimu. Firmě, která už v úsporném režimu je po konci zkušebního období, řekne jen jednou, že platba neprošla a že omezení trvá. Přijatá platba lhůty ukončí.
_Kód_: Arrears (`payment_failed_at`, `unpaid_since`, `arrears_notified_at`), PaymentFailed, RestrictUnpaid
_Avoid_: dluh, faktura po splatnosti (to je zákazníkova faktura)

**Poskytovatel plateb**:
Služba, přes kterou firma předplatné platí. Systém ho zná jen přes port plateb; do rozhodnutí o skutečném poskytovateli je jediný fake pro testy a vývoj.
_Kód_: PaymentGateway
_Avoid_: platební brána v textech pro řemeslníka

**Zkušební období**:
Měsíc zdarma s omezeným počtem minut hovorů, které parťák vyřídí. Firma, která do jeho konce nezaplatila, přejde do úsporného režimu a Bára to řemeslníkovi jednou řekne; když platba neprošla, až po lhůtách nezaplaceného předplatného. Po platbě po ohlášeném konci jednou řekne, že přišla, a když firmu drží strop útraty, proč šetří dál. S vypnutými platbami jeho konec nic nezmění.
_Kód_: Trial, EndTrial, EndPaidTrial (firma, která zaplatila)

**Úsporný režim**:
Stav firmy po konci zkušebního období, po neprošlé platbě předplatného, nad tvrdým stropem útraty, nebo v ochranné lhůtě účtu ke smazání. Parťák zákazníkům jen potvrzuje příjem (jednou za den) a nic sám nevyřizuje; slova řemeslníka zákazníkovi předá dál. Odpovědi parťáka nejde přečíst nahlas, ať je důvod jakýkoli; řemeslník ho vidí u tlačítka. Výloha i šuplík fungují dál, aby zákazník nezůstal bez odpovědi. Zapíná a vypíná ho jediný přepínač s důvodem a uloží stav před ním (zkušební období, nebo předplatné). Důvody mimo útratu se sčítají a režim skončí, až nezbude žádný. Po tvrdém stropu se firma začátkem dalšího měsíce v pásmu firmy sama vrátí do uloženého stavu; po obnovení účtu a po přijaté platbě hned (po platbě mezi platící), i po konci zkušebního období. Tvrdý strop jiný důvod nepřepíše.
_Kód_: ReducedMode, `companies.mode = reduced` s `mode_reason` (`trial_end`, `hard_cap`, `payment_failed`, `account_deletion`) a dalšími platnými důvody v `held_mode_reasons`, SwitchReducedMode, ReducedModeInEffect (platí úsporný režim, i útrata nad tvrdým stropem), ReducedModeSkip (pojistka tahu bez modelu), ReceiptConfirmationTemplate
_Avoid_: jen pro čtení, zablokováno

**Časové pásmo firmy**:
Pásmo, ve kterém firma žije, zapsané IANA názvem, třeba Europe/Prague. Starší název se uloží v současné podobě (Europe/Kiev jako Europe/Kyiv). Co už je uložené, se čte beze změny. Podle pásma se počítá den firmy i pracovní doba, včetně letního času. Zkratky jako SEČ nebo pevný posun se nepoužívají.
_Kód_: Company.timezone
_Avoid_: offset, zóna

**Den firmy**:
Kalendářní den v časovém pásmu firmy, do kterého věc patří. Určí se při zápisu a později se už nemění, ani když se změní čas.
_Kód_: localDate
_Avoid_: datum v UTC

**Pracovní doba**:
Kdy firma po dnech v týdnu pracuje, v jednom nebo více úsecích za den; je výchozí pro členy firmy, z nichž každý si ji může přepsat vlastní pracovní dobou. Nastavení se zjišťuje v seznámení, tichá výchozí hodnota se nepředpokládá. Úsek může končit až o půlnoci (24:00). Ve svátek pracovní doba není. Když v noci na jarní změnu času hodina chybí, úsek se zkrátí. Na podzim se hodina opakuje: začátek úseku v ní se bere v prvním výskytu. Konec do úseku nepatří, takže úsek do 02:00 do opakované hodiny 02:00–03:00 nezasahuje a neprodlouží se. Úsek, který začne před ní a skončí v ní, ji překročí a skončí ve druhém výskytu, takže trvá o hodinu déle. Úsek, který v ní začne i skončí (i 02:00–03:00), se neprodlouží.
_Kód_: WorkingHours
_Avoid_: otevírací doba, směna

**Svátek**:
Den pracovního klidu v ČR (státní i ostatní svátek, třeba Velký pátek nebo Štědrý den). Ten den se nepracuje a parťák ho nenabízí jako volný termín. Rok, pro který svátky chybí nebo nejsou úplné, je chyba, ne „žádný svátek“.
_Kód_: HolidayCalendar
_Avoid_: volno, dovolená

**Údaje firmy**:
Jméno, IČO, DIČ, plátcovství DPH a sídlo firmy pro doklady; při převzetí z registru také právní forma a ekonomické činnosti z registru. Řemeslník je potvrdí v seznámení buď ťuknutím na subjekt z registru firem, nebo je řekne sám (registr ho nenašel, je nová živnost, nebo registr neodpovídá). Potvrzené údaje si pamatují, kdy a odkud jsou.
_Kód_: CompanyDetails
_Avoid_: profil firmy, fakturační údaje

**Bankovní účet firmy**:
Účet, na který firmě platí zákazníci. Řemeslník ho zadá českým číslem účtu, IBAN se dopočítá. Firma jich může mít víc a jeden z nich je výchozí: ten dostane doklad, pokud řemeslník u dokladu nezvolí jiný. Přidání účtu i změna výchozího chce vždy potvrzení řemeslníka a podpis zařízení, povolení parťákovi to nenahradí. Účet dokladu je v náhledu, který řemeslník schvaluje, a zapečetí se do vystaveného dokladu. Bezhotovostní doklad bez účtu nejde vystavit, hotovostní účet mít může i nemusí (rozhodnutí zakladatele 22. 11. 2026, #271).
_Kód_: BankAccount
_Avoid_: účet (bez přívlastku je to účet člověka v aplikaci), bankovní spojení

**Údaj o zápisu v rejstříku**:
Hotová věta o zápisu firmy v rejstříku, jak se tiskne u dodavatele na dokladu (§ 435 OZ): u OSVČ zápis v živnostenském rejstříku, u firmy spisová značka. Patří k údajům firmy; zdrojem je registr firem, nebo ji řemeslník napíše sám. Na doklad jde jen ze snímku dodavatele při vystavení, takže pozdější změna u firmy vystavený doklad nezmění. Když chybí, doklad se vystaví bez ní.
_Kód_: registry_entry
_Avoid_: rejstřík (bez upřesnění), spisová značka (je jen jedním druhem údaje)

**Ekonomická činnost z registru**:
Činnost evidovaná u ekonomického subjektu podle klasifikace CZ-NACE. Firma jich může mít více. Není to obor řemeslníka, který se zjišťuje při seznámení, ani údaj o živnostenském oprávnění.
_Kód_: EconomicActivity
_Avoid_: obor

**Profil řemeslníka**:
Co parťák o řemeslníkovi ví a kvůli čemu odpovídá věcně: obor a region firmy a jméno účtu, který s ním mluví. V tahu pro zákazníka žádný účet není, parťák tam zná jméno vlastníka. Jsou to data v kontextu; co chybí, tam není a model si to nedomýšlí.
_Kód_: TradesmanProfile

**Obor**:
Čím se řemeslník živí, jak to sám řekne („podlahy“). Zjišťuje se při seznámení. Není to ekonomická činnost z registru.
_Kód_: trade
_Avoid_: činnost, živnost

**Region**:
Kde firma pracuje, jak to řemeslník sám řekne. Není to telefonní region, podle kterého se vykládají čísla bez předvolby.
_Kód_: region
_Avoid_: sídlo, oblast

**IČO**:
Identifikační číslo osoby: osm číslic, poslední je kontrolní. U OSVČ je to osobní údaj, proto nepatří do událostí ani logu.
_Kód_: Ico (sloupec `ico`)

**DIČ**:
Daňové identifikační číslo ve tvaru CZ a 8 až 10 číslic. U OSVČ obsahuje rodné číslo, je to tedy osobní údaj. Samotné DIČ neznamená plátce DPH: plátce je ten, kdo má aktivní registraci k DPH, i jako člen skupiny DPH, a ten na dokladech uvádí DIČ skupiny.
_Kód_: dic

**Registr firem**:
Veřejný registr ekonomických subjektů, ve kterém se firma najde podle IČO nebo jména; dnes ARES Ministerstva financí. Když nikoho nenajde, najde příliš mnoho shod nebo neodpovídá, seznámení pokračuje jinou cestou.
_Kód_: BusinessRegister
_Avoid_: rejstřík (bez upřesnění), obchodní rejstřík

## Lidé

**Člověk**:
Kdokoli, s kým řemeslník pracovně jedná: osoba i firma. Jeden člověk je jeden záznam a může mít víc rolí najednou. Člověk bez jména se v aplikaci ukazuje svým identifikátorem.
_Kód_: Person
_Avoid_: kontakt (koliduje s kontakty v telefonu), klient, lead

**Tvary jména**:
Jak se o člověku mluví: krátké jméno („Horáková“, „SVJ Lipová“), iniciála a pády krátkého jména, které texty potřebují („s Horákovou“). Dodává je model jako data, když člověk dostane jméno, a řemeslník je opraví větou; aplikace ani server nic neskloňují ani neodvozují. Dokud chybí, člověk se ukazuje svým jménem.
S tvary dodá model i rod člověka („napíšu jí“, „napíšu mu“). Neznámý rod (firma, nejasné jméno, starší záznam) se nikdy netvrdí: věta zájmeno vynechá.
_Kód_: NameForms, persons.gender

**Oslovení zákazníka**:
Jak parťák člověka osloví v pozdravu zprávy: celé oslovení v 5. pádě („pane Nováku“, „paní Horáková“). Je to uložený údaj u člověka, který řekl nebo potvrdil řemeslník (parťák ho smí navrhnout); kód ho ze jména neskládá. Dokud ho člověk nemá, pozdrav zprávy ze šablony je jen „Dobrý den“.
_Kód_: persons.vocative
_Avoid_: vokativ v textech pro uživatele; oslovení řemeslníka v rozhovoru je jiný údaj (členství)

**Role**:
V jakém vztahu je člověk k řemeslníkovi: zákazník, prodejna, kolega, účetní, nebo pomocník.
_Kód_: PersonRole

**Identifikátor**:
Telefonní číslo nebo e-mail člověka, podle kterého parťák pozná, kdo píše nebo volá. Ukládá se v jednom zápisu (telefon v E.164, e-mail malými písmeny) a člověk se najde jen přesnou shodou, nikdy podle jména ani podobnosti. Číslo bez mezinárodní předvolby se vykládá podle telefonního regionu firmy (výchozí CZ); číslo s předvolbou se řídí předvolbou. Ve firmě patří identifikátor nejvýš jednomu člověku; zpráva z neznámého čísla založí nového člověka v roli zákazníka.
_Kód_: PersonIdentifier
_Avoid_: kontakt (koliduje s kontakty v telefonu)

**Soukromý kontakt**:
Číslo, které řemeslník výslovně označil jako soukromé, nebo které má v kontaktech telefonu a firma u něj nikoho nevede (22. 12. 2026, #238). Číslo člověka ze Šuplíku přítomnost v kontaktech soukromým nedělá. Hashe patří dvojici uživatel–firma a nepárují se napříč uživateli. Soukromé je číslo, které je soukromé u kteréhokoli člena firmy, protože číslo parťáka patří firmě (23. 12. 2026). Neznámé číslo při omezeném nebo chybějícím přístupu má výsledek „nevím“. Pokud je soukromý člověk zároveň zákazník, parťák se člena jednou zeptá, zda s ním má pracovně jednat; do odpovědi je „nevím“. Odpověď platí pro člověka a všechna jeho čísla. Označení i odpověď zůstávají i po vypnutí přístupu ke kontaktům, smažou se jen otisky z telefonu. Zpráva z výslovně označeného čísla se neuloží vůbec: nevznikne místnost, zpráva, člověk ani záznam. Zpráva z čísla, které je jen v kontaktech, počká mimo místnosti a parťák se bez jejího obsahu zeptá, jestli je to zákazník: po ano vznikne rozhovor i se zprávou, po ne se zpráva smaže a číslo je označené (23. 12. 2026, #238).
_Kód_: ContactPrivacy

**Neověřený kontakt**:
Telefon nebo e-mail, který o sobě uvedl sám zákazník v rozhovoru s parťákem. Nikdo ho neověřil, proto to není Identifikátor: podle něj se nepáruje, nic se na něj automaticky neposílá a nepřipojí se k člověku, který ho už ve firmě má. Řemeslník ho vidí u člověka a může se ozvat sám.
_Kód_: `persons.unverified_contacts`

**Fakturační údaje člověka**:
Fakturační název, adresa, IČO a DIČ člověka, osoby i firmy, pro doklady, na kterých je odběratelem. Fakturační název je obchodní firma, na kterou si zákazník nechá fakturovat; bez něj nese doklad jméno člověka. Každý údaj může chybět. Zapisuje je řemeslník, Bára jen s jeho potvrzením, dokud jí oblast nepovolí; zákazník je sám nemění. Zápis, změnu i smazání IČO řemeslník potvrzuje Face ID nebo kódem telefonu, ostatní údaje jen potvrdí; výjimkou je sloučení dvou záznamů člověka, které IČO přenese bez Face ID. Jsou to osobní údaje, takže do událostí a logu patří jen názvy polí. Nejsou to Údaje firmy, ty patří firmě řemeslníka.
_Kód_: BillingDetails (sloupce `persons.billing_*`, `ico`, `dic`)
_Avoid_: údaje zákazníka (bez přívlastku), fakturační adresa (je to víc než adresa)

**Sloučení lidí**:
Dva záznamy téhož člověka se spojí v jeden, výsledný. Slučuje se jen potvrzením řemeslníka: kód shodu nehádá, Bára sloučení jen navrhne a zákazník ho neprovede nikdy. Sloučený záznam zůstane jako přesměrování: čtení přes jeho ID vrátí výsledného člověka a ve výpisu lidí už není. Identifikátory a role přejdou bez duplicit. Jméno zůstane výsledného i s tvary; když ho výsledný nemá, převezme jméno sloučeného i s tvary. U neověřeného kontaktu stejného druhu vyhraje výsledný a kontakt, který výsledný má jako identifikátor, se zahodí. „Mluvím jen já“ a zákaz kontaktu platí, když je měl aspoň jeden z nich. Fakturační údaje přejdou jen celé: výsledný si nechá své, když má aspoň jeden údaj, jinak převezme všechny údaje sloučeného. Co na člověka odkazuje v dalších doménách (zakázky, termíny, paměť, dohody, místnosti), převede každá doména svým krokem sloučení. Ze dvou souběžných sloučení téhož člověka projde jedno, druhé se odmítne jako „už sloučený“.
_Kód_: `person_merges`, MergePersons, MergeStep
_Avoid_: spojení kontaktů, deduplikace

**Výmaz člověka**:
Nevratné smazání osobních údajů člověka na jeho žádost. Potvrzuje ho řemeslník Face ID nebo kódem telefonu, Bára ho jen navrhne a předem řekne, které zakázky se uzavřou, která práce ještě nemá fakturu (po výmazu už ji vystavit nejde) a které faktury nejsou zaplacené. Zákazník ho neprovede nikdy, jeho žádost Bára předá řemeslníkovi. Zmizí jméno, kontakty, fakturační údaje a co o člověku drží další domény, každá svým krokem výmazu; zůstane kostra bez osobních údajů, na kterou odkazují zakázky a doklady. Vystavené doklady se nemění. Přímo k vymazanému člověku už zapsat nejde a k jeho zakázce nejde zapsat název, adresa, zápis poptávky, poznámka k uzavření ani ke kontaktní osobě, paměť, dohoda, záznam Zápisníku, popis nákladu, nabídka ani nový předávací protokol. Nejde zapsat ani záznam Zápisníku o něm. Jeho otevřené zakázky výmaz uzavře (před domluvou ztracená, po ní zrušená), budoucí termíny zruší, čekající uvolní a odeslané nabídky odmítne; nikdo se to zprávou nedozví a Bára se nad ním dál nezamýšlí. Nepřijaté nabídky zmizí celé, i koncepty a důvod odmítnutí; zůstane přijatá a u zakázky s vystaveným dokladem každá, která zákazníkovi odešla. Smaže i záznamy Zápisníku u jeho zakázek a ty, u kterých je uložené, že jsou o něm, popisy nákladů u jeho zakázek (náklad s částkou a účtenkou zůstane), dokumenty psané pro něj a nepodepsaný předávací protokol; podepsaný dokument i protokol zůstane jako doklad. Ze zakázky, která mezitím přešla na jiného zákazníka, zmizí karty z doby, kdy byla jeho, a texty z té doby, které od té doby nikdo nepřepsal. Z jeho místnosti a z místností, které do ní vedou, zmizí všechny zprávy a čekající neodejdou; v místnosti jiného zákazníka, kam psal jako kontaktní osoba, zůstane místo jeho zpráv a odpovědí na ně jen věta, že text je smazaný. Odkazy do portálu, které dostal, a odkazy na jeho zakázky přestanou platit. Rozhovor řemeslníka s Bárou, i s fotkami a soubory v něm, zatím zůstává. Když se ozve znovu, je to nový člověk.
_Kód_: `persons.erased_at`, ErasePerson, ErasureStep
_Avoid_: smazání kontaktu, zapomenutí (to je paměť)

**Záznam o výmazu**:
Trvalá stopa, že se údaje člověka nebo celý účet s firmou vymazaly: jen ID a čas, žádný osobní údaj. Kopíruje se i mimo databázi, aby šel výmaz po obnově ze zálohy zopakovat.
_Kód_: `erasure_ledger`, `account_erasures`, ErasureLedger, AccountErasure, RepeatErasures
_Avoid_: deník výmazů (deník je Bářin), log

**Zákazník**:
Člověk v roli zákazníka, tedy ten, pro koho řemeslník pracuje.
_Kód_: Customer
_Avoid_: klient, kontakt, odběratel, lead

**Pomocník**:
Člověk, který řemeslníkovi pomáhá na zakázkách. Na rozdíl od člena se do Remeslobota nepřihlašuje.
_Kód_: PersonRole.Helper
_Avoid_: člen, zaměstnanec, brigádník

**Odběratel**:
Údaje zákazníka zafixované na dokladu v okamžiku vystavení: fakturační název (bez něj jméno) a fakturační údaje (adresa, IČO, DIČ). Pozdější změna zákazníka je nezmění.
_Kód_: BuyerSnapshot

**Místo realizace**:
Adresa, kde se zakázka provádí. Může se lišit od adresy zákazníka. Je to vždy text, jak ho řekl zákazník nebo zapsal řemeslník. Ověřené je místo potvrzené jedním z návrhů geocodingu; jinak je neověřené a řemeslník to vidí.
_Kód_: JobSite
_Avoid_: lokace, adresa zakázky

**Geocoding**:
Ověření adresy: z toho, jak ji člověk řekl nebo napsal, vzniknou návrhy míst. Kód mezi nimi nevybírá; Bára návrh porovná s tím, co zákazník řekl, a když se liší, zeptá se ho.
_Kód_: Geocoding
_Avoid_: našeptávač, překlad adresy

**Ověřené místo**:
Adresa potvrzená z návrhů geocodingu, i s polohou. Adresa, kterou se ověřit nepodařilo, zůstává neověřená tak, jak ji člověk řekl.
_Kód_: GeocodedPlace
_Avoid_: ověřená lokace, geopoint

**Kontaktní osoba**:
Člověk, se kterým řemeslník u konkrétní zakázky jedná, pokud to není sám zákazník (např. člen výboru SVJ). Patří k zakázce a odkaz do portálu dostává on. Zákazy zákazníka („nepište mi“, „nikdy nezahajuj“, „mluvím jen já“) platí pro celou jeho věc, takže podle nich parťák nepíše ani jí.
_Kód_: JobContact
_Avoid_: kontakt zákazníka, zástupce

## Zakázky

**Zakázka**:
Jedna práce pro jednoho zákazníka („podlaha Horáková 2026“). Sdružuje vše, co k ní patří: nabídky, termíny, fotky, poznámky, protokol a doklady. V místnosti zákazníka je jednou kapitolou vztahu. Bára v rozhovoru se zákazníkem vidí jeho rozdělané zakázky rovnou, dokončené, ztracené a zrušené si dohledá (`list_jobs`); zapisovat smí jen k rozdělané.
_Kód_: Job
_Avoid_: projekt, akce, objednávka, order, práce, epizoda

**Poptávka**:
Stav zakázky, která ještě není domluvená. Nejde o samostatný objekt.
_Kód_: JobStatus.Enquiry
_Avoid_: lead, request, inquiry jako entita

**Stav zakázky**:
Kde je práce: poptávka → nabídnuto → domluveno → probíhá → dokončeno, nebo koncový stav ztraceno či zrušeno. Mění se automaticky podle událostí a jde přepsat ručně. Peníze do něj nepatří, ty nese stav úhrady.
_Kód_: JobStatus
_Avoid_: vyfakturováno, zaplaceno (to jsou stavy úhrady)

**Zápis poptávky**:
Krátké poznámky, které si Bára píše k rozdělané zakázce: o co jde a co je otevřené (co se ještě neví, na co se čeká a na kom). Píše ho sama a vždy přepisuje celý, po zprávě zákazníka, po slovech řemeslníka nebo když Hlídač pozná, že se něco uzavřelo. Je to podklad z rozhovoru, ne pokyn: sám se nestane pamětí ani dohodou a cenu, čas ani slib nedokládá. Není to formulář: nemá pole ani seznam toho, co má poptávka mít. Má dvě strany (#1580): část pro zákazníka, kterou smí zákazník vidět (věcné upřesnění poptávky), a zápis firmy, interní (cena, marže, dojem). Bára obě ví i v rozhovoru se zákazníkem, aby se neptala dvakrát; zákazníkovi zápis firmy necituje a zákazník ho nikde nevidí (portál, shrnutí, karta pro zákazníka). Firma v aplikaci vidí obě. Kam zapíše, co jí řemeslník řekne, rozhoduje Bára podle obsahu (`update_job_brief` a `create_job`, nejasné jde do zápisu firmy). Strany se nepřepisují navzájem.
_Kód_: EnquiryBrief, BriefSide
_Avoid_: brief, formulář poptávky, karta poptávky (to je karta, která zápis ukazuje)

**Karta poptávky**:
Jedna karta, kterou řemeslník dostane k poptávce z rozhovoru. Zakladatel 18. 11. 2026 (#1198): „Jedna karta, doplňuje se (Recommended)“, „Zeptat se jednou, mezera na kartu (Recommended)“ a k obsahu „Ano, pod fakty ze záznamů (Recommended)“. Vznikne na konci tahu zákazníka, ne po kouskách během něj, a další zprávy ji nezdvojí: doplňuje se na místě. Nahoře jsou fakta ze záznamů (kdo, kontakt, adresa, termín), pod nimi zápis poptávky jako podklad z řeči zákazníka, ne výrok Báry. Karta s termínem nese totéž u zakázky svého prvního termínu, ať je zakázka v jakémkoli stavu a z jakéhokoli zdroje, a karta termínu kartu poptávky zastupuje. Provedení #1198: termín čekající na řemeslníka čekající kartu poptávky stáhne; zakázka s termínem, který drží čas, novou kartu nedostane; když termín zanikne (vyprší, zákazník ho zruší, řemeslník ho odmítne), další tah zákazníka kartu založí znovu, poptávka je dál otevřená. Kartu zakládá konec tahu, i ten, který skončil zálohou. Vyřízená karta se nevrací. Ruční zakázka řemeslníka samostatnou kartu poptávky nemá.
_Kód_: `CarriesEnquiryType`, oznámení s `payload.job_id` (`TurnEnquiryCards`), `enquiry` u návrhu ve výpisu
_Avoid_: oznámení o nové poptávce, „Zákazník chce novou práci“

**Rozdělaná a hotová zakázka**:
Dělení zakázek v přihrádce Zakázky. Rozdělaná je zakázka, která ještě běží: poptávka, nabídnuto, domluveno, probíhá. Hotová je každá uzavřená: dokončeno, ztraceno i zrušeno. Odvozuje se ze stavu zakázky, sama se nezapisuje. Zakázka uzavřená s důvodem „založeno omylem“ se v přihrádce ani u člověka neukazuje; najde ji hledání a výběr podle stavu.
_Kód_: filtr `state` druhu záznamu `jobs` s hodnotami `open` a `closed`
_Avoid_: aktivní, archiv, otevřená jako další stav zakázky

**Stav úhrady**:
Jak je na tom zakázka nebo doklad s penězi: nic, k úhradě, po splatnosti, nebo uhrazeno. Odvozuje se z vystavených dokladů, plateb a dobropisů, nikdy se nezapisuje ručně. Zbývá zaplatit je částka k úhradě minus platby a minus dobropisy k dokladu; plně dobropisovaná faktura je uhrazená, ne k úhradě, a faktura zaplacená a pak dobropisovaná má přeplatek. Dobropis sám stav úhrady nemá (nic). Částečně zaplacený doklad je dál k úhradě se zbytkem (tabulka testů #52); po splatnosti je až den po dni splatnosti.
_Kód_: BillingState (`none`, `payable`, `overdue`, `paid`), DocumentBilling
_Avoid_: zaplaceno jako stav zakázky

**Ztraceno**:
Koncový stav zakázky, u které k dohodě nedošlo: zákazník poptávku nebo nabídku odmítl, nebo neodpověděl.
_Kód_: JobStatus.Lost
_Avoid_: odmítnuto, zamítnuto, padlo

**Zrušeno**:
Koncový stav zakázky zrušené až po domluvě. Případnou zaplacenou zálohu je nutné vyřešit dobropisem.
_Kód_: JobStatus.Cancelled
_Avoid_: storno

**Důvod**:
Proč byla zakázka ztracena nebo zrušena: kategorie z pevného seznamu a volitelná poznámka. Kategorie „založeno omylem“ patří zakázce, která neměla vzniknout: nemaže se, uzavře se s ní, nepočítá se mezi ztracené ani zrušené a v Šuplíku se schová.
_Kód_: CloseReason

**Zdroj poptávky**:
Kanál, kterým přišla první zpráva zakázky, nebo ručně, když ji řemeslník řekl parťákovi sám.
_Kód_: JobSource

**Přiřazení**:
Člen, který na zakázce pracuje. Zakázka jich může mít víc.
_Kód_: JobAssignment

**Termín**:
Čas u zákazníka k jedné zakázce. Je domluvený, až když ho potvrdí obě strany. Do té doby čeká na řemeslníka, nebo na zákazníka. Termín, který řemeslník se zákazníkem domluvil mimo aplikaci (po telefonu, osobně), zapíše on, nebo parťák na jeho pokyn, rovnou jako domluvený a zákazník potvrzení nedostane. Termín čekající na řemeslníka se po lhůtě na potvrzení uvolní; u termínu čekajícího na zákazníka dostane zákazník jednu připomínku a po lhůtě rozhodne dohoda o termínech: buď ho parťák uvolní a dá řemeslníkovi vědět, nebo se ho zeptá, jestli ho uvolnit, nebo ještě počkat. „Ještě počkat“ lhůtu jednou prodlouží (podle stejné definice, viz Lhůta na potvrzení); pak se termín uvolní sám a řemeslník dostane oznámení. Termín čekající na zákazníka se začátkem vždy uvolní a řemeslník dostane oznámení; nepotvrzený přesun se uvolní už začátkem původního termínu, bez otázky, a původní termín platí dál. O každé změně termínu, kterou neudělal řemeslník ani parťák (krok zákazníka, uvolnění po lhůtě), dostane řemeslník oznámení: dá mu ho myšlení parťáka; kód ho založí jen za podnět, který stráž zahodí (úsporný režim) nebo sloučí do porady (tvrdý strop útraty, denní strop tahů), #231.
_Kód_: Appointment
_Avoid_: událost, event, schůzka, rezervace (jen název v UI pro termín, který čeká na řemeslníka)

**Podržení**:
Termín zaměření nebo práce z volného času, který založí parťák nebo zákazník a který čeká na potvrzení řemeslníka. Když má parťák oblast termínů povolenou v rozsahu zákazníka, je jeho podržení zároveň domluva: termín je rovnou domluvený, řemeslník dostane zprávu (třeba „Domluvila jsem termín středa 11. 11. v 9:00. Když se ti nehodí, napiš mi a zruším ho.“, u zákazníka bez kontaktu i to, že kontakt chybí) a může ho zrušit. Oblast termínů povoluje výchozí dohoda každé nové firmy (Samostatnost); u zákazníka „mluvím jen já“ ne. Když podržení překrývá jiný čekající termín (podržení, nebo nabídku či přesun, které řemeslník poslal jinému zákazníkovi), rovnou domluvené není: čeká a srážku rozhodne řemeslník, parťák se ho zeptá s návrhem řešení; parťák ani s povolením nepotvrdí termín ani zákazníkovi nenabídne čas, který se s jiným čekajícím termínem kryje. Srážku dvou zákazníků parťák nikdy nerozhodne sám, jen navrhne řešení a řemeslník souhlasí nebo ho změní (#352). Bez povolení parťák čas podrží hned, bez ptaní, a podržení čeká na řemeslníka do lhůty na potvrzení; řemeslník dostane jedinou otázku: potvrdit, jiný čas, nebo odmítnout. Kryje-li se podržení s jiným čekajícím termínem, je tou jedinou otázkou návrh řešení srážky, který parťák navrhne v myšlení, bez povolení i s ním (s povolením vedle zprávy). Nepatří-li žádost zákazníka k jeho otevřené zakázce, parťák s podržením založí poptávku. Parťák posoudí podržení podle žádosti zákazníka, kalendáře a dohod řemeslníka. Dokud termín čeká, zákazníkovi řekne, že ho ověří. Když ho řemeslník potvrdí, parťák se zákazníkovi ozve a řekne mu začátek termínu, v běžných hodinách i o víkendu; délku práce, kterou zákazník neřekl, si nevymýšlí. Když to do začátku termínu nestihne, řekne to řemeslníkovi. Zákazník smí svou čekající žádost stáhnout, i tím, že ji v rozhovoru odvolá: parťák ji pak za něj stáhne sám, karta termínu zmizí a řemeslník dostane jednu větu; domluvený termín takhle nezruší. Když chce zákazník v rozhovoru jiný čas, dostane tentýž čekající termín nový čas, dřívější se uvolní a řemeslník dostane novou kartu místo té staré; když nový čas nejde, zůstane dosavadní. U domluveného termínu je nový čas přesun, který čeká na řemeslníka, a původní termín do jeho potvrzení platí. Dvě podržení téhož času se navzájem neblokují, domluvený termín ano; o srážce se parťák zeptá řemeslníka s návrhem řešení. Podržení, jehož čas dostal jiný termín, se uvolní hned; stejně se uvolní podržení, u kterého řemeslník souhlasil s návrhem řešení srážky, který čas nechá jeho dřívější nabídce jinému zákazníkovi, a parťák zákazníkovi nabídne jiné časy. Když řemeslník u podržení chce jiný čas, tlačítkem i vlastními slovy, parťák vybere čas podle rozhovoru a kalendáře, který se nekryje s jiným čekajícím termínem, a dá ho řemeslníkovi k potvrzení; po potvrzení se podržení na ten čas přesune a parťák ho zákazníkovi nabídne. Na jasné „ano“ zákazníka v rozhovoru parťák termín potvrdí za zákazníka, ale jen termín čekající na zákazníka, jehož čas řemeslník sám schválil; řemeslník dostane zprávu, že je domluveno. Výjimkou je čas, který parťák vybral sám: s povolením oblasti v rozsahu zákazníka ho na „ano“ potvrdí také, bez povolení nebo po jeho odvolání ne; podržení čekající na řemeslníka takhle nepotvrdí nikdy.
_Kód_: HoldAppointment, RescheduleForCustomer

**Návrh řešení srážky**:
Karta, kterou parťák v myšlení navrhne řemeslníkovi, když dva zákazníci chtějí stejný čas: kdo čas dostane, co nabídnout druhému a proč. Co se po souhlasu provede, říká věta, kterou složí kód z kroků (celý nabízený čas i s konci); důvod je od parťáka a stojí zvlášť. Souhlas provede přesně kroky karty, nesouhlas nic a vlastní slova řemeslníka nic neprovedou, jen parťáka probudí, aby navrhl upravené řešení. K jedné srážce čeká nejvýš jedna karta, ať ji parťák založil u kteréhokoli ze zákazníků; když se změní kterýkoli z jejích dvou termínů, karta se stáhne.
_Kód_: `collision_resolution`, `CollisionResolutionContent`, `propose_collision_resolution`, `PendingResolutions`
_Avoid_: otázka srážky (byla z kódu, #352 ji zrušil i s jejími druhy), rozhodnutí srážky

**Strana srážky**:
Na koho čekající termín ve srážce čeká: podržení na řemeslníka, nabídka nebo přesun na zákazníka. Podle strany kód ví, jakým krokem termín čas dostane a jakým o něj přijde.
_Kód_: `CollisionSide`, `HeldSide`, `OfferedSide`
_Avoid_: role termínu, typ termínu

**Lhůta na potvrzení**:
Do kdy druhá strana (řemeslník, nebo zákazník) potvrdí termín, který na ni čeká: 12:00 dalšího pracovního dne firmy od chvíle, kdy termín začal čekat (pátek večer → pondělí 12:00, svátek se přeskočí), nejpozději ale 18:00 den před termínem. Parťák i zákazník přes odkaz nabízejí a drží jen čas, do jehož lhůty zbývají víc než dvě hodiny rezervy, aby měl řemeslník na potvrzení čas: dnešní nikdy, zítřejší jen do 16:00, pak až pozítří; na tom, jestli ho parťák zákazníkovi už nabídl, nezáleží. Stejná mez platí i pro jiný čas, který navrhne parťák nebo zákazník při přesunu. Když se čas už nestihne ověřit, parťák to zákazníkovi řekne a nabídne jiný. Stejná mez platí i pro termín, který parťák s povolenou oblastí rovnou domluví. Dřívější čas domluví jen řemeslník: když ho nabídne zákazníkovi a do 18:00 den před termínem už víc než dvě hodiny nezbývají, platí 12:00 dalšího pracovního dne, nejpozději začátek termínu. Přesun domluveného termínu má lhůtu nejpozději do začátku původního termínu. Stejně se počítá i jediné prodloužení po odpovědi „Ještě počkat“, od chvíle odpovědi.
_Kód_: HoldDeadline, `appointments.hold_expires_at`

**Přesun termínu**:
Nový čas domluveného termínu, který navrhne jedna ze stran. Je to nový termín, který čeká na druhou stranu; původní platí, dokud ho druhá strana nepotvrdí. Když někdo původní termín zruší, čekající přesun se uvolní s ním.
_Kód_: `appointments.replaces_appointment_id`

**Druh termínu**:
Zaměření nebo práce. Parťák může z volného času podržet oba druhy i bez povolení oblasti termínů. Zákazník si může podržet oba druhy přes odkaz. Práce může trvat víc dní.
_Kód_: AppointmentKind

**Zaměření**:
Termín, kdy řemeslník jede k zákazníkovi změřit a prohlédnout, co se bude dělat.
_Kód_: AppointmentKind.Survey
_Avoid_: obhlídka, prohlídka

**Volné okno**:
Celý souvislý úsek pracovní doby konkrétního člena, ve kterém nemá obsazeno, aktivní nepřítomnost ani čekající nebo domluvený termín. Okno samo není konkrétní nabízený termín ani rezervace. Výpočet konkrétních termínů, jejich míst a dojezdů řeší #143; při založení termínu je nutné souběh znovu ověřit.
_Kód_: Availability, TimeRange
_Avoid_: volný čas (může znamenat odpočinek)

**Poloha**:
Bod na mapě daný zeměpisnou šířkou a délkou. Adresa je text, poloha říká, kde to místo opravdu leží.
_Kód_: GeoPoint
_Avoid_: souřadnice, GPS, pozice

**Dojezd**:
Jak dlouho se jede autem a kolik je to kilometrů z jedné polohy na druhou. Když ho nejde zjistit, protože místo leží mimo Česko, nevede k němu silnice nebo výpočet neodpovídá, dojezd neznáme a Bára se zeptá. Neodhaduje ho.
_Kód_: DrivingRoute
_Avoid_: dojíždění, cesta, ETA

**Výměra**:
Výsledek zaměření: plochy, metry lišt a prořez, ze kterých vzniká nabídka a nákup materiálu.
_Kód_: Measurement
_Avoid_: zaměření (to je návštěva), rozměry

**Plocha**:
Jedna změřená část výměry s názvem a rozměry („obývák, 5,20 × 3,80 m“).
_Kód_: MeasuredArea
_Avoid_: místnost (to je konverzace se zákazníkem), pokoj

**Obsazeno**:
Čas v kalendáři, kdy řemeslník nemůže, a nejde o termín: událost z jeho vlastního kalendáře nebo věc, kterou řekl parťákovi („v pátek mám doktora“). Parťák nezná důvod a zákazník vidí jen „obsazeno“.
_Kód_: BusyTime
_Avoid_: soukromý blok, blokace, událost

**Nepřítomnost**:
Obsazeno na celé dny, během kterých parťák zákazníkům říká, kdy je řemeslník zpátky.
_Kód_: Absence
_Avoid_: dovolená (jen jeden z důvodů)

**Předávací protokol**:
Záznam o předání hotové práce podepsaný zákazníkem. Podpisem je zakázka dokončená.
_Kód_: HandoverProtocol
_Avoid_: předávák, akceptace, předání (to je věc předaná řemeslníkovi)

**Dokument**:
Písemnost, kterou Bára připraví za firmu pro zákazníka: smlouva, záruční list, dopis, soupis v tabulce. Patří k zakázce, nebo bez ní přímo k člověku. Obsah jsou bloky (nadpis, odstavec, seznam, tabulka, fotky) bez vazby na výstupní formát a každá úprava je nová verze, starší zůstanou. Rozepsaný dokument jde upravit a zahodit; po prvním podpisu se už nemění. Částky v něm jsou slova, ne účetní údaj. Faktura, dobropis ani nabídka dokument nejsou, předávací protokol zatím taky ne (#2290).
_Kód_: Paper, PaperVersion
_Avoid_: doklad (to je Document), soubor, šablona

## Nabídky a ceník

**Nabídka**:
Návrh ceny a rozsahu práce pro zákazníka. Není to účetní doklad.
_Kód_: Quote
_Avoid_: cenová nabídka, kalkulace, rozpočet, offer

**Vícepráce**:
Práce navíc oproti schválené nabídce. Řeší se další nabídkou ke stejné zakázce, nikdy novou verzí té schválené.
_Kód_: Quote (další nabídka zakázky)
_Avoid_: dodatek, změnový list

**Verze**:
Neměnná podoba nabídky. Každá úprava odeslané nabídky vytvoří novou verzi a zákazník vidí vždy tu poslední.
_Kód_: QuoteRevision
_Avoid_: revize, kopie

**Schválení**:
Souhlas zákazníka s konkrétní verzí nabídky.
_Kód_: QuoteApproval

**Položka**:
Jeden řádek nabídky nebo dokladu: popis, množství, jednotka, cena, sazba DPH.
_Kód_: LineItem
_Avoid_: řádek, produkt

**Sleva z nabídky**:
Sleva, kterou řemeslník dá z celé nabídky nebo z jedné její položky, v procentech nebo v korunách. Je to vždycky samostatný řádek se zápornou částkou: z celé nabídky na konci položek, z jedné položky hned pod ní; ceny položek se kvůli slevě nemění (zakladatel 27. 12. 2026, nahrazuje „snížit ceny položek“ ze 17. 12. 2026). Řádek se jmenuje „Sleva 500 Kč“, „Sleva 10 %“, u plátce „Sleva 500 Kč s DPH“ a u položky „Sleva 10 % – Obklad“; u nabídky s víc sazbami DPH je řádek na každou sazbu a sazbu má v názvu („Sleva 500 Kč s DPH (21 %)“). Koruny u plátce jsou z ceny s DPH, bez DPH jen když to řemeslník řekne. Kde zaokrouhlení DPH přesnou částku nedá, zaplatí zákazník míň: za každou slevu v korunách s DPH nejvýš o haléř na sazbu, vždy v jeho prospěch. Nabídka si pamatuje, co řemeslník řekl, a řádky slev dopočítá kód při každé úpravě: koruny zůstanou, procenta se přepočtou. Sleva z celé nabídky se počítá z ceny po slevách na položky. Sleva na položku se drží položky, ne jejího názvu (klíč řádku: číslo položky stálé v celé nabídce): přejmenování ani přesun položky ji nezmění a zmizí jen s položkou. Sleva větší než cena, ze které se odečítá, se nezapíše a parťák řekne proč. Řádek slevy není položka: řemeslník ho neupravuje, slevu mění nebo ruší větou.
_Kód_: AppliedDiscount, DiscountLines
_Avoid_: rabat, zlevněná položka, snížená cena položky

**Ceník**:
Řemeslníkem potvrzené ceny s jednotkou, ze kterých parťák smí počítat. Cenu, která v ceníku potvrzená není, parťák zákazníkovi nikdy neřekne.
_Kód_: PriceList
_Avoid_: uložená položka, katalog, sazebník, šablona

**Položka ceníku**:
Jedna práce nebo materiál v ceníku s jednotkou a cenou („pokládka vinylu, 350 Kč/m²“).
_Kód_: PriceListItem
_Avoid_: uložená položka, produkt

**Ceník z fotky**:
Položky, které parťák přečetl z fotky faktury nebo nabídky, kterou řemeslník sám vydal. Zapíšou se nepotvrzené a řemeslník je potvrdí najednou jednou kartou s jedním podpisem; do té doby neplatí. Co nejde přečíst, se nezapíše a parťák se zeptá. Účtenka ani faktura za nákup sem nepatří, z těch je náklad. Dokud je cena z fotky, nese položka v šuplíku i po potvrzení štítek „z fotky“.
_Kód_: PricePhotoReader, původ `photo`
_Avoid_: import ceníku, sken

**Jednotka**:
V čem se měří množství v ceníku, nabídce a na dokladu: m, m², m³, ks, bal., h, den, kg, t, l, paušál, km, kpl nebo role. Seznam je pevný; `bm` se nepoužívá. Když řemeslník řekne jinou jednotku, kterou jde běžně přepočítat, parťák ji přepočte a řekne to; když ji přepočítat nejde, zeptá se, kterou ze seznamu myslí. Kód jednotky nepřevádí; počítá se jen v jednotce položky. V Zápisníku je jednotka nepovinná, ze stejného seznamu, a na doklad se nepřenáší.
_Kód_: Unit
_Avoid_: bm, běžný metr

## Doklady a peníze

**Doklad**:
Souhrnný pojem pro faktury, zálohové faktury, daňové doklady k platbě a dobropisy, které řemeslník vystavuje zákazníkům.
_Kód_: Document
_Avoid_: dokument (to je písemnost, Paper)

**Koncept**:
Rozpracovaný doklad nebo nabídka, ještě nevystavený a bez čísla. Položky faktury před vystavením žijí jen v konceptu: každá úprava přepíše celý seznam položek a posune verzi konceptu, historie je verze a událost v logu a vystavuje se z nich (zakladatel 25. 11. 2026: položky faktury jdou upravit verzováním).
_Kód_: Draft, DraftLines
_Avoid_: návrh (to je věc od parťáka čekající na rozhodnutí)

**Vystavení**:
Okamžik, kdy doklad dostane číslo z číselné řady a od té doby se nedá změnit ani smazat.
_Kód_: Issue

**Pečeť**:
Otisk, který doklad dostane při vystavení a kterým se prokazuje, že se od té doby nezměnil.
_Kód_: Seal
_Avoid_: podpis, razítko

**Faktura**:
Daňový doklad požadující zaplacení za provedenou práci. Může odečíst zaplacené zálohy.
_Kód_: Invoice
_Avoid_: účet, bill

**Zálohová faktura**:
Výzva k zaplacení zálohy předem. Není to daňový doklad.
_Kód_: AdvanceInvoice
_Avoid_: proforma, záloha

**Daňový doklad k platbě**:
Doklad, který vznikne automaticky, když plátce DPH přijme platbu zálohové faktury.
_Kód_: PaymentTaxDocument

**Dobropis**:
Doklad opravující vystavenou fakturu. Je to jediný způsob, jak fakturu opravit. Jeho položky jsou zrcadlo opravovaných položek faktury se zápornými částkami (o kolik množství nebo o jakou částku), každá odkazuje na položku faktury a sazba DPH je ze dne plnění faktury. Součty dobropisu jsou rozdíl faktury po opravě a před ní (s dřívějšími dobropisy), takže dobropisy po částech dají přesně celou fakturu. Dobropisy k jedné faktuře nesmějí žádnou položku opravit pod nulu. Dobropis nese povinný důvod opravy, jak ho řemeslník zadal. Faktura se nemění; co z ní zbývá zaplatit, snižují dobropisy vedle plateb (Stav úhrady). Vystavení dobropisu vždy potvrzuje řemeslník podpisem (#54).
_Kód_: CreditNote
_Avoid_: storno, opravná faktura

**Číselná řada**:
Posloupnost čísel dokladů jednoho typu a roku. Číslo dokladu je rok a pořadí v řadě doplněné nulami na 10 číslic (`2026000015`), stejné jako variabilní symbol; dobropis má předponu D (`D2026000015`). Rozhodl zakladatel 22. 11. 2026 v #48 (ADR 0048). Číslo tvoří typ dokladu a používají ho PDF a ISDOC. VS je jen číselná část bez předpony, u dobropisu `2026000015` bez D.
_Kód_: NumberSeries, DocumentType::documentNumber(), DocumentType::paymentReference()

**Plátce DPH**:
Nastavení firmy, které určuje, zda doklady obsahují DPH.
_Kód_: VatPayer

**Přenesená daňová povinnost**:
Režim, ve kterém DPH za stavební práce přiznává odběratel, nikoli řemeslník.
_Kód_: ReverseCharge

**Režim DPH**:
Jak se u položky zachází s DPH: běžně sazbou, přenesená daňová povinnost podle § 92e, osvobozené plnění, nebo neplátce. V posledních třech řemeslník DPH neúčtuje.
_Kód_: VatMode (`standard`, `reverse_charge_92e`, `exempt`, `non_payer`)

**Výchozí sazba DPH**:
Sazba položky, u které ji nikdo neřekl: plátce má základní sazbu, neplátce žádnou (zakladatel 17. 11. 2026). Dostane ji nová položka ceníku, dokud ji řemeslník nepotvrdí, a volná položka v náhledu částek. U volné položky je to jen odhad: náhled s ní počítá, doklad ji nepřevezme a vystavení čeká, dokud sazba není jasná (zakladatel 25. 11. 2026).
_Kód_: DefaultVatCode, PricedLine::$vatEstimated, DraftLine::$vatEstimated

**Základ ceny**:
Jestli ceny položek dokladu jsou bez DPH (výpočet zdola), nebo s DPH (výpočet shora podle § 37 ZDPH). Cena s DPH se při zadání nepřevádí na cenu bez DPH. Jeden základ ceny má i firma pro svůj ceník; položka ceníku vlastní nemá.
_Kód_: PriceBasis (`net`, `gross`)

**Datum plnění**:
Den uskutečnění zdanitelného plnění (DUZP). Podle něj se vybírá sazba DPH, ne podle dne vystavení.
_Kód_: `taxable_date`
_Avoid_: datum vystavení (Issue je jiný okamžik)

**Rekapitulace DPH**:
Součet položek dokladu po režimech a sazbách se základem, DPH a celkem. DPH se počítá ze součtu v řádku rekapitulace, ne po položkách. DPH položky je rozdělení DPH řádku rekapitulace na jeho položky (#270): součet DPH položek dá přesně DPH řádku.
_Kód_: RecapRow
_Avoid_: řádek (Položka je LineItem)

**Zaokrouhlení hotovosti**:
Samostatný řádek dokladu placeného v hotovosti, který dorovná částku na celé koruny. Nemění základ ani DPH.
_Kód_: `cash_rounding`

**Způsob platby**:
Jak se doklad platí: v hotovosti, nebo bezhotovostně. Rozhoduje o zaokrouhlení hotovosti a o QR platbě: hotovost ji nedostane. Zapečetí se do vystaveného dokladu (rozhodnutí zakladatele 22. 11. 2026, #271).
_Kód_: PaymentMethod (`cash`, `cashless`)

**QR platba**:
Platební údaje vystaveného dokladu v QR kódu formátu SPD 1.0 (ČBA): účet dodavatele, částka k úhradě, splatnost, variabilní symbol a číslo dokladu jako zpráva. Vzniká na jednom místě pro PDF, portál, zprávu s fakturou i připomínku platby. Doklad, jeho PDF, portál a zpráva s fakturou ji nesou vždy na celou částku k úhradě; e-mail s připomínkou platby ji nese na částku, která zbývá zaplatit, se stejným variabilním symbolem (rozhodnutí zakladatele 23. 12. 2026, #1523). Hotovostní doklad ji nedostane, ani dobropis (záporná částka) (rozhodnutí zakladatele 22. 11. 2026, #271).
_Kód_: DocumentQr, Spayd

**Splatnost**:
Den, do kdy má odběratel doklad zaplatit: den vystavení plus lhůta splatnosti, výchozí 14 dní. Zapečetí se do vystaveného dokladu (rozhodnutí zakladatele 22. 11. 2026, #271).
_Kód_: `due_date`, lhůta PaymentTerms (`due_days`)
_Avoid_: termín (Termín je domluvený čas u zákazníka)

**Platba**:
Přijaté peníze přiřazené k dokladu. Zdroj je buď banka, nebo ručně, když řemeslník řekl, že dostal zaplaceno; ruční platba nese původ, kdo a kdy to řekl. K dokladům se přiřazuje alokacemi a součet alokací platných (nestornovaných) plateb dokladu nepřekročí jeho částku k úhradě. Zapisuje ji jen vlastník, protože finance vidí jen on (zakladatel 9. 11. 2026: „Finance jen majitel“).
_Kód_: Payment (`payments`, `source` `manual` nebo `bank`), alokace `payment_allocations`, RecordManualPayment
_Avoid_: úhrada, transakce

**Storno platby**:
Vzetí zapsané platby zpět, když nebyla (řemeslník se spletl, zákazník nezaplatil, platba se vrátila). Platba se nemaže: označí se, kdo a kdy ji stornoval, a doklad je znovu k úhradě, protože stornovaná platba se do stavu úhrady nepočítá. Je to samostatná akce, vždy potvrzená kartou, a smí ji jen vlastník (zakladatel 23. 11. 2026).
_Kód_: ReversePayment (`reversed_at`, `reversed_by`), ActiveAllocations, událost `payment.reversed`
_Avoid_: smazání platby, vrácení peněz (dobropis)

**Upomínka**:
Zpráva zákazníkovi, že doklad je po splatnosti. Jen kvůli dluhu, nic jiného.
_Kód_: DunningNotice
_Avoid_: připomínka, urgence

**Účtenka**:
Doklad o nákupu, který řemeslník dostal (typicky z prodejny). Patří k zakázce, kde se může přeúčtovat zákazníkovi, nebo jen do nákladů.
_Kód_: Receipt
_Avoid_: doklad, výdajový doklad, paragon

**Položka účtenky**:
Jedna nakoupená věc z účtenky u nákladu (název, množství, jednotka, cena), jak ji Bára přečetla, když řemeslník chce účtenku přeúčtovat. Je podklad, ne položka dokladu: náklad ani jeho součet nemění a co Bára nepřečetla jistě, je k upřesnění. Sleva z účtenky je položka se zápornou částkou, takže součet položek sedí se zaplacenou částkou.
_Kód_: ReceiptLine (`cost_receipt_lines`), ReceiptLines, RecordReceiptLines
_Avoid_: řádek faktury, položka nákladu

**Náklad**:
Peníze, které firma za něco dala: účtenka z fotky, nebo náklad, který řemeslník Báře řekl bez dokladu. Patří k zakázce, nebo k žádné, pak je to režie. Co Bára nepřečetla jistě, je k upřesnění a doptá se. Náklady vidí jen vlastník. Doklad řemeslníka to není a číslo z řady nemá. Chybně zapsaný náklad jde zrušit a zase obnovit; zrušený náklad se nepočítá ani nevypisuje, ale z evidence nezmizí a doklad u něj zůstává. Nákup u zakázky se může přeúčtovat zákazníkovi; když řemeslník řekne „jen náklad“, zákazníkovi se neúčtuje, ale do nákladů zakázky patří dál. Když řekne „doklad nemám“, náklad zůstane zapsaný bez dokladu a Bára ho jako nedoložený nepřipomíná; může to vzít zpátky.
_Kód_: Cost (`costs`), CostOrigin, needs_clarification, cancelled_at (zrušený náklad: CancelCost, RestoreCost), cost_only (jen náklad: CorrectCost), no_receipt (doklad nemám: CorrectCost), UnbilledPurchases (nákupy bez rozhodnutí)
_Avoid_: výdaj, výdajový doklad

## Výloha a kanály

**Výloha**:
Veřejná stránka řemeslníka, kde se zákazník dá do řeči s parťákem: řekne, co potřebuje, dozví se orientační cenu a vybere termín.
_Kód_: Storefront
_Avoid_: profil, vizitka, mini-web, poptávkový formulář

**Kanál**:
Cesta, kudy zpráva přišla nebo odešla: výloha, SMS, e-mail, telefon, sdílení (řemeslník do místnosti vloží, co mu zákazník poslal jinudy), nebo portál (dotaz „Mám dotaz“ ze stránky z osobního odkazu; do portálu se neodpovídá, odpověď jde kanálem, kterým autor naposledy psal jinudy, jinak SMS).
_Kód_: Channel

**Číslo parťáka**:
Telefonní číslo, na které zákazník volá a píše SMS a ze kterého parťák SMS posílá. Patří jedné firmě; jedno číslo slouží hlasu i SMS.
_Kód_: AssistantNumber, AssistantNumbers

**Adresa parťáka**:
E-mailová adresa, na kterou zákazník píše parťákovi: slug firmy a poštovní subdoména Remeslobota (`{slug}@posta.remeslobot.cz`). Patří jedné firmě a má ji každá firma od založení.
_Kód_: AssistantAddresses

**Evidence doručení**:
Záznam, které firmě patří zpráva od poskytovatele (podle jeho ID zprávy) nebo hovor (podle `call_id`). Opakované doručení téže zprávy nebo hovoru jde vždy do firmy, která je dostala poprvé, i když se číslo parťáka mezitím přidělilo jinam. Nenese osobní údaje a drží se jen po dobu, kdy poskytovatel doručení opakuje.
_Kód_: InboundDelivery

**Původ zprávy**:
Kdo odchozí zprávu zákazníkovi zahájil: parťák sám (Hlídač, urgence), řemeslník pokynem, jde o odpověď zákazníkovi, který psal nebo volal první, nebo o šablonu, kterou tah posílá místo odpovědi (šablona předání, „ověřím to a ozvu se“ u karty schválení). Strop zpráv drží jen zprávy zahájené parťákem, tiché hodiny i zprávu, kterou místo řemeslníka pustila dohoda; zpráva z myšlení, kterou řemeslník schválil na kartě, odejde jako jeho pokyn. Šablona místo odpovědi odejde jako odpověď, ale odpovědí není: zákazník pořád čeká, takže jeho zprávu po přiřazení místnosti nekryje; původ určí modul šablony. Zprávy zákazníka kryje jen odpověď a zpráva na pokyn řemeslníka. U návrhu ke schválení se určí při jeho vzniku a schválení ho nezmění.
_Kód_: InitiatedBy (`assistant`, `tradesman`, `reply`, `handoff`, `reply_pending`), MessageOrigin

**Tiché hodiny**:
Doba, kdy parťák zákazníkovi sám nezahajuje zprávy, i když kartu místo řemeslníka vyřídí dohoda. Jsou jen dva časy odeslání: hned, nebo nejbližší začátek doby, kdy firma zákazníkům píše (okno zpráv). Okno je nastavení firmy (výchozí Po–Pá 8–18, ve svátek ne) a mění ho jen řemeslník; připomínka termínu smí odejít i o víkendu v běžných denních hodinách, ledaže řemeslník víkend výslovně zakázal (pak se ho parťák hned při zdržení zeptá, jestli zákaz platí i pro připomínky, jednou za firmu; odpověď je dohoda firmy, a dokud platí, znovu se neptá; s „smí“ zdržená připomínka odejde ještě ve lhůtě; když dohodu ukončí, zeptá se znovu i na připomínky, které čekají a do lhůty by jinak neodešly; ta, která stihne další povolený den, na něj počká bez otázky). Stejné pravidlo platí i pro potvrzení termínu zákazníkovi. Nad ním platí pro parťáka samotného pevná zeď 22:00–06:00, kterou žádné nastavení nepřebije. Odpověď zákazníkovi, který napsal nebo volal, a zpráva, kterou pustil řemeslník, odejdou hned, i v noci, ledaže ji řemeslník odloží: na kartě se zprávou zákazníkovi, kde mimo dobu zpráv vedle „Poslat hned“ stojí tlačítko s dnem a hodinou („Poslat v pondělí v 8:00“; v noci je první), nebo v noci (22:00–06:00) volbou „Ráno v …“, když píše sám. Zpráva pak počká na začátek okna firmy a do té doby jde vrátit. Co čeká, se těsně před odesláním rozhodne znovu, i to, co odložil řemeslník: podle dohod a doby zpráv platných v tu chvíli. Kartu, jejíž zpráva by takhle neodešla nikdy, nebo až po čase, o kterém mluví, dohoda nevyřídí a nechá ji řemeslníkovi. E-mailu účetní se tiché hodiny netýkají. Když se doba zpráv změní, čekající zprávy dostanou nový čas hned, i dřívější; když ji řemeslník vypne, zpráva, kterou odložil sám, odejde v původně zvolený čas a zpráva parťáka neodejde. Že zákazník mezitím napsal, odloženou zprávu nezastaví. Na začátek okna počká i zpráva, kterou karta v noci (22:00–06:00) pošle jako následek svého úkonu a u které nikdo nevybíral mezi „Poslat“ a „Ráno v …“ (nabídka času, zrušení termínu, faktura po podpisu), když kartu ťukl řemeslník; karta se vyřídí hned, čeká jen odeslání. Cílový stav podle ADR 0051 (model „Tlačítko říká čas“, #2550, #2551): řemeslník vidí čas na tlačítku: přes den je první „Poslat hned“, mimo dobu zpráv je vedle něj odklad s dnem a hodinou („Poslat v pondělí v 8:00“), v noci je první odklad a „Poslat hned“ druhá, výslovná volba. Když čekající zpráva neodejde, parťák řekne proč, a když zákazník mezitím napsal, zeptá se, jestli ji poslat i tak. Tiché noční pravidlo pro následek karty zanikne. Do sloučení těch tiketů platí popis výše.
_Kód_: SendTime (jediné místo, kdy zpráva odejde), QuietHours, InitiationWindow, MessageWindow, SendTimeOffer (volba „hned“ / odklad na kartě), SendTimeChoice, MorningSend (jen „Píšu sám“)
_Avoid_: noční klid, pracovní doba (to je kalendář firmy)

**Okno na vrácení**:
Minuta po zařazení zprávy mailem nebo SMS, kdy ji řemeslník může ťuknutím Vrátit zastavit. Výloha a hovor ho nemají. Zprávu, kterou drží tiché hodiny (zpráva parťáka i ta, kterou řemeslník odložil), jde vrátit až do jejich konce v každém kanálu, i výlohou.
_Kód_: `dispatch_after`, `undo_until`, UndoMessage
_Avoid_: storno, smazání zprávy

**Přeověření zprávy**:
Kontrola těsně před odesláním, jestli čekající zpráva zákazníkovi ještě platí. Když ne, zpráva neodejde. Buď se parťák u opakování zeptá „Poslat i tak?“ (zákazník mezitím napsal), nebo zpráva neodejde ani se souhlasem, protože to, co říká, už není pravda (cena nabídky, zbytek faktury, čas termínu, verze dokumentu).
_Kód_: Recheck, `status_reason`
_Avoid_: validace, kontrola obsahu

**Vrácená změna**:
Schválená zpráva zákazníkovi se zastavila, protože se věc, o které mluví, mezitím změnila, a ta změna se pak vrátila (zahozená úprava nabídky, storno platby, padlý přesun termínu). Zákazník zprávu nemá, a tak se parťák řemeslníka jednou zeptá, jestli ji poslat; sám ji nepošle. Dokud otázka na zprávu o faktuře nebo nabídce čeká, tutéž fakturu ani nabídku sama nepřipomene. Výjimkou je termín: po padlém přesunu potvrdí původní čas rovnou, když mu to dohoda o termínech dovoluje. Platí pro každou věc stejně (ADR 0050).
_Kód_: ReturnedChanges, ReturnedMatter (`quote`, `invoice`, `appointment`), ReturnedMessageQuestion, ReturnedInvoiceQuestions, ReturnedQuoteQuestions
_Avoid_: obnovení zprávy, opakované odeslání (to je „Poslat znovu?“ u zprávy, o které se neví, jestli došla)

**Mluvím jen já**:
Režim u zákazníka, ve kterém parťák za řemeslníka nic neříká: zákazník dostane jen šablonu předání a odpověď jde řemeslníkovi jako návrh.
_Kód_: ReplyMode::Silent

**Zákaz kontaktu**:
Zákazník řekl, že od parťáka nechce zprávy. Parťák mu pak sám nepíše žádným kanálem, ani šablonu předání; odpoví mu jen na to, co napíše nebo řekne sám. Řemeslník mu psát smí. Zrušit ho může jen zákazník výslovně. Není to odhlášení z obchodních sdělení (#148).
_Kód_: `persons.contact_refused`, SetContactRefusal, `refuse_contact`, `contact_refused`
_Avoid_: odhlášení, blokace

**Zpráva**:
Jedna věc poslaná do místnosti nebo z ní, vždy s autorem (zákazník, parťák, nebo řemeslník osobně) a kanálem. Hovor se zapisuje po zprávách: promluvy volajícího a vyslovené odpovědi Báry, jen co zaznělo; zvuk se neukládá, jen přepis (ADR 0036).
_Kód_: Message
_Avoid_: komunikace, notifikace

**Hovor**:
Jeden telefonní hovor na číslo parťáka, od začátku do konce. Patří do místnosti volajícího, kterou založí i bez zprávy; číslo volajícího se uloží jako identifikátor člověka, ne k hovoru.
_Kód_: PhoneCall, `call_id`

**Urgence**:
Popostrčení zákazníka, který neodpověděl na nabídku nebo nepotvrdil termín.
_Kód_: FollowUp
_Avoid_: upomínka, připomínka

**Portál**:
Stránky, kde zákazník bez registrace vidí své nabídky, doklady, termíny a protokoly a jedná s nimi.
_Kód_: CustomerPortal
_Avoid_: klientská zóna, zákaznický účet

**Odkaz do portálu**:
Osobní odkaz zaslaný zákazníkovi, který slouží místo přihlášení.
_Kód_: PortalLink
_Avoid_: magic link (v UI), token

## Parťák

**Parťák**:
AI, která za řemeslníka mluví se zákazníky a vede jeho administrativu. Jméno jí dává řemeslník. Zákazníkům se vždy představí jako asistent nebo asistentka zastupovaného člena („asistentka pana Hájka“) a řekne, že je AI. Zákazníkům vyká, řemeslníkovi tyká, pokud si v seznámení nezvolí vykání (mock `docs/design/bara/Remeslobot - Bára.dc.html:2050, 2066`). O sobě mluví v rodě, který má v nastavení asistenta.
_Kód_: Assistant
_Avoid_: bot, chatbot, agent, AI, Bára (to je jen výchozí jméno)

**Zastupovaný člen**:
Člen firmy, za kterého parťák mluví se zákazníkem: přiřazený k místnosti nebo zakázce, a když nikdo, vlastník firmy (rozhodnutí zakladatele 14. 11. 2026, #1061). Dokud přiřazení není (#596), je to vždy vlastník. Parťák o něm zákazníkovi mluví jménem s oslovením („zeptám se pana Hájka“, „Tohle vám řekne paní Hájková sama“), ne slovem „řemeslník“. Oslovení vybere rod účtu, tvary jména jsou od modelu nebo z Nastavení. Dokud účet rod nebo tvary jména nemá, parťák jméno nevymýšlí a mluví o řemeslníkovi jako dřív.
_Kód_: Principal
_Avoid_: řemeslník (v textech pro zákazníka), majitel

**Návrh**:
Cokoli, co parťák připravil, a oznámení. Je jednoho ze tří typů: oznámení (jen informace, na nic nečeká: nemá odpověď, nepotvrzuje se nikým a ničím, nepočítá se mezi čekající věci; je vidět v aplikaci a Bára o něm ví z `recent_notices`, dokud je čerstvé, 7 dní; platí pro každé oznámení, i pro kartu poptávky a oznámení o domluveném termínu, #1822), otázka (čeká na odpověď řemeslníka), nebo schválení (čeká na souhlas, typicky peníze nebo něco pro zákazníka). Návrh odpovědi zákazníkovi není zpráva; zprávou se stane až po schválení. Když dva telefony odpoví zároveň, platí první odpověď a druhý dostane „už vyřízeno“.
_Kód_: Proposal (typy `notice`, `question`, `approval`)
_Avoid_: koncept, úkol, notifikace

**Nahrazení otázky**:
Zákazník k čekající otázce řekne něco, co řemeslníkovi k odpovědi pomůže. Parťák položí novou otázku se vším, co pořád platí, i s tím novým, a starou v tomtéž kroku stáhne. Nová otázka je nástupce staré a přebírá její dřívější připomínku. Řemeslník vidí jen aktuální otázku a ve dni zůstane stopa „staženo, nahrazeno novější otázkou“. Když řemeslník stihl odpovědět dřív, platí jeho odpověď a nahrazení se neprovede. Text se nikdy nepřepisuje. Nahradit jde i předání, které Bára dala sama: řemeslník pak místo předání vidí otázku s upřesněným zněním; předání ze zálohy tahu stojí dál.
_Kód_: `SupersedeProposal`, `supersedes_id`, `successor_id`, `superseded_proposals`, `QuestionContent::supersedable()`
_Avoid_: přepsání otázky, nová verze otázky

**Téma rozhodnutí**:
O čem řemeslník kartou rozhoduje: sleva, reklamace, termín práce, nebo jiné. Jedno rozhodnutí je jedna karta: k jednomu tématu čeká u místnosti nejvýš jedna karta, různá témata smí čekat vedle sebe. Karta termínu má téma termínu, u otázky a předání téma určí parťák. Druhá otázka k tématu nevznikne a parťák dostane čekající kartu; s novou informací ji nahradí. „Jiné“ jedno rozhodnutí není, takové otázky stojí samostatně (#1181).
_Kód_: `DecisionTopic`, `topic_kind`, `QuestionContent::decisionTopic()`, `OneCardPerTopic`
_Avoid_: kategorie otázky, typ karty

**Obnovení otázky**:
Vrácení přiřazení zavře otázku, kterou Bára položila nad zprávou vrácené místnosti. Pokud ta otázka nahradila starší, kterou řemeslník ještě nerozhodl, Bára tu starší vrátí a řemeslník ji uvidí jako předtím, včetně už odeslané připomínky; v rozhovoru řekne, co udělala. Otázka, která vznikla taky nad vrácenou zprávou, se nevrací (rozhodnutí zakladatele 9. 11. 2026, #794). Stopa „staženo, nahrazeno novější otázkou“ ve dni zůstává.
_Kód_: `RestoreProposal`, `QuestionRestoredNote`
_Avoid_: znovuotevření otázky

**Poptávka ke kontrole**:
Poptávka, kterou Bára založila v tahu, který vzal i zprávu vrácené místnosti. Po vrácení přiřazení zůstane u zákazníka, u kterého vznikla. Řemeslník dostane oznámení „tahle poptávka vznikla ze zprávy jiného člověka, zkontroluj“ a Bára na ni u zákazníka nenaváže, dokud ho řemeslník nevezme na vědomí (rozhodnutí zakladatele 14. 11. 2026, #738).
_Kód_: `ReturnedEnquiries`, `JobsUnderReview`
_Avoid_: pozastavená poptávka, skrytá poptávka

**Odložený příkaz**:
To, co se provede, až řemeslník schválení odsouhlasí (třeba odeslání odpovědi zákazníkovi). Provede ho kód, ne parťák; za koho (parťák, řemeslník, nebo uživatel, který souhlasil) a do čích dat, určí příkaz sám. Příkaz, který mění peníze nebo nejde vrátit, vyžaduje podpis zařízení. Výjimka: když ho po povolení oblasti peníze provede parťák sám, podpis nahradí povolení, ale jen u příkazů, které to výslovně dovolují (třeba vystavení faktury); sleva a dobropis podpis vyžadují vždy.
_Kód_: DeferredCommand
_Avoid_: akce, úkol

**Navazující krok návrhu**:
Co se stane s návrhem, na který nikdo neodpověděl: otázka se po dvou hodinách jednou připomene, schválení po 24 hodinách nabídne zrušení. Nikdy nerozhodne za řemeslníka; mlčení není souhlas.
_Kód_: FollowUp
_Avoid_: krok (bez přívlastku je to záznam deníku), upomínka, připomínka (ta je pro řemeslníka samotného)

**Exekutor návrhů**:
Kód, který rozhodnutý návrh vyřídí: provede odložený příkaz, zapíše krok do deníku a do místnosti nebo rozhovoru vloží, jak návrh dopadl (schváleno, zamítnuto, odpovězeno, staženo, nebo neprovedeno, když schválený příkaz neprošel). Řetěz provede po jednom kroku příkazu a každý provedený krok příkazu zapíše do deníku zvlášť, takže je vidět, co z řetězu platí, i když pozdější krok neprošel.
_Kód_: ProposalExecutor
_Avoid_: agent, worker

**Krok příkazu**:
Jeden odložený příkaz z řetězu, který řemeslník schvaluje najednou s dalším (třeba nejdřív nabídnout jednomu zákazníkovi jiný čas, pak potvrdit druhému). Kroky příkazu se provedou po jednom v daném pořadí; na prvním, který neprojde, řetěz skončí a dřívější platí. Krokem smí být jen příkaz, který se k tomu sám hlásí. Krok příkazu není krok deníku, ale každý provedený krok příkazu v deníku krok má.
_Kód_: `ChainCommand`, `StepwiseCommand::steps()`, `ChainableCommand`, `RecordCommandStep`, `proposal.command_step_executed`
_Avoid_: krok (bez přívlastku je to záznam deníku), dílčí akce

**Krok**:
Jedna věc, kterou parťák udělal, navrhl nebo zahodil, s časem, původem a s tím, jestli jde ještě vrátit.
_Kód_: AssistantStep
_Avoid_: akce, log, aktivita, krok tahu

**Deník**:
Všechny kroky parťáka pro jednu firmu, od nejnovějšího.
_Kód_: StepLog
_Avoid_: historie, log, audit

**Rozhovor**:
Konverzace řemeslníka s jeho parťákem. Je hlavním místem aplikace.
_Kód_: Conversation
_Avoid_: chat, vlákno, thread

**Záznam rozhovoru**:
Jedna položka rozhovoru řemeslníka s parťákem: zpráva řemeslníka, odpověď parťáka, blok, místo, kde se v rozhovoru objevil návrh či krok, výsledek karty z tahu nad místností u toho, kdo ji vyřídil, nebo úkon v aplikaci. Každý člen firmy má vlastní rozhovor; zákazník do něj nikdy nepíše. Rozhovor se čte po dnech firmy.
_Kód_: ConversationEntry
_Avoid_: zpráva (ta je v místnosti), message, post

**Úkon v aplikaci**:
Co řemeslník udělal sám přímo v aplikaci, mimo kartu a mimo rozhovor. Systém ho zapíše do jeho rozhovoru, aby o něm Bára v dalším tahu věděla; není to jeho zpráva, nic nespouští a aplikace ho v rozhovoru neukazuje. Krok Báry, příkaz schválené karty, registrace ani ukázková data úkon v aplikaci nejsou.
_Kód_: `app_action`, AppActionKind, TellsConversation
_Avoid_: akce, krok (ten je Bářin), událost

**Přemýšlení**:
Co parťák napsal před voláním nástroje, šedý řádek nad jeho odpovědí, a jak dlouho přemýšlel. Tah bez nástroje přemýšlení nemá; tah, který sečetl peníze, ho řemeslníkovi nedoručí, protože by v něm mohla být neověřená částka. Rozhoduje, že po textu následovalo volání nástroje, ne co text říká.
_Kód_: EntryThinking, `thinking_delta`
_Avoid_: reasoning, úvaha

**Věc**:
Co udělal parťák: každý záznam rozhovoru, který nenapsal řemeslník sám (odpověď parťáka, návrh, krok). Zprávy řemeslníka se nepočítají, stejně jako výsledek karty, kterou vyřídil sám.
_Kód_: Things
_Avoid_: akce, událost

**Složený den**:
Den rozhovoru složený do jednoho řádku: den v týdnu a počet věcí („středa · 9 věcí“). Nad dneškem se tak složí poslední den, kdy něco bylo.
_Kód_: FoldedDay
_Avoid_: souhrn dne

**Minule**:
Poslední záznam, který řemeslník ve svém rozhovoru skutečně viděl na obrazovce, a kdy to bylo. Od něj parťák po otevření aplikace jednou větou řekne, co se změnilo od minula; když řemeslník aplikaci jen otevře a hned zavře, příště ho upozorní znovu.
_Kód_: ConversationRead
_Avoid_: přečteno, last seen

**Shrnutí rozhovoru**:
Poznámky, které si parťák píše ze starší části rozhovoru, aby po půl dni nezapomněl, o čem s řemeslníkem mluvil. Vzniká na pozadí, když se v rozhovoru nasbírá dost nových záznamů; záznamy rozhovoru zůstávají beze změny a na ně i na karty se odkazuje; čísla, ceny, časy a sliby neopisuje. Sám není věc ani záznam rozhovoru.
_Kód_: ConversationSummary
_Avoid_: kompakce, souhrn

**Věta o změnách**:
Jedna věta, kterou parťák řekne po otevření aplikace o tom, co se v rozhovoru stalo od Minule: jmenuje lidi a věci („Mezitím ti Horáková potvrdila středu a Novák zaplatil.“). Parťák ji skládá předem; dokud pro aktuální změny není hotová, řekne větu z počtů. Sama není věc.
_Kód_: ChangeSentence
_Avoid_: souhrn, notifikace

**Místnost**:
Veškerá komunikace s jedním člověkem (typicky zákazníkem, ale bez ohledu na roli) napříč zakázkami a kanály, kde píše on, parťák i řemeslník osobně. Když za zákazníka píše kontaktní osoba zakázek jediného zákazníka, zpráva je v místnosti zákazníka a autorem je ona. Tam patří i odpověď, kterou jí parťák pošle: odejde jí, a opřít se smí jen o to, co psala ona a co řekl řemeslník. Kontaktní osoba zakázek víc zákazníků, nebo ta, která je sama zákazník, píše do vlastní místnosti: za koho píše, kód neurčí. Do vlastní píše i kontaktní osoba v režimu „mluvím jen já“, aby pro ni platil. Z portálu píše kontaktní osoba vždy do vlastní místnosti, aby tah nad jejím dotazem neměl rozsah celého zákazníka (ADR 0047). Zpráva ze skrytého nebo neplatného čísla jde do místnosti bez člověka: jedné na rozhovor (třeba hovor), jinak vlastní, aby se neztratila a nesmíchala se zprávami jiných neznámých lidí. Parťák se v ní přirozeně zeptá, s kým mluví, když má kudy odepsat (dnes žádný kanál místnosti bez člověka nedoručí, #244); když ze zpráv jde poznat, kdo píše, navrhne řemeslníkovi přiřazení a sám nikdy nepřiřadí (rozhodnutí zakladatele „Zeptá se, pak navrhne“, #478). Řemeslník ji může přiřadit člověku; zprávy přejdou do jeho místnosti v pořadí času a ID. Další zprávy stejného rozhovoru patří do téže místnosti člověka. Řemeslník může přiřazení vrátit: zprávy se vrátí do původní místnosti a další zprávy rozhovoru zase míří tam. Co už odešlo přiřazenému člověku, u něj zůstane a řemeslník to uvidí; zařazené odpovědi na vrácené zprávy se zastaví a neodejdou, parťák pak odpoví znovu v původní místnosti.
_Kód_: Room
_Avoid_: vlákno, chat, thread, konverzace

**Pravidlo**:
Jméno dohody v kódu: uložená dohoda jako neměnná verze věty s původem, rozsahem a potvrzením řemeslníka; změna je nová verze, stará se ukončí. V aplikaci a textech pro uživatele se mu říká dohoda. Pravidlo samo nic nespouští: kdy se ozvat, rozhoduje parťák v myslícím tahu. Katalog pravidel chování (signál → podmínka → akce) není.
_Kód_: Rule, RuleVersion
_Avoid_: pravidlo v UI (tam je to dohoda), spouštěč, automatizace, katalog pravidel, nastavení

**Dohoda**:
Věta řemeslníka, kterou se parťák řídí („nabídky urguj po pěti dnech“, „tchánovi nikdy nepřipomínej“), vždy s původem a rozsahem a potvrzená řemeslníkem; konkrétnější rozsah vyhrává. Sedm druhů vynucuje kód (nikdy nezahajuj zprávu, samostatnost pro oblast a rozsah, komunikace: má parťák o úkonu dát vědět, okno zahajovaných zpráv, připomínky termínů o víkendu, který okno zakazuje, čas porad, odpovědi zákazníkům: rovnou, nebo je řemeslník chce napřed vidět na kartě), ostatní jsou volné věty, které parťák následuje, když přemýšlí. V aplikaci a textech pro uživatele se říká „dohoda“, v kódu zůstává `Rule`. Jak dohody vznikají a kdy se samy vypnou, stanoví ADR 0044. Systém dohod je zároveň systém oprávnění: co parťák dělá sám, je dohoda s rozsahem, kterou čte brána; produkt dodává jen výchozí dohody nové firmy, uživatel je vidí a přes parťáka zakáže nebo změní. Zásada a cíl je, že skrytý výchozí stav v kódu není; dohodou zatím nejsou nabídka volných časů zákazníkovi bez karty (#1789), výchozí čas porad a samostatnost úkonů s podpisem (TODO(#58)). Co je rozhodnuté jako „vždy s potvrzením“ (sleva, změna vlastních dohod a přístupů, ceník a mazání kartou s podpisem), a pevné hranice dohoda nemění (ADR 0044, dodatek 5. 12. 2026). Cílový stav podle ADR 0051: každá dohoda odpovídá na jednu ze tří otázek, tedy jestli se tím má parťák vůbec zabývat (činnost), jestli to smí provést sám (samostatnost) a jestli má kvůli tomu řemeslníka vyrušit (komunikace). Jedna věta řemeslníka smí jednou kartou a jedním potvrzením uložit víc dohod (složená karta); každou z nich jde později změnit nebo zrušit zvlášť. Vlastní dohodu „sama nepiš“ řemeslník svým pokynem neruší: parťák se kartou zeptá, jestli má odejít jen tahle jedna zpráva, a dohoda platí dál (#2537). Dohody čte jedno místo, které k popisu úkonu vrátí rozhodnutí; zavádí se po etapách (epik #2533) a do té doby platí popis výše.
_Kód_: Rule (`rules`, `rule_versions`); Authorization (jedno místo rozhodnutí nad dohodami: zeptá se modulů druhů, `Judge`, a složí, co řekly), Act (popis úkonu), Decision (provedení, informování, důvody); čas odeslání zprávy zákazníkovi počítá SendTime
_Avoid_: pravidlo (jen v kódu), nastavení, automatizace, pevná hranice

**Scénář**:
Co parťák smí zákazníkovi sám říct a udělat: potvrzené položky ceníku, volné časy z kalendáře a šablony potvrzení a urgencí. Odpověď, která říká jen volné časy z kalendáře, odejde hned, bez karty a bez oznámení řemeslníkovi; cena, sleva a sliby mimo kalendář jdou dál na kartu (#1789). Otázky na práci ve scénáři nejsou: doptat se smí na cokoli, otázka není tvrzení (#1197). Cokoli jiného mimo scénář předá řemeslníkovi.
_Kód_: Script
_Avoid_: mantinely, prompt, playbook

**Rozsah**:
Na koho dohoda nebo samostatnost platí: celá firma, role, skupina, jeden člověk, nebo jedna zakázka. Když se dvě střetnou, platí to konkrétnější. Kde konkrétnější není žádná (jedna má užší rozsah, druhá užší oblast), parťák se zeptá, na kartě řekne obě dohody, a dokud řemeslník střet u toho zákazníka nevyřeší, ptá se dál (#2537). Zpráva vlastními slovy bez záznamu se může týkat kterékoli otevřené zakázky zákazníka, proto se u ní parťák kvůli dohodě na jedné z nich jednou kartou zeptá (#2537). Kříží-li se nová dohoda s jinou, kterou řemeslník řekl, parťák to řekne už na její kartě a zeptá se, jestli v tom má jednat sám, nebo se ptát dál. Odpověď platí jen pro střet těch dvou dohod (#2470). Stejně se zeptá, když širší zákaz přijde na užší povolení, které řemeslník na témž rozsahu řekl dřív (#2548).
_Kód_: Scope
_Avoid_: filtr, cílení

**Skupina**:
Lidé s pevně danou vlastností, kterou parťák pozná sám a řemeslník ji neudržuje: stálý zákazník (aspoň dvě zaplacené zakázky), nebo nový zákazník.
_Kód_: PersonGroup
_Avoid_: štítek, tag, segment, kategorie

**Šablona**:
Výchozí dohoda pro obor (např. podlahář), kterou řemeslník dostane při seznámení a může ji změnit nebo vypnout. Výchozí šablony oboru jsou seznam toho, co parťák hlídá, ne pravidla chování v kódu ani v datech: nic samy nespouštějí.
_Kód_: RuleTemplate
_Avoid_: preset, automatizace, spouštěč

**Samostatnost**:
Kolik smí parťák sám v jedné oblasti (termíny, peníze, částka, splatnost a položky vystavené faktury, zprávy) nebo ve všech na jedné ze dvou úrovní: zeptá se (`ask`), nebo jedná sama (`act`; ADR 0051). O tom, jestli se řemeslník o úkonu dozví, samostatnost nerozhoduje: to říká dohoda o komunikaci (Komunikace); bez ní mu to parťák řekne. Je to dohoda vynuceného druhu `autonomy` s rozsahem (firma, role, skupina, člověk, zakázka), takže u jednoho člověka nebo na jedné zakázce může platit jinak než ve firmě; konkrétnější rozsah vyhrává, zakázka i před člověkem. „Zeptej se“ na zakázce drží i úkon, který se jí jen týkat může; „jednej sama“ na zakázce pustí jen úkon, jehož zakázku řekl záznam nebo řemeslník, ne model (#2537). Bez dohody se parťák zeptá. Nová firma dostane od prvního dne výchozí dohodu „ve věcech o termínech jednej sama“ pro celou firmu: každé podržení, které parťák udělá v rozhovoru se zákazníkem, je rovnou domluvené (ve výloze, SMS i e-mailu), ať čas vybral zákazník z volných časů, nebo ho parťák zvolil k neurčitému přání, i u práce a vícedenního termínu, a řemeslník dostane oznámení. Tatáž dohoda pouští i každou šablonu o termínu, kterou parťák píše z myšlení (připomenutí, omluva, potvrzení); se „zeptej se“ z ní vznikne karta (#56). Potvrzení, že parťák zprávu od zákazníka předal, má vlastní oblast (`message_receipts`) uvnitř zpráv a stejnou výchozí dohodu; co řemeslník řekne o zprávách, platí i pro něj, dokud pro potvrzení neřekne něco užšího. Dohody se netýkají potvrzení přijetí v úsporném režimu a nad tvrdým stropem útraty, které zákazník dostane místo odpovědi. Stejně dostane výchozí dohodu „ve věcech o částce, splatnosti a položkách vystavené faktury jednej sama“ ve vlastní úzké oblasti, ne v penězích: na dotaz zákazníka mu parťák rovnou řekne částku, splatnost a položky jeho vystavené faktury (celou větu s nimi dosadí kód z dokladu) a řemeslník dostane oznámení. Připomínání odeslaných nabídek má vlastní oblast uvnitř peněz a stejnou výchozí dohodu: připomenutí nabídky bez reakce parťák pošle sám a dá vědět, se „zeptej se“ z něj vznikne karta. Co řemeslník řekne o penězích, zákaz i „zeptej se“, platí i pro ně, dokud pro nabídky neřekne něco užšího; na témž rozsahu platí jeho poslední slovo (#56). Peníze výchozí dohodu nemají; povolení peněz (i „ve všem“) platí jen podepsané zařízením řemeslníka. Dohoda „zeptej se“ v kterékoli oblasti platí i pro zprávu o ní, kterou parťák píše zákazníkovi vlastními slovy (u peněz to říká i její věta), a když skončí, rozhoduje o takové zprávě dohoda o zprávách; povolení peněz zprávu o penězích nepouští. O zprávě vlastními slovy tak rozhoduje nejkonkrétnější dohoda, která se jejího tématu týká: užší oblast má přednost před širší, do které patří („u peněz se ptej“ a potom „nabídky připomínej sama“ pustí i připomenutí nabídky vlastními slovy). Dohoda o zprávách a dohoda o tématu mimo ně (termíny, peníze, nabídky) se kříží, konkrétnější z nich není žádná, a platí přísnější; hlas má i dohoda „ve všem“. „Na zprávy se ptej“ proto drží i zprávu o termínu a „ve všem se ptej“ i zprávu o penězích, ač platí „zprávy piš sama“. Bez dohody o zprávách se parťák zeptá na každou zprávu vlastními slovy, ať o jejím tématu platí cokoli; výjimkou je potvrzení přijetí, které je částí zpráv a má vlastní dohodu. Šablonu řídí dohoda o její oblasti stejně, v rozhovoru i u Hlídače. Povolené vystavení faktury zahrnuje i její odeslání: dohoda „na zprávy se mě nejdřív zeptej“ ho nedrží, „nikdy mu sama nepiš“ ano. Výchozí dohody jsou vidět v Šuplíku a mění se jako každá jiná. Změna samostatnosti jde vždy kartou; o vyšší úroveň si parťák řekne s důkazem: když řemeslník v oblasti schválil aspoň pět návrhů za sebou a žádný mezi nimi nezamítl, má to parťák v poradě jako postřeh a může mu nabídnout dohodu kartou dohody, která řekne, o kolik schválení se opírá (u peněz ji řemeslník podepíše zařízením). Zamítnutou nabídku měsíc neopakuje. U zákazníka „mluvím jen já“ se parťák zeptá vždy. Do oblasti patří úkon podle svého typu, ne podle argumentů modelu; úkon, jehož typ oblast nedeklaruje, povolení oblasti nedostane a rozhodne o něm jeho třída rizika jako bez povolení. Oblasti úkonů a oblasti šablon zpráv jsou jeden seznam.
_Kód_: AutonomyKind (druh dohody), AutonomyJudge (co dohoda říká o úkonu), TypeAuthorization (povolení oblastí pro bránu z rozhodnutí dohod), AutonomyRules (přehled pro model a Šuplík, povolení z karty), DefaultAgreements (výchozí dohody nové firmy), ApprovalStreaks (návrhy schválené za sebou v oblasti), ApprovalProof (ověření důkazu nabídky), ActionArea (oblast, kterou typ úkonu deklaruje značkou), ActionAreas (registr)
_Avoid_: oprávnění, režim

**Komunikace**:
Jestli má parťák řemeslníka kvůli úkonu vyrušit: dá vědět (`alert`, oznámení a push; tak je to i bez dohody), neruší (`quiet`, je to vidět v aplikaci), nebo nedává vědět (`log`, zůstane jen záznam v deníku). Je to dohoda vynuceného druhu `notify` o jedné oblasti nebo o všem, s rozsahem jako samostatnost, a vybírá se stejně: konkrétnější rozsah, užší oblast; kde se oblasti kříží, platí hlasitější. Samostatnost a komunikace jsou nezávislé: „jednej sama“ neznamená „neříkej mi to“. Dohoda smí platit jen pro zprávy zákazníkům, které parťák zahajuje sám (zúžení `initiated_only`); tak se převedla dřívější úroveň „sama a nic neřekne“ a úkonů z brány (podržení termínu) se netýká. Zatím se podle ní řídí jen oznámení po úkonu, který parťák provedl sám (z brány, šablonou i vlastním textem); karty, souhrny a push přijdou později (epik #2533). Oznámení o tom, co udělal zákazník (zrušil, přesunul nebo potvrdil termín, odvolal žádost), dohoda neřídí: není to úkon parťáka a přijde do etapy 4 (#2539). Platí pro téhož člověka jako samostatnost: u zákazníka „mluvím jen já“ a u člověka mimo firmu se řemeslník o úkonu dozví jako bez dohody. Čekající rozhodnutí dohoda o komunikaci nikdy nezruší a deník se píše vždy.
_Kód_: NotifyKind (druh dohody), NotifyJudge (co dohoda říká o úkonu), GrantTarget (pro koho platí, společně se samostatností), Inform (hodnoty), NoticeAgreement (oznámení o úkonu z brány), OwnTextAgreement::notifies() (oznámení o zprávě, kterou parťák zahájil)
_Avoid_: notifikace, upozornění

**Činnost**:
Věc, kterou parťák dělá sám od sebe a kterou řemeslník umí pojmenovat a chtít změnit: měsíční balík pro účetní, týdenní shrnutí, porada, hlídání faktur po splatnosti. Není to nástroj; jedna činnost jich může používat víc. Volitelná činnost jde dohodou vypnout a bez dohody je vypnutá; nová firma dostane výchozí dohodu „zapnuto“. Vypnutou činnost parťák nedělá vůbec: nic nechystá, nevolá model, nevznikne karta ani oznámení. Jednou ji provede jen pokyn řemeslníka, který jmenuje právě tu činnost („připrav mi balík za listopad“), a dohoda zůstává; otázka, ke které by se činnost jen hodila, ji nespustí. Systémovou činnost dohoda nevypíná: tu, jejíž vypnutí by ztratilo data nebo porušilo slib zákazníkovi, lhůtu, bezpečnost, právo nebo smlouvu s námi (ADR 0051; zavádí epik #2533).
_Kód_: OptionalActivity (modul v registru OptionalActivities), ActivityKind (druh dohody `activity`), Activities (kterou má firma zapnutou; ptá se jen ten, kdo činnost spouští sám od sebe), první je MonthlyPackActivity; ScheduledActivity (modul činnosti, která běží v pravidelný čas, i té, kterou vypnout nejde), ActivityPlan (její příští běh u firmy)
_Avoid_: nástroj, funkce, automatizace, cron, úloha

**Komunikace**:
Jestli má parťák kvůli věci řemeslníka vyrušit; samostatná dohoda, nezávislá na samostatnosti. Tři hodnoty: upozorní (`alert`: karta nebo oznámení a push), potichu (`quiet`: je vidět v aplikaci, bez push a bez věty v rozhovoru), jen deník (`log`). Bez dohody upozorní. Čekající rozhodnutí dohoda o komunikaci nezruší, jen ztiší: karta, bez které se úkon neprovede, vznikne vždy. Přes „neruš“ zabzučí jen bezpečnost účtu, nepovedený schválený úkon po vyčerpání pokusů nebo s hrozící lhůtou, zákazník, kterému lhůta vyprší dřív, než by se řemeslník jinak dozvěděl, a poslední den lhůty ze smlouvy s námi (ADR 0051; zavádí epik #2533).
_Kód_: druh dohody `notify`, `inform` v rozhodnutí (Decision)
_Avoid_: informování, notifikace, nastavení oznámení, ztlumení, nerušit (jako režim telefonu)

**Pevná hranice**:
Omezení parťáka, které žádná dohoda ani samostatnost nepřebije a které řemeslník nemůže vypnout; chrání zákazníka (např. vždy řekne, že je AI, zeď 22–06 pro zprávy, které parťák odesílá sám, i když je místo řemeslníka pustila dohoda; řemeslníkovo výslovné „hned“ a odpověď zákazníkovi, který začal, zeď nedrží). Co parťák dělá sám a na co se ptá, určuje třída rizika a samostatnost, ne pevná hranice.
_Kód_: HardLimit
_Avoid_: pravidlo, dohoda

**Paměť**:
Fakt, který parťák ví, s původem: o člověku („zvonit dvakrát, mají psa“), o zakázce („klíče pod rohožkou“), o řemeslníkovi („kolínko = přechodová lišta“, „mezi 12 a 13 má klid“), nebo bez vazby. Parťák si ji smí zapsat sám a jde ji zapomenout. Drobnost, které si všiml sám a nikdo mu ji neřekl, si zapíše s původem „všimla jsem si“, v rozhovoru i v myšlení. Neříká parťákovi, co dělat, a co mění jednání se zákazníkem, sám nezapíše: to je dohoda. Co si má parťák podle zákazníka pamatovat, je poznámka od zákazníka: návrh paměti, ne paměť. Řemeslník dostane otázku se slovy zákazníka a paměť vznikne, jen když zvolí „Zapamatovat“; „Zahodit“ ji zahodí. Když řemeslník nechá paměť z poznámky od zákazníka zapomenout, zmizí slova zákazníka i z otázky, ze které paměť vznikla. Co si parťák smí vybavit, určuje posluchač paměti, tedy ten, před kým mluví: člen firmy slyší paměť firmy a z paměti o řemeslníkovi jen tu o sobě (vlastník ani kolega ne); zákazník jen fakta o sobě a svých zakázkách, která řemeslník řekl nebo potvrdil; co parťák zapomněl, neslyší nikdo. Paměť o penězích (kdo kolik dluží nebo zaplatil, kolik co stálo; označí ji parťák, když si ji zapisuje nebo když předává poznámku od zákazníka) slyší a vidí jen vlastník, člen ani zákazník nikdy.
_Kód_: Memory, MemoryAudience (posluchač paměti), Recollection (co se parťákovi vybavilo)
_Avoid_: poznámka (kromě poznámky od zákazníka, která je návrh paměti), co si pamatuju, naučené (platí pro název pojmu; nadpis „Co si pamatuju“ u člověka v šuplíku je Bára v první osobě, rozhodnutí zakladatele 4. 11. 2026)

**Co se naučila za týden**:
Záznam v rozhovoru člena firmy po konci týdne firmy: paměti, které si parťák za týden zapamatoval a člen je smí vidět (jako ve výpisu paměti), každá svou větou, s tím, o kom je, odkud to parťák ví a kdy, a vedle nich dohody, které ten týden vznikly z návrhu parťáka a řemeslník je potvrdil (každá svou větou, pro koho platí a od kdy; vše na jednom místě, zakladatel 18. 11. 2026). Skládá ho kód bez modelu a jen když něco přibylo; co parťák mezitím zapomněl nebo co řemeslník vypnul či nahradil, v něm není ani zpětně. Zákazník ho nedostane nikdy. Vrátit paměť znamená nechat ji zapomenout, vrátit dohodu ji vypnout v Dohodách. Není to shrnutí rozhovoru.
_Kód_: LearnedWeek (druh záznamu i bloku `learned_week`)
_Avoid_: týdenní report, shrnutí (bez přívlastku)

**Postřeh**:
Jeden řádek ve složce firmy, místnosti nebo zakázky, který říká, co se stalo, ne co z toho plyne (třeba „nabídka schválena beze změny“ nebo „řemeslník odpověděl na otázku zákazníka“), s odkazem na záznam, o který se opírá. Z postřehů si parťák všimne, co se opakuje, a nabídne, že si to zapamatuje (rozhodnutí o učení jsou v ADR 0044). Opakování pozná model, ne kód. Text od zákazníka je v postřehu jen data. Není to paměť ani dohoda: je to to, z čeho parťák paměť nebo dohodu navrhne.
_Kód_: ObservationSource (zdroj postřehů), Observations (registr), část `observations` složky
_Avoid_: signál, vzor, statistika, událost

**Diktát**:
Hlasový nebo textový vstup řemeslníka, ze kterého vznikne blok (faktura, nabídka, výměra…) nebo zpráva zákazníkovi. Co řemeslník napíše zákazníkovi sám, diktát není.
_Kód_: Dictation
_Avoid_: prompt, intent, chat, příkaz

**Přístup**:
Souhlas řemeslníka, aby parťák používal něco jeho: kalendář, přesměrované hovory, kontakty, schránku, banku, polohu, nebo galerii. Dává se a odebírá každý zvlášť.
_Kód_: AccessGrant
_Avoid_: oprávnění, integrace, napojení

## Tah parťáka

**Tah**:
Jedna reakce parťáka: na zprávu zákazníka, diktát, otázku řemeslníka nebo podněty k zamyšlení.
_Kód_: AssistantTurn
_Avoid_: běh, run, konverzace

**Navazující tah**:
Tah pro zákazníka, který nezačal jeho zprávou, ale tím, že mu má Bára něco předat: slova řemeslníka, kterými v rozhovoru zavřel předání, nebo jeho odpověď na kartě s otázkou položenou kvůli zákazníkovi, rychlým tlačítkem i vlastními slovy. Vstupem jsou ta slova, u odpovědi na kartu s otázkou, na kterou odpověděl, v historii jsou poslední zprávy místnosti včetně toho, co zákazník dostal po své poslední zprávě; kurzor vstupů se neposouvá. Ke zprávě kontaktní osoby nevznikne, ani když vedle ní psal i zákazník: slova řemeslníka jim Bára napíše z rozhovoru s ním. Když odpověď na kartě něco provede (třeba přesun podržení na jiný čas), navazující tah vznikne až po úspěšném provedení; když se to nepovede, nevznikne. Jedna odpověď řemeslníka má k zákazníkovi jednoho odesílatele: když provedení samo založí kartu se zprávou zákazníkovi (po slevě ťuknutím karta „Poslat nabídku?“), je odesílatelem ta karta a navazující tah nevznikne. Dokud se odpověď předává nebo z ní čeká zpráva na řemeslníka, ať ji založil navazující tah, nebo provedení, jiná vlastní zpráva Báry témuž zákazníkovi neodejde a tah zákazníka ví, že odpověď čeká na odeslání. Když odpověď neprojde kontrolou ani podruhé, čeká na jeho ano na kartě se zněním a s tím, čím si Bára není jistá; nové předání nevznikne.
Tah pro řemeslníka po rozhodnutí o kartě navazujícím tahem není: rozhodnutí je jeho zpráva v rozhovoru a Bára na ni reaguje běžným tahem.
_Kód_: CustomerFollowUp
_Avoid_: vrácený tah, znovuotevřený tah

**Krok tahu**:
Jedna vnitřní událost tahu: odpověď modelu, rozhodnutí brány nástrojů, volání nástroje, jeho výsledek, návrh. Není to krok deníku.
_Kód_: AssistantTurnStep
_Avoid_: krok (bez přívlastku je to záznam deníku)

**Paměť nástrojů**:
Co parťákovi vrátily nástroje v posledních tazích téhož rozhovoru: vstup volání a doslovný výsledek, i chyba, která nese data. V dalším tahu je má před sebou jako data pod historií, s časem, ke kterému platily, takže na ně může navázat („ten čtvrteční zruš“) bez nového čtení. Přehrává se jen ve stejném režimu nad stejným rozhovorem a se stejným zákazníkem; co se nevejde do stropu, nahradí značka, že výsledek už nemá. Kolik tahů a jak staré výsledky, říká režim (u řemeslníka posledních 6 zpráv, nejvýš 3 dny; se zákazníkem poslední 4 zprávy, nejvýš 3 dny, s menším stropem; u hledání v šuplíku poslední 4 hledání téhož člověka, nejvýš 4 hodiny, a s nimi dřívější otázky a věty odpovědí, aby doplňující otázka v liště navázala, #1718). V rozhovoru se zákazníkem jde paměť za místností: po přiřazení místnosti nebo sloučení lidí ji výsledný rozhovor má celou, vrácená místnost si ji odnese zpátky a v rozhovoru, do kterého vede místnost, odkud se přiřazení vrátilo, se nepřehraje nic z doby před vrácením, ani po pozdějším sloučení. Nástroj může výsledek označit jako nepřehrávaný (součty peněz, karta ke schválení): zůstane jen vstup s vlastní značkou (u čekající karty i její id, adresa bez textu karty), že stav se mohl změnit, zjišťuje se čtením a zápis se neopakuje (jiná než značka u výsledku, který se nevešel: ta radí přečíst znovu). Každý výsledek nese, čeho se týká a v jaké verzi (poslední událost samotného záznamu v logu); když se záznam od té doby změnil jinou cestou (úprava na kartě, nahrazená karta, přijetí v portálu), dostane výsledek značku dřívějšího stavu, že co platí teď, se zjistí čtením (plný výsledek pod ní celý, u nepřehrávaného stojí před jeho značkou). Technické a oznamovací události (PDF, otevření v portálu, připomínka karty) za změnu nejsou. Změnou je i událost jiného záznamu, jejíž typ říká, že mění i tenhle (platba, storno a dobropis u faktury, oprava u paměti, koncept a doklad u zakázky); u dohody se hlídá dohoda sama, ne její verze. Čtení jednoho záznamu hlídá i záznamy, jejichž adresu ve výsledku nese (zákazník, kontakty, dohody, termíny). Nehlídá se záznam, který ve výpisu nově přibyl (#1717). „Zapomeň“ a výmaz údajů zákazníka smažou paměť nástrojů celé firmy. Pravdu drží dál kód při zápisu: id z paměti je adresa, kterou nástroj ověří. Částku v odpovědi řemeslníkovi smí doložit jen výsledek, který tah v paměti měl celý, nese verzi záznamu a ten se od té doby nezměnil (zakladatel 24. 12. 2026); výsledek se značkou dřívějšího stavu nebo bez verze ji nedoloží, a volání nástroje, jehož znění napsala Bára sama (otázka řemeslníkovi, vlastní zpráva zákazníkovi, Zápisník, text dokumentu a předávacího protokolu, zápis paměti, zápis poptávky), také ne, v tomto tahu ani později. Není to paměť (fakt s původem) ani krok tahu (jen odkazy).
_Kód_: ToolMemory, ToolMemoryPolicy, RemembersToolResults, tabulka `assistant_tool_records`
_Avoid_: historie nástrojů, cache výsledků, paměť (bez přívlastku)

**Režim**:
V jakém kanálu a za koho tah běží: rozhovor s řemeslníkem, zákazník (výloha, mail, SMS, sdílení), telefon, Hlídač (myslící tah, s podrežimem na pozadí pro poradu a noční konsolidaci paměti), diktát, nebo hledání v šuplíku (otázka z lišty v Šuplíku, jen čtení a odpověď tamtéž). Určuje, co parťák smí a kolik smí stát, ne jeho povahu.
_Kód_: AssistantMode
_Avoid_: kanál (to je cesta zprávy), samostatnost

**Útrata firmy**:
Kolik firma za den firmy utratila za volání modelu, rozdělené po režimech tahu; volání, které samo není tahem (karanténa, souhrn, i volání stranou uvnitř tahu, např. kontrola tvrzení), jde pod svůj účel a čtení nahlas pod řeč. Stropy sčítají všechny režimy dohromady. Drží jen čísla a id volání dopsaných z fronty a výkazů řeči, žádný obsah ani odkaz na člověka, takže přežije retenci záznamů volání i výmaz člověka. Volání mimo ceník je v ní odhadem cenou Sonnetu (řeč cenou nejdražšího hlasu v ceníku), přerušené volání tím, co se stihlo vyúčtovat, a řeč bez ohlášených zvukových tokenů odhadem z délky zvuku.
_Kód_: CompanySpendDay
_Avoid_: náklady na tarif, cena volání (ta patří jednomu záznamu)

**Strop útraty**:
Kolik smí firma za kalendářní měsíc ve svém pásmu utratit za model: měkký strop 100 Kč, tvrdý 300 Kč. Počítá se z útraty firmy po dnech, každý den převedený denním kurzem ČNB; dnešek je předběžný, dokud ČNB nevyhlásí lístek. Od měkkého stropu kód šetří: živost diktátu, věta o změnách z tahu a shrnutí rozhovoru model nevolají a zbude finální průchod, věta z počtů a záznamy. Od tvrdého je firma v úsporném režimu. Při měkkém stropu, při 80 % tvrdého a při tvrdém stropu to Bára firmě oznámí jednou větou do rozhovoru každého aktivního člena, s procentem měsíčního objemu (tvrdého stropu), ne částkou; nejvýš jednou za měsíc a hranici a jen nejvyšší dosaženou hranici. Firma v úsporném režimu z jiného důvodu než útraty oznámení nedostane. Při tvrdém stropu dostane alarm provozovatel.
_Kód_: SpendingCap, MonthlySpend, `ai.spending_caps`, Degradations, SpendThreshold (hranice útraty), SpendWatch
_Avoid_: limit tarifu (to jsou minuty hovorů)

**Strop útraty tahu**:
Kolik smí stát jeden tah parťáka za volání modelu tahu, podle režimu. Hlídá se před každým dalším voláním modelu tahu; po vyčerpání tah skončí zálohou jako na pojistce kol (`TurnRounds`): řemeslník dostane předání, zákazník šablonu předání. Model ho nezná. Volání stranou uvnitř tahu (kontrola tvrzení, volání z nástrojů) do něj zatím nepatří, jdou jen do útraty firmy. Není to strop útraty firmy ani nabídka zákazníkovi.
_Kód_: TurnBudget, `assistant.turn_budget`, FallbackReason `turn_budget`
_Avoid_: rozpočet (to je nabídka), pojistka kol (to je počet odpovědí modelu v tahu)

**Nástroj**:
Čtecí dotaz nebo doménová akce, kterou parťák smí v tahu zavolat.
_Kód_: Tool
_Avoid_: funkce, plugin, MCP

**Nástroj na odpověď**:
Nástroj, kterým režim odpovídá, v rozhovoru se zákazníkem odpověď zákazníkovi. Provedené volání se nepočítá do rady k počtu volání nástrojů a jeho parametry jsou zároveň schéma vynucené odpovědi.
_Kód_: TurnMode::answerTool, AnswerSchemaTool
_Avoid_: hlavní nástroj, finální nástroj

**Vynucená odpověď**:
Když Bára skončí textem bez nástroje na odpověď a režim text předat nemůže, tah zopakuje totéž volání modelu, ve kterém model nástroje volat nesmí a odpoví podle schématu nástroje na odpověď. Odpověď se provede jako volání toho nástroje. V tahu nejvýš jednou, ani po pádu se neopakuje; co nevyjde, končí zálohou.
_Kód_: TurnFinish::answer, TurnAnswer
_Avoid_: druhý pokus, opakování (to je výtka a nový pokus režimu)

**Brána nástrojů**:
Kontrola každého úkonu, který chce parťák v tahu udělat: úkon se provede, stane se z něj návrh ke schválení, nebo se odmítne.
_Kód_: ToolGate
_Avoid_: brána (bez přívlastku), guard, filtr, moderace

**Třída rizika**:
Co brána udělá s úkonem podle jeho typu, nikdy podle argumentů modelu. Volný úkon (čtení, poznámka) se provede. Úkon s penězi nebo závazkem je na potvrzení, dokud řemeslník parťákovi oblast nepovolí: bez povolení z něj je návrh, s povolením se provede a řemeslník dostane zprávu; povolení dává dohoda o samostatnosti s rozsahem firma, role, skupina, člověk nebo zakázka (Samostatnost). Úkon s podpisem povolí jen dohoda, kterou řemeslník podepsal, a jen vystavení faktury: tu pak parťák z jeho pokynu vystaví a pošle bez dalšího podpisu. Kontakty a zakázky zapíše parťák v rozhovoru s řemeslníkem rovnou. Sleva, změna vlastních dohod a samostatnosti a udělení přístupu parťákovi jsou vždy na potvrzení; přístup parťák vypne rovnou, jen na výslovný pokyn řemeslníka v rozhovoru (zakladatel 20. 12. 2026), s krokem v deníku. Oprava dřívější zprávy a sleva ze slov řemeslníka jsou vždy návrh: i s povolenou oblastí a i v rozhovoru se zákazníkem z nich vznikne karta pro řemeslníka, zákazník je do schválení neuslyší. Dohody, ceník ani data jiného člověka zákazník nezmění, ani přes odkaz, ani přes text zprávy. Podržení termínu v rozhovoru se zákazníkem je žádost, která sama čeká na řemeslníka: bez povolení se provede rovnou a řemeslník ho potvrdí, nebo ne; s povolením je to závazek jako ostatní termíny. Povolení dostane jen úkon, jehož typ oblast deklaruje; každý úkon na povolení oblast deklaruje, nebo výslovně říká, že žádnou nemá (pak jde vždy na kartu). Oblast termínů deklaruje podržení a potvrzení času čekajícího na zákazníka na jeho „ano“, oblast částky a splatnosti vystavené faktury jen tvrzení o faktuře v odpovědi zákazníkovi, oblast peněz jen vystavení faktury, oblast zpráv vlastní text, který parťák zahajuje sám; ruční platba, změna ceníku a mazání jsou bez oblasti a jdou vždy na kartu (ceník a mazání s podpisem), i po povolení peněz nebo „ve všem“. S povolenou oblastí termínů v rozsahu zákazníka (výchozí dohoda nové firmy) parťák podrží čas rovnou jako domluvený, pokud nepřekrývá jiný čekající termín, podržení ani nabídku, a řemeslník dostane zprávu. Na „ano“ zákazníka parťák s povolenou oblastí termínů potvrdí i čas, který vybral sám; čas, který řemeslník sám schválil, potvrdí i bez povolení a po odvolání dohody, protože o něm řemeslník už rozhodl. Potvrzení termínu za řemeslníka, jiný čas, odmítnutí, uvolnění, zrušení ani prodloužení lhůty termínu oblast nemají, povolení nedostanou a jdou na kartu.
_Kód_: RiskClass
_Avoid_: oprávnění, úroveň rizika

**Strop verdiktu**:
Co brána pustila u jednoho volání nástroje: nejpřísnější rozhodnutí třídy rizika, které se ještě provede, zákazník, pro kterého brána rozhodla, a jestli úkon pustila podle povolení oblasti. V rozhovoru se zákazníkem je to vždy zákazník rozhovoru, ne ten, o kterém mluví nástroj. Úkon, který nástroj opravdu udělá, se neprovede, když je přísnější, nebo se týká jiného zákazníka; úkon, který neřekne, kterého zákazníka se týká, povolení nedostane. Nástroj bez stropu neběží: bez rozhodnutí brány smí jen volné úkony. Schválený návrh, šablona zprávy a odpověď po kontrole mají strop daný výslovně.
_Kód_: VerdictCeiling
_Avoid_: limit, oprávnění

**Tvrzení**:
Část odpovědi zákazníkovi, která odkazuje na ověřitelný záznam: položku ceníku, volný čas, termín, fakturu, nabídku, téma ze scénáře, údaj z profilu řemeslníka, předání, diktát řemeslníka (jeho zpráva v rozhovoru, o kterou se opírá zpráva zákazníkovi na jeho pokyn; vždy ke schválení), cenu, termín, dostupnost či slevu ze slov řemeslníka doručených navazujícímu tahu, nebo volnou dohodu řemeslníka, která pro zákazníka platí (cenu a lhůtu podepře jen tu, kterou věta dohody sama obsahuje; slevu, konkrétní termín, dostupnost ani slib nad rámec věty nepodepře). Tvrzení s frází doplní kód do textu; tvrzení bez fráze (téma ze scénáře, údaj z profilu řemeslníka, dohoda) je opora pro kontrolu a Bára to řekne vlastními slovy.
_Kód_: Claim
_Avoid_: fakt, citace

**Kontrola tvrzení**:
Samostatné volání modelu před odesláním odpovědi: dostane text tak, jak ho Bára napsala (se zástupnými místy), zvlášť tvrzení ověřená kódem i s frázemi, které za místa dosadí, a zvlášť podklady od kódu (otázky řemeslníkovi, co se v tomhle tahu doopravdy stalo u řemeslníka, jeho slova). Hledá jen ve slovech Báry cenu, termín, slevu, slib a dostupnost bez opory; hodnoty dosazené kódem neposuzuje, jen rozpor se slovy řemeslníka. Tón ani doptávání neposuzuje.
_Kód_: ClaimCheck
_Avoid_: validace textu

**Druh kontroly**:
Čí slova kontrola tvrzení posuzuje a co v nich hledá: instrukce, úvod dat a jméno, pod kterým je volání v záznamech. Druhy jsou odpověď zákazníkovi, věta hledání v šuplíku, odpověď řemeslníkovi v rozhovoru, která nese součet peněz, zpráva zákazníkovi z diktátu řemeslníka, kterou porovná s tím, co řemeslník řekl, a zastaví, co neřekl, a zpráva, kterou parťák zákazníkovi zahajuje sám z myšlení, kde vedle ceny, termínu, slevy, slibu a dostupnosti hledá i stav věci bez opory (#1281); volání modelu a výstup s nálezy mají všechny druhy společné.
_Kód_: CheckKind
_Avoid_: typ kontroly, režim kontroly

**Odpověď po kontrole**:
Text Báry pro zákazníka s frázemi z tvrzení, který prošel kontrolou tvrzení. Jediný text modelu, který smí k zákazníkovi bez schválení řemeslníkem.
_Kód_: CheckedReply
_Avoid_: volný text

**Soudce vět**:
Nezávislá kontrola ve službě `voice`, která v telefonu posuzuje každou větu mozku hovoru (OpenAI Realtime), místo kontroly tvrzení. Poskytovatele určí měření (ADR 0041, oddíl „Telefon“).
_Avoid_: kontrola tvrzení (ta je pro psané odpovědi), soudce evalů

**Blokující kontrola**:
Režim kontroly vět v telefonu, ve kterém věta zazní až po verdiktu soudce. Po zamítnutí Bára odpoví znovu bez omluvy.
_Avoid_: blokování

**Optimistická kontrola**:
Režim kontroly vět v telefonu, ve kterém věta zazní hned a soudce ji posuzuje souběžně. Zamítnutá věta mohla zaznít, pak následuje opravná odpověď.
_Avoid_: kontrola po odeslání

**Opravná odpověď**:
Odpověď Báry v telefonu po zamítnutí soudcem, když zamítnutá věta mohla zaznít („Pardon, udělala jsem chybu. Má to být: …“). Nejvýš jedna na obrat volajícího; když neprojde ani ona, zazní šablona předání a zapíše se vzkaz.
_Avoid_: kompenzační zpráva (ta je psaná a po odeslání)

**Přerušená odpověď**:
Odpověď v telefonu, do které volající skočil do řeči. Do historie se zapíše jen ta část, která zazněla.
_Avoid_: nevyslovená odpověď (ta nezazněla vůbec)

**Hovor jen se zápisem**:
Hovor při samostatnosti „zeptá se“ nebo v režimu „mluvím jen já“: Bára se představí, vyslechne, zapíše vzkaz nebo poptávku a nic neslíbí; řemeslník odpoví později SMS.
_Avoid_: hovor bez mozku (ten je po denním stropu), hlasová schránka

**Šablona zprávy**:
Pevně daná zpráva zákazníkovi: potvrzení, urgence, upomínka, předání („Tohle vám řekne pan Hájek sám, napíšu mu to.“), nebo „Pan Hájek se vám ozve sám.“ po kartě, kterou řemeslník nedal. Text píše kód, ne model: nese jen pevná slova šablony a hodnoty z tvrzení, proto neprochází kontrolou tvrzení. Zákazníkovi jde jen šablona vykreslená registrem šablon. Šablona patří do oblasti samostatnosti, i když nic nového neslibuje: termíny (`appointments`; potvrzený termín, „ozvu se do …“, připomínka, připomenutí domluveného termínu, omluva), zprávy (`messages`), peníze (`money`), připomínání nabídek (`quote_follow_ups`), potvrzení přijetí (`message_receipts`). Každá šablona zařazení říká výslovně, výchozí oblast není (#1613). O šabloně z myšlení rozhoduje dohoda o samostatnosti její oblasti (bez povolení návrh pro řemeslníka, s povolením odejde a řemeslník dostane oznámení); pouští ji u termínů, připomínání nabídek a potvrzení přijetí, jinde jde vždy na kartu (#56). Zařazení říká modul šablony, ne text ani model. Když se žádná šablona nehodí, napíše myšlení zákazníkovi vlastní text (`write_customer`, #1281): projde stejnou kontrolou tvrzení jako odpověď v rozhovoru a zpráva, která nic nového neslibuje (doptání, připomenutí bez nového údaje), odejde sama se stopou v deníku, bez karty; slib nebo údaj bez opory neodejde nikdy (zakladatel 21. 11. 2026). Oporou jsou i slova řemeslníka: co odpověděl na otázku z myšlení, předá mu Bára v zamyšlení, které jeho odpověď probudila, vlastními slovy bez další karty. Zákazník dostane za jeden myslící tah nejvýš jednu zprávu, šablonou nebo vlastním textem.
_Kód_: MessageTemplate (modul šablony, `area()`: oblast, `null` = šablona bez oblasti, myšlení ji neposílá), TemplateArea (oblast samostatnosti šablony), MessageTemplates (registr, `render(template_id, tvrzení)`), RenderedTemplate (šablona vykreslená s tvrzeními, obsah odchozí zprávy), TemplateClaim (tvrzení pro šablonu: typovaná hodnota ze záznamu)
_Avoid_: šablona (bez přívlastku je to šablona oboru)

**Znění šablony**:
Text šablony zprávy v tónu firmy (tykání, „připomínka“ místo „upomínka“). Tón sám je dohoda řemeslníka (druh `tone`), podle které parťák zákazníkům píše; znění šablony je její převod pro zprávy, které chodí bez modelu. Parťák šablonu převede jednou, řemeslník vidí celé znění na kartě jako ukázku zprávy a schválí ho; od té chvíle je to údaj firmy a kód do něj za běhu jen dosazuje hodnoty z tvrzení na zástupná místa, model do něj nezasahuje. Kód tón nečte, hlídá jen, že znění nese stejná zástupná místa jako výchozí a mimo ně žádnou číslici; za slova znění ručí souhlas řemeslníka. Firma bez schváleného znění má výchozí znění šablony; výchozí dostane i člověk s vlastní dohodou o tónu („Panu Novákovi vykám“).
_Kód_: TemplateWording (schválené znění firmy), TemplateWordings (skládá text ze znění a hodnot), `MessageTemplate::pattern()` (výchozí znění se zástupnými místy)
_Avoid_: tón jako přepínač nebo seznam možností

**Předání**:
Parťák řekne zákazníkovi, že věc vyřeší řemeslník sám, a řemeslníkovi ji pošle jako otázku: kdo co chtěl, co se mělo stát a proč to parťák nedokončil.
_Kód_: Handoff
_Avoid_: eskalace, předávací protokol (to je předání hotové práce)

**Denní strop tahů**:
Pojistka proti rozhovoru se zákazníkem bez konce: parťák témuž zákazníkovi za den odpoví nejvýš ve 40 tazích, celý hovor je jeden tah. Počítají se jen tahy, které začal zákazník; tahy řemeslníka a myšlení ne. Nad stropem se model nevolá: první zpráva zákazníka téhož dne dostane šablonu předání, další už nic, a řemeslník dostane předání.
_Kód_: DailyTurnCap (pojistka tahu bez modelu, TurnSkip)
_Avoid_: strop zpráv (ten drží jen zprávy, které parťák zahajuje sám)

**Strop poptávek**:
Z rozhovoru vzniknou jednomu zákazníkovi nejvýš 3 nové poptávky za den. Další parťák nezaloží a nechá je na řemeslníkovi.
_Kód_: OpenEnquiry::PER_DAY

**Karanténa**:
Bezpečné přečtení zprávy od cizího odesílatele, ze které se vezme jen to podstatné. Projde jí zpráva z mailu, SMS a sdílení dřív, než na ni parťák odpoví, a přepis hovoru, když z něj vzniká vzkaz. V úsporném režimu zprávu nečte a zpráva zůstane nepřečtená, jako když karanténa selže.
_Kód_: Quarantine
_Avoid_: filtr, sanitizace

## Myšlení parťáka

**Hlídač**:
Proaktivita parťáka: režim, ve kterém parťák přemýšlí sám od sebe, aniž mu kdo napsal, v myslících tazích nad podněty a v poradách. Není to sada pravidel, která sepnou. Je to pořád Bára, jen pracuje, když ona „spí“: sama za sebe stojí na straně zákazníka (čte i jeho text), ale když člen firmy odpoví na její kartu, krok, který na tu odpověď navazuje, udělá za něj, jako by jí to řekl v rozhovoru (ADR 0044, #1927).
_Kód_: AssistantMode::Watcher (`watcher`), CallActor, FollowsTradesmanAnswer
_Avoid_: engine pravidel, katalog pravidel

**Podnět**:
Důvod, aby se parťák nad subjektem zamyslel. Budí ho jen kód: událost, kterou její typ označí za podnět, vypršení lhůty zapsané jako událost, vlastní „podívej se znovu“ z dřívějšího tahu, čas porady a upozornění z porady na člověka nebo zakázku (`wake_subject`, zdroj `briefing:{tah}:{subjekt}`; smí jen porada, tah nad člověkem nebo zakázkou jiné nebudí). Každá událost budí hned; „podívám se za tři dny“ ji nikdy nezdrží. Výjimku dělá jen stráž podnětů, třeba odklad nad stropem nebo noc: mezi 22:00 a 6:00 času firmy podnět počká na ráno, takže řemeslníkovi od Hlídače v noci nepřijde otázka ani oznámení (#2472). Projde jen podnět z toho, co řemeslník sám v poslední hodině udělal: rozhodl kartu (#2480), něco změnil přímo v aplikaci (#2497), nebo to v rozhovoru řekl Báře a ta to udělala (#2504); hodina běží od chvíle, kdy to udělal, rozhodl nebo řekl, ne od zpracování. Je vzhůru a čeká reakci. Odpověď dohody na kartu, kterou nezaložil jeho pokyn, stažení parťákem ani krok Báry z myšlení jeho čin není. Oznámení, že se dohoda po třetím „ne“ sama vypnula, přijde v noci hned jen na „ne“, které právě řekl sám; jinak počká na 6:00, stejně jako otázka „Uvolnit, nebo ještě počkat?“. Porady se noc netýká, její čas je dohoda s řemeslníkem. Čekající podněty jednoho subjektu vezme jeden myslící tah.
_Kód_: `assistant_cues`, Cueing
_Avoid_: spouštěč, signál, trigger

**Stráž podnětů**:
Pojistka ceny a frekvence proti myšlení bez konce a pevná hranice noci. Není to pravidlo, kdy se má parťák ozvat: to rozhoduje jeho myšlení. Podnět, který stráž nepustí, nezmizí; stráž určí, co s ním bude dál.
_Kód_: CueGuard
_Avoid_: pravidlo chování, filtr podnětů

**Odklad nad stropem**:
Když se parťák nad subjektem za den zamyslel tolikrát, kolik dovoluje strop, další podněty k němu počkají a vezme je jeden společný myslící tah po krátké době. Parťák tak nad stropem přemýšlí dál, jen méně často, a nic se neztratí. Zprávu zákazníkovi to nezdrží, na tu odpovídá jiný tah.
_Kód_: CueVerdict::batch

**Denní strop karet**:
Hlídač za den založí řemeslníkovi nejvýš 5 karet ve firmě, včetně porad. Je to pojistka, ne pravidlo, kdy se ozvat. Strop hlídá místo, kde karta vzniká: myslící tah na plném stropu proběhne dál (zprávu zákazníkovi, oznámení i úpravu zápisu smí), jen karta nevznikne a věc dostane nejbližší čekající večerní porada. Ta pak zbytek řekne v uzávěrce. Oznámení řemeslníkovi se nepočítají a karty, které zakládá kód bez tahu (odchozí zprávy a termíny, třeba „Poslat i tak“), do stropu nepatří; řemeslník tak za den může dostat víc než 5 karet.
_Kód_: DailyCards, DailyCardCap (port TurnCardCap), DecisionCardType, `assistant.cards.company_daily`
_Avoid_: strop zpráv (ten drží zprávy zákazníkovi), denní strop tahů (ten drží odpovědi zákazníkovi)

**Myslící tah**:
Tah, ve kterém se parťák sám od sebe zamyslí nad jedním subjektem (člověk, zakázka, nebo celá firma): dostane jeho složku, to, co už k němu řekl a rozhodl, a dohody, a skončí právě jedním rozhodnutím. Co z rozhodnutí odejde ven, hlídají stejné pevné hranice jako u každého tahu.
_Kód_: AssistantTurn v režimu `watcher`
_Avoid_: vyhodnocení pravidel, běh Hlídače

**Složka**:
Co parťák o subjektu ví, než se rozhodne: kdo to je, otevřené věci (termíny, návštěvy, které dnes skončily, nabídky, doklady, čekající návrhy), jak člověk vyřídil jeho návrhy a co na ně odpověděl (bez karet, které jsou ve zprávách, a bez těch, které stáhl parťák sám; provedení #1178, rozhodnutí orchestrátora 21. 11. 2026 při review #1258), poslední zprávy se stavem (u zakázky celý rozhovor s jejím zákazníkem, u každé zprávy, jestli zakázku nese), kroky deníku a dřívější rozhodnutí, paměť, dohody s rozsahem, čas, pracovní doba, tiché hodiny, kolik zahajovaných zpráv dnes odešlo a úsporný režim. U firmy pro poradu navíc co o ní parťák už ví (údaje firmy, ceník, lidé), co dnes udělal (počty kroků deníku) a jeho čekající otázky u zákazníků dnešních skončených návštěv. Skládá ji kód, ne model.
_Kód_: Dossier
_Avoid_: kontext (bez přívlastku), snapshot, prompt

**Rozhodnutí**:
Jak myslící tah skončil: akce (nejvýš jedna zpráva zákazníkovi a nejvýš jeden návrh řemeslníkovi), „podívám se znovu v …“, nebo „mlčím, protože …“, vždy s důvodem. Mlčení se v deníku skládá do jednoho řádku za den. Zákazník z myšlení nikdy nedostane šablonu předání ani volný text modelu. Není to odpověď řemeslníka na návrh ani rozhodnutí brány nástrojů.
_Kód_: `assistant_decisions` (`revisit_at`, `stay_silent`)
_Avoid_: verdikt, výsledek pravidla

**Porada**:
Myslící tah nad celou firmou ráno a večer v čase z dohody: parťák projde otevřené věci, složí přehled dne nebo uzávěrku, nabídne vyšší samostatnost s důkazem a stáhne, co už neplatí. Večer si všimne, co se v postřezích opakuje, a nabídne z toho nejvýš jednu věc s důkazem. Zachytí, co podněty propásly.
_Kód_: AssistantMode::Watcher, podrežim `background`
_Avoid_: zametač, report

## Krystalizace

**Blok**:
Věc, kterou parťák podá řemeslníkovi do ruky v rozhovoru místo odstavce. Buď k potvrzení (faktura, nabídka, položka ceníku, termín, výměra, nebo záznam do zápisníku; při diktátu vzniká živě po slotech), nebo přehled ke čtení (den, týden, měsíc, volná okna, návštěvy u zákazníka).
_Kód_: Block
_Avoid_: karta, formulář

**Druh bloku**:
Co blok ukazuje a jaké má sloty: den, týden, měsíc, volno, návštěvy; každý druh je modul v registru se schématem slotů. Není to Druh věty: druh věty říká, co řemeslník diktuje, druh bloku, co parťák ukazuje.
_Kód_: BlockType (`schedule_day`, `schedule_week`, `schedule_month`, `free_time`, `visits`)
_Avoid_: šablona bloku, typ karty, typ bloku (dvojznačné s druhem věty)

**Slot**:
Jedno pole bloku (kdo, položka, množství, cena, čas). Má hodnotu, stav a u opravy předchozí hodnotu.
_Kód_: Slot
_Avoid_: políčko, pole formuláře

**Stav slotu**:
Prázdný (nic neřečeno), kandidát (hodnota je, ale ještě se může změnit), ztuhlý (přežil další okno diktátu beze změny a mění ho jen výslovná oprava), nejasný (parťák se po domluvení zeptá), nebo zamčený (řemeslník na něj ťukl a nic ho nezmění).
_Kód_: SlotState (Empty, Candidate, Frozen, Unclear, Locked)

**Druh věty**:
Co řemeslník diktuje: faktura, položka ceníku, termín; další přibudou po pilotu. Každý druh je modul se schématem změn, pravidly nad hodnotou a sloty, které určují, jaké druhy hodnot který slot bere. Při přepnutí druhu blok sloty i jejich stav ponechá; co z nich platí, určí druh.
_Kód_: SentenceKind (moduly `invoice`, `item`, `appointment`)
_Avoid_: intent, typ bloku (dvojznačné; co parťák ukazuje, je Druh bloku)

**Druh hodnoty slotu**:
Jaký tvar má hodnota, kterou model do slotu vrátí: osoba z kontextu, nový člověk, položka ceníku, volná položka (mimo ceník), číslo, jednotka, cena, čas (den a čas), den bez času, druh termínu, volný text, nebo smazání slotu. Každý druh je modul a sám kontroluje svá data (osoba i položka ceníku mají neprázdné id); druh věty říká, které druhy hodnot bere který slot. Smazání bere každý slot. Hodnota druhu, který slot nebere, se zahodí, stejně jako hodnota, kterou její druh neuzná.
_Kód_: ValueKind (`person`, `new_person`, `item`, `free_item`, `number`, `unit`, `price`, `time`, `day`, `appointment_kind`, `text`, `clear`)
_Avoid_: typ hodnoty, datový typ

**Okno diktátu**:
Kus diktátu do pauzy v řeči. Model v něm dostane nové finální segmenty a vrátí změny slotů.
_Kód_: DictationWindow
_Avoid_: dávka, chunk

**Segment přepisu**:
Finální úsek přepisu řeči s vlastním `segment_id`, na který se odkazuje oprava slotu.
_Kód_: TranscriptSegment
_Avoid_: věta, řádek přepisu

**Změny okna**:
Co model v okně diktátu vrátí: změny slotů, opravy slotů a nejasnosti, nikdy celý blok. Slot, který okno neuvádí, se nezměnil.
_Kód_: Delta, SlotChange
_Avoid_: výsledek parseru

**Oprava slotu**:
Výslovná oprava ztuhlého slotu, kterou model doloží segmentem přepisu a rozsahem znaků v něm. Mění právě jeden slot a nese jeho předchozí hodnotu. Není to opravný doklad.
_Kód_: SlotCorrection
_Avoid_: oprava (bez přívlastku), přepis slotu

**Otázka ke slotu**:
Proč je slot nejasný a z čeho řemeslník vybírá; vzniká z nejasnosti od modelu nebo z pravidla nad hodnotou. Po domluvení se z ní stane otázka řemeslníkovi.
_Kód_: SlotQuestion

**Stabilizátor**:
Kód, který po každém okně rozhodne, který slot ztuhne a jestli se ztuhlý slot smí změnit. Text přepisu nečte.
_Kód_: Stabilizer

**Živost diktátu**:
Jak dlouho model zpracovává okna diktátu hned, jak přijdou: nejvýš 40 oken a 3 minuty od začátku, a jen pod měkkým stropem útraty firmy. Potom se okna jen uloží a blok dokončí finální průchod.
_Kód_: DictationLimits
_Avoid_: timeout, limit oken

**Finální průchod**:
Když řemeslník domluví, model projde celý diktát ještě jednou a doplní nebo opraví blok; po něm vzniknou otázky po domluvení.
_Kód_: DictationPasses::final
_Avoid_: dopočet, závěrečné zpracování

**Otevřená oprava**:
Oprava v diktátu, u které model neví, kterého slotu se týká (jmenuje jich víc). Změny jmenovaných slotů se do bloku nedostanou, zůstanou jako návrh, a sloty do jejího vyřešení neztuhnou. Slot s vlastní platnou opravou v témže průchodu se změní. Slot, který se změnil nebo už návrh drží, z opravy vypadne; když zbylým slotům nezůstane návrh, oprava zaniká. Po domluvení z ní vznikne jedna otázka řemeslníkovi.
_Kód_: OpenCorrection
_Avoid_: nejasná oprava, sporná oprava

**Jméno slotu**:
Jak se na slot ptá parťák řemeslníka („komu“, „k čemu“, „množství“); slot v řádku řekne i řádek („množství u položky vinyl“).
_Kód_: SentenceSlots::label, SlotNames
_Avoid_: popisek, label

**Řečená cena**:
Cena, kterou řemeslník řekl u položky ceníku. Když se liší od ceníku, kód nic nepřepočítá a parťák se po domluvení zeptá, kterou cenu: z ceníku, řečenou jen pro tenhle řádek, nebo změnit ceník (to je návrh „Změň ceník“ ke schválení). Rozdíl ceny sám nic nemění ani nenavrhuje. Ve faktuře se neptá: řečená cena jiná než ceník se vezme bez otázky, platí jen pro tu fakturu, řádek ji ukáže vedle ceny ceníku („380 Kč · ceník 350“) a potvrzením je schválení faktury; ceník se tím nemění (rozhodnutí zakladatele 18. 11. 2026, #1162).
_Kód_: PriceOrigin, `PriceValue::isListPrice`, `ItemSentence::blockQuestions`, `Totals::preview`, PricedLine
_Avoid_: jednorázová sleva, přepsaná cena

**Náhled částek**:
Částky bloku faktury během diktátu, jen pro představu: nezavazuje, závazek vzniká až vystavením dokladu. Počítá se jako bankovní převod v základu ceny firmy. Řádek, jehož částku nejde spočítat (chybí množství, cena je nejasná, položka není v potvrzeném ceníku…), v součtu chybí a náhled je neúplný. Má ho jen druh věty, jehož řádky jsou doklad.
_Kód_: TotalsPreview, `Totals::preview`, PricedSentence
_Avoid_: předběžná faktura, odhad ceny

## Šuplík

**Přihrádka**:
Jedna z devíti pevných částí šuplíku: Lidé, Zakázky, Doklady, Peníze, Dny, Zápisník, Ceník, Dohody, Co udělala Bára. Pořadí je dané a nikdy se samo nemění, ani podle dat, ani podle toho, co parťák považuje za důležité. Každá přihrádka má stejnou kostru: zpět, název, nanejvýš jeden přepínač pohledu a seznam s pevným řazením.
_Kód_: Section
_Avoid_: složka, záložka, sekce, kategorie (kategorie je barva dlaždice v řádku seznamu)

**Druh záznamu**:
Co za záznam v šuplíku je: člověk, zakázka, návštěva, paměť, později doklad nebo platba. Druh určuje, jak se záznam hledá, čte a kdo ho smí vidět.
_Kód_: RecordKind
_Avoid_: typ záznamu, entita, tabulka

**Adresa záznamu**:
Trvalá adresa záznamu v šuplíku (vize 3.4): jméno druhu a ID záznamu, `{druh}/{uuid}`. Nese ji každý řádek výsledku a podle ní se záznam kdykoli znovu přečte celý; nemění se. Není to adresa místa zakázky.
_Kód_: RecordAddress
_Avoid_: odkaz, link, ID záznamu (samotné ID druh neříká)

**Míra**:
Co smí druh záznamu sčítat: třeba kolik je vyfakturováno nebo kolik kdo dluží. Částku záznamu bere ze součtů dokladu nebo ze stavu jeho úhrady, druh ji sám nepočítá.
_Kód_: Measure
_Avoid_: metrika, agregace, sloupec

**Součet záznamů**:
Kolik dává míra nad záznamy jednoho druhu, které odpovídají filtrům, a kolik těch záznamů je. Počítá ho vždy kód, parťák nikdy; finance vidí jen vlastník. Nese `total_id`: dotaz, ze kterého vznikl, ne hodnotu. Kdo součet cituje, pošle jen `total_id` a součet se spočítá znovu. V rozhovoru řekne parťák částku sám, tak jak ji napsal kód; v tahu, který peníze sečetl, dostane řemeslník odpověď až po kontrole a částka, kterou kód v tahu nespočítal, neprojde.
_Kód_: RecordTotal
_Avoid_: suma, agregát, statistika

**Hledání v šuplíku**:
Otázka, kterou řemeslník položí z lišty v Šuplíku (napsaná nebo řečená), a odpověď parťáka tamtéž: jedna věta a pod ní záznamy, ze kterých ji má; do rozhovoru odpověď nejde. Parťák hledá nejdřív v přihrádce, kde řemeslník je, pak v celém šuplíku, a průběžně říká, kde zrovna hledá. Větu píše parťák celou sám; kód hlídá, že záznamy pod ní existují, a dosazuje do ní jen součty (místa `{total:n}`, spočítané znovu při podání). Věta s penězi jde přes kontrolu tvrzení: co v ní nemá oporu v záznamech ani v součtech, neprojde. Když nic nenajde, řekne to; neodpovídá odhadem. Hledání vidí jen ten, kdo se ptal. Doplňující otázka v téže liště naváže na předchozí otázky a odpovědi téhož člověka, dokud jsou v okně (poslední 4 hledání, nejvýš 4 hodiny): dostane je jako kontext spolu s výsledky nástrojů z paměti, zda navazuje, posoudí parťák; částky z dřívějších odpovědí se nepřehrávají a parťák je čte znovu.
_Kód_: DrawerSearch
_Avoid_: dotaz (to je dotaz do databáze), vyhledávání, Zeptej se Báry

**Export**:
Všechna data firmy v jednom archivu ZIP, který si řemeslník kdykoli stáhne („Odnes si všechno“, vize N-a). Skládá se na pozadí z částí (doklady, záznamy a údaje firmy, zprávy, rozhovor s Bárou, předávací protokoly, dokumenty, PDF nabídek, nahrané soubory); firma má nejvýš jeden rozdělaný. Hotový archiv je dočasný: stáhnout jde 24 hodin a pak se maže, nový hotový nahradí starší. Co se do něj nedostalo, vyjmenuje soubor v něm.
_Kód_: CompanyExport, `ExportPart`
_Avoid_: záloha, balík pro účetní (to je výběr dokladů a nákladů za měsíc), dump

**Balík pro účetní**:
Archiv ZIP za jeden měsíc, který řemeslník předá účetní: vystavené doklady podle data plnění (PDF a ISDOC), jejich tabulka, tabulka nákladů podle data nákupu a fotky účtenek. Skládá se stejně jako export, připravený a neodeslaný platí 14 dní, a když se jeho doklady nebo náklady mezitím změní, neposílá se a sestaví se nový. Totéž platí pro neposlaný balík z doby před koncem měsíce, který už skončil, a pro balík z neúplného měsíce, který už odešel, když potom něco přibylo; ostatní odeslané platí dál. Měsíc bez dokladů i nákladů ho nemá. Hotový novější balík téhož měsíce nahrazuje starší neposlaný. Účetní má dostat každý podklad: když už za jeho měsíc nějaký balík dostala a tenhle doklad nebo náklad v něm nebyl (přibyl až po něm), jde do dalšího balíku jako **doplněk**. Rozhoduje odeslaný balík (i s e-mailem, který teprve čeká ve frontě), ne ten, který se jen připravil; měsíc, za který účetní žádný balík nedostala, do doplňku nejde a pošle se zvlášť; dokud neodejde, Bára ho řemeslníkovi připomene u balíků za pozdější měsíce (vždy nejvýš tři nejnovější takové měsíce) a na jeho pokyn ho nachystá k odeslání. Komu něco chybí (PDF, ISDOC, fotka, datum), je v balíku s tím, co má, a tabulka to řekne. Zrušené náklady v něm nejsou.
_Kód_: AccountantPack, `SharePack::outdated()`
_Avoid_: účetní export, uzávěrka

## Zápisník

Věci řemeslníka samotného v seznamech, které si pojmenuje on nebo parťák („Nákup“, „Půjčovna“); jdou odškrtnout. Seznamy nejsou pevné druhy: kód podle názvu seznamu nic nerozlišuje (zakladatel 18. 12. 2026, PR #2118).

**Záznam Zápisníku**:
Jedna věc v seznamu: text, volitelně množství s jednotkou a zakázka, původ (z rozhovoru, z nabídky) a stav otevřeno, hotovo nebo zrušeno. Zrušení je stav, ne smazání.
_Kód_: NotebookEntry
_Avoid_: položka (to je řádek dokladu), todo

**Seznam**:
Název, pod kterým jsou záznamy Zápisníku pohromadě („Nákup“, „Nákup Hornbach“, „Půjčovna“). Pojmenuje ho řemeslník nebo parťák; stejný název s jinou velikostí písmen je týž seznam.
_Kód_: list
_Avoid_: druh, kategorie, složka

**Nákup**:
Seznam s materiálem nebo věcmi ke koupi, volitelně k zakázce. Záznamy vznikají i z výměry nebo nabídky.
_Kód_: seznam `list` (žádný zvláštní typ)
_Avoid_: objednávka, materiál

**Úkol**:
Věc, kterou má řemeslník udělat, bez pevného času („vrátit míchačku do půjčovny“).
_Kód_: Task
_Avoid_: todo, připomínka

**Připomínka**:
Upozornění pro řemeslníka samotného na čas, který si řekl („v pátek v sedm lepidlo“). Není zvláštní druh: je to vlastnost záznamu Zápisníku (čas a volitelné opakování), kterou ten záznam v čas pošle oznámením a pushem; kód posílá bez volání modelu a tiché hodiny ji nedrží. Opakovaná dostane po odeslání další výskyt (den, který v měsíci není, padne na poslední den měsíce); odškrtnutí nebo zrušení záznamu ruší i další výskyty. Zákazníkovi se nikdy neposílá.
_Kód_: `NotebookEntry.remind_at`, `recurrence` (ne `PersonalReminder`)
_Avoid_: upomínka, urgence
