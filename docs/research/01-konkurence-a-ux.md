# 01 – Konkurence a UX vzory (rešerše k přepisu Remeslobotu)

*Stav k 30. 10. 2026. Zdroje jsou primárně ceníky a help centra výrobců (uvedeny inline). Ceny se mění; vše označené „(?)" je nejisté nebo neověřené z primárního zdroje. Přepočet USD → Kč je orientační (≈ 23 Kč/USD).*

---

## 1. Shrnutí v pěti bodech

1. **Všechny úspěšné nástroje mají stejnou páteř:** Poptávka → Nabídka → Zakázka (s výjezdy/termíny) → Faktura → Platba. Zákazník je „kontejner", ne krok procesu. Rozdíly jsou jen v tom, kolik kroků je volitelných.
2. **Zákazník nikdy nezakládá účet.** Nabídku schvaluje přes unikátní odkaz (e-mail/SMS), u Jobberu přes „Client Hub" bez hesla. To je standard, ne nadstandard.
3. **Česká scéna je fragmentovaná:** silné fakturační nástroje (Fakturoid, iDoklad, Vyfakturuj) bez zakázek, obecný CRM (Raynet) bez řemeslnické logiky a vlna malých/nových řemeslnických aplikací (ProfiDeník, ŘemeslníkPro, KALKULite, Vesta Work, Apexloop, Parťák Řemeslníka, Remesel), z nichž řada je v betě nebo bez nativní iOS aplikace. Jasný lídr chybí.
4. **Cenová kotva v ČR:** fakturace 0–300 Kč/měs., řemeslnické all-in-one 150–600 Kč/měs. pro sólo řemeslníka, týmy 450–800 Kč/měs. za firmu nebo +~200 Kč/uživatele. Zahraniční nástroje (Jobber, Housecall Pro) jsou 2–5× dražší.
5. **Nejčastější stížnosti:** cena rostoucí s počtem uživatelů a tiery, důležité funkce zamčené ve vyšších tarifech (Joist, Fakturoid – nabídky jen v nejvyšším tarifu), slabší mobilní aplikace oproti webu (Housecall Pro), strnulé workflow.

---

## 2. Přehled nástrojů

### 2.1 České a slovenské

| Nástroj | Cílový uživatel | Jádro / flow | Mobil | Schválení nabídky zákazníkem | Cena (měs.) |
|---|---|---|---|---|---|
| **Fakturoid** | OSVČ, malé firmy (obecně) | Faktury, náklady; nabídky až v top tarifu | iOS + Android, všechny tarify | Faktura má vlastní **webovou stránku** (zobrazení, platba, stažení ISDOC); nabídky – portál nezmíněn | Zdarma (5 odběratelů) / 182–199 / 256–279 / 476–519 Kč vč. DPH; 50 % sleva pro nové IČO ([ceník](https://www.fakturoid.cz/cenik)) |
| **iDoklad** | OSVČ, malé firmy | Faktury, ceník, sklad, nabídky | iOS + Android, i v Zdarma | (?) neuvedeno | Zdarma (5 kontaktů) / 187–240 / 358–430 / 625–750 Kč bez DPH, limit uživatelů 1/2/5/9 ([ceník](https://www.idoklad.cz/cenik)) |
| **Vyfakturuj.cz** | OSVČ | Faktury, zálohy, nabídky od tarifu Ideal | iOS/Android/Huawei | (?) | 0 / 175 / 299 / 620 Kč; 80 % sleva pro IČO < 24 měs. ([ceník](https://www.vyfakturuj.cz/cenik/)) |
| **Raynet CRM** | B2B obchodní týmy | Obchodní případy (pipeline), nabídky, aktivity | iOS + Android | Ne – klasický B2B CRM | 449 / 949 / 1 199 Kč **za uživatele** ([ceník](https://raynet.cz/cenik)) |
| **ProfiDeník** | Řemeslníci, malé stavební firmy | Nabídka (z ceníku) → přijetí → **automaticky Zakázka** → stavební deník (foto, watermark) → zálohová/konečná faktura (SPD QR) | Nativní Android, web responzivní; iOS nezmíněn | **Unikátní URL, přijmout/odmítnout jedním klikem**; tracking otevření a doby čtení; deník pro klienta přes URL + PIN | Start (30 zakázek/30 nabídek měs., 1 uživ.) / Pro; +199 Kč/člen týmu; základní ceny se nepodařilo ověřit (?) ([web](https://profidenik.cz/)) |
| **ŘemeslníkPro** (smartness.cz, též MalířPro) | Malíři, elektrikáři, instalatéři, zedníci… s oborovými moduly | Poptávka → Zaměření → Nabídka (verzovaná PDF) → Zakázka → Faktura (zálohová, částečné úhrady) | Web (mobil i PC) | **Odkaz s potvrzením kliknutím** | Standard 149 Kč / 1 639 Kč ročně (zaváděcí); veřejná beta, tým se připravuje ([web](https://portal.smartness.cz/home)) |
| **KALKULite** | Sólo řemeslníci a malé party | **Hlasový diktát** → AI spočítá materiál a práci → nabídka/faktura s QR → „jedu k vám" SMS, trasa | Web app; nativní aplikace „připravujeme"; velká tlačítka, ovládání v rukavicích | Neuvedeno; předávací protokol s podpisem prstem | Učeň 0 / Parťák 299 / Mistr 599 / Profík 1 199 Kč ([web](https://www.kalkulite.cz/)) |
| **Vesta Work** | Stavební a řemeslné firmy | Zakázky, docházka, účtenky (foto), rozpočty plán vs. skutečnost, podklady k fakturaci | Android + web + Windows; offline; iOS „brzy" | Sdílení průběhu zakázky **odkazem bez přihlášení** | 458 / 792 Kč **za firmu** (bez ohledu na počet pracovníků), roční platba ([web](https://vestawork.app/)) |
| **Apexloop** | Servisní firmy (plyn, topení, revize) | Požadavek → výjezd → timer, foto, materiál → podpis zákazníka → protokol | Web app (bez instalace), pronájem tabletu s perem | Podpis na místě | Na poptávku ([web](https://www.apexloop.io/cs/reseni/remeslnici/)) |
| **Parťák Řemeslníka** (Chytré nástroje) | OSVČ řemeslníci | Kalkulace zakázky (efektivní hodinovka), faktury, odhad daně | Web, offline + sync | Neuvedeno | Roční licence, cena neuvedena ([web](https://chytrenastroje.cz/)) |
| **Remesel** | Řemeslníci | Nabídka → zálohová → konečná faktura | Neuvedeno (spíš desktop) | Ne | 1 990 Kč/rok, licence na zařízení ([web](https://www.remesel.cz/)) |

Poznámky:
- Fakturoid je referenční UX pro českou fakturaci: QR platba i v tarifu Zdarma, každá faktura má webovou stránku pro klienta, ISDOC export i stažení ISDOC z webové faktury ([podpora ISDOC](https://www.fakturoid.cz/podpora/faktury/isdoc), [exporty](https://www.fakturoid.cz/podpora/faktury/exporty)). **Nabídky ale jen v nejdražším tarifu** – pro řemeslníka je to hlavní důvod hledat jinde.
- Raynet je pro naši personu příliš „obchodní" (pipeline, aktivity, per-user cena). Jako vzor pro sekundární personu (kancelář) maximálně v reportingu.
- Nové české řemeslnické aplikace se shodují na: SPD QR, záloha + konečná faktura, foto dokumentace, protokoly s podpisem, schválení odkazem. To je **očekávaný základ trhu v roce 2026**, ne diferenciace.

### 2.2 Zahraniční field-service nástroje

| Nástroj | Cílový uživatel | Flow | Schválení nabídky | Cena | Pozn. ke složitosti / stížnosti |
|---|---|---|---|---|---|
| **Jobber** (CA/US) | Domácí služby, 1–15+ lidí | **Request → Quote → Job (visits) → Invoice**; request je volitelný první krok, lze převést na quote nebo rovnou job ([request basics](https://help.getjobber.com/en/articles/request-basics/), [převod](https://help.getjobber.com/en/articles/converting-a-request-to-a-quote-or-job/)) | **Client Hub bez hesla** – přístup přes odkaz v e-mailu/SMS; po 14 dnech ověření e-mailem nebo posledními 4 číslicemi telefonu; tlačítko *Approve* / *Approve and Pay Deposit*, volitelně *Request changes* ([co klient vidí](https://help.getjobber.com/en/articles/what-do-your-clients-see-in-client-hub/), [quote approvals](https://help.getjobber.com/es/articles/quote-approvals/)) | Core $29 (1 uživ.), Connect $99–299, Grow $149–399, Plus $399–529/měs. (roční; měsíční dražší) ≈ 670–12 000 Kč ([ceník](https://www.getjobber.com/pricing/)) | Vložitelný formulář poptávky na web, více formulářů ([feature](https://www.getjobber.com/features/quote-request-form/)). Stížnosti: cena roste s uživateli a tiery, rigidita u složitých workflow, nelze dát cenové rozpětí na odhad ([Capterra](https://www.capterra.com/p/127994/Jobber/reviews/)) |
| **Tradify** (NZ) | Tradies 1–20 | Enquiry → Quote → Job → Invoice; doporučené workflow v helpu ([workflow](https://help.tradifyhq.com/hc/en-us/articles/24422157056921-Tradify-s-suggested-workflow-for-using-Quotes)) | Trackovaný odkaz v e-mailu, Accept/Decline; **nabídka s variantami** – zákazník si vybere volby a přijme; na místě podpis v mobilu; fallback PDF bez trackingu ([Accept a Quote](https://help.tradifyhq.com/hc/en-us/articles/360016571573), [s variantami](https://help.tradifyhq.com/hc/en-us/articles/19786672476313)) | $47 / $51 / $61 **za uživatele** ([ceník](https://www.tradifyhq.com/pricing)) | Revize nabídky místo editace odeslané. Online přijetí až od tarifu Pro. Málo negativních recenzí. |
| **Fergus** (NZ) | Instalatéři, elektrikáři | Enquiry → Quote (verze) → Job → Invoice; silné ceníky dodavatelů | Verze nabídky, akceptovat lze jen jednu na zakázku ([quote versions](https://help.fergus.com/en/articles/10614319-quote-versions)); detail online přijetí neověřen (?) | Basic / Professional, cenová strana nejednoznačná (?) ([ceník](https://www.fergus.com/pricing)) | Stížnost: slabší reporting k nabídkám |
| **ServiceM8** (AU) | Sólo až střední servis | Job card s **jedním stavem**: Quote → Work Order → Completed; job je centrální objekt | Odkaz e-mailem/SMS, *Accept Quote* + potvrzení, volitelně vzdálený podpis; po přijetí se job sám přepne na Work Order ([help](https://support.servicem8.com/questions/quotes/can-servicem8-allow-customers-to-approve-quotes-online)) | **Placení podle počtu zakázek**, neomezení uživatelé: Free (30 zakázek), $29 (50), $79 (150), $149 (500), $349 ([ceník](https://www.servicem8.com/pricing)) | Model „za zakázku" chválen, ale měsíce s mnoha malými zakázkami prodražují; zastaralý desktop ([Capterra](https://capterra.com/p/110711/ServiceM8/reviews/)) |
| **Housecall Pro** (US) | Domácí služby, 1–8+ | Online booking → Estimate → Job → Invoice | Odeslání SMS/e-mailem; online booking z Google/webu | $59–79 (1 uživ.) / $149–189 (5) / $299–329 (8) ([ceník](https://www.housecallpro.com/pricing/)) | Stížnosti: omezení mobilní aplikace, lagy a chyby ([Software Advice](https://www.softwareadvice.com/accounting/housecall-profile/reviews/)) |
| **Joist** (CA/US) | Sólo dodavatelé, „nabídka a faktura v mobilu" | Estimate → Invoice (job management až v nejvyšším tarifu „Run") | Odkaz, digitální podpis v aplikaci, tracking otevření | $12 (5 dokumentů/měs.) / $17 / $32 / $100 ([ceník](https://www.joist.com/pricing/)) | Zrušili free plán; stížnosti na zamykání funkcí do tierů, vynucená platební volba na dokumentu, odeslání faktury s platbou omylem ([Capterra](https://capterra.com/p/230138/Joist/reviews/)) |

**Onboarding / time-to-first-invoice:** Všichni nabízejí 14denní trial bez karty (Jobber, Tradify, ServiceM8, Housecall Pro, Joist, ŘemeslníkPro, Vesta Work); Fakturoid/Vyfakturuj 30 dní. Fergus nabízí zdarma 1h onboarding ([ceník](https://www.fergus.com/pricing)). KALKULite slibuje nabídku „za minutu" z diktátu, Remesel „během pár minut". Tvrdá data o čase k první faktuře výrobci nezveřejňují (?) – doporučujeme si metriku definovat sami (cíl: první odeslaná nabídka/faktura < 5 min od registrace).

---

## 3. Společný doménový model

### 3.1 Entity

| Entita | Popis | Poznámka |
|---|---|---|
| **Firma (Workspace)** | IČO, DIČ, plátce DPH, bankovní účet, logo, číselné řady | Předvyplnit z ARES (ProfiDeník to dělá) |
| **Uživatel / člen týmu** | Role: majitel, kancelář, technik | Sólo = 1 uživatel, role skrýt |
| **Zákazník** | Osoba nebo firma (IČO → ARES), kontakty | Adresa zákazníka ≠ adresa zakázky |
| **Místo / adresa realizace** | Kde se pracuje | Jobber a ServiceM8 odlišují „property" od klienta |
| **Poptávka** | Příchozí zájem (widget, telefon, ručně) | Volitelný krok; lze převést na nabídku nebo rovnou zakázku |
| **Nabídka** | Položky (práce, materiál), DPH, platnost, verze, varianty | Stav: koncept → odeslaná → zobrazená → přijatá / odmítnutá / expirovaná |
| **Zakázka** | Realizovaná práce; vzniká z přijaté nabídky nebo ručně | Obsahuje termíny (výjezdy), fotky, poznámky, protokol |
| **Termín / výjezd** | Položka v kalendáři navázaná na zakázku (nebo zaměření z poptávky) | Jedna zakázka = 1..n termínů |
| **Faktura** | Zálohová, konečná (odečet zálohy), dobropis; QR SPAYD, ISDOC | Stav: koncept → vystavená → odeslaná → zobrazená → (částečně) uhrazená / po splatnosti |
| **Platba** | Úhrada faktury (ručně / párování z banky) | MVP: ruční označení „zaplaceno" |
| **Ceník / položky** | Opakované položky | Později; v MVP stačí „naposledy použité položky" |
| **Přílohy / fotky** | U zakázky, nabídky | Před/po, vady |
| **Odkaz pro zákazníka (token)** | Magic link na nabídku/fakturu/portál | Bez účtu zákazníka |
| **Aktivita / timeline** | Kdo co kdy (odesláno, zobrazeno, přijato) | Zdroj pro notifikace |

### 3.2 Životní cyklus (kanonický)

```
Poptávka ──(převést)──► Nabídka ──(zákazník přijme)──► Zakázka ──(termíny/výjezdy)──► Hotovo
   │                       │                               │
   └──(rovnou)─────────────┼──────────────► Zakázka        └──► Faktura (záloha / konečná) ──► Zaplaceno
                           └──(odmítne/expiruje)──► archiv
```

Klíčové: **každý krok je volitelný kromě Faktury.** Řemeslník, který jen „přijde a opraví kohoutek", musí jít Zákazník → Faktura ve dvou obrazovkách. ServiceM8 to řeší tak, že zakázka je jediný objekt se stavem (Quote → Work Order → Completed); Jobber má oddělené objekty s převodem. Pro sólo personu je bližší ServiceM8 přístup (zakázka jako „složka", nabídka a faktura jako dokumenty v ní) – viz otevřené otázky.

---

## 4. UX principy a vzory k převzetí (mobile-first, CZ řemeslník)

1. **Jedno hlavní tlačítko „+ Nový"** s volbou Nabídka / Faktura / Zakázka / Poptávka; zákazníka lze založit inline uvnitř formuláře (ne předem v jiné sekci).
2. **Zakázka jako složka.** Obrazovka zakázky ukazuje timeline: nabídka, termíny, fotky, faktury, platby. Navigace „odkud kam" zmizí (ServiceM8 job card, ProfiDeník).
3. **Automatické přechody stavů:** přijatá nabídka → vytvoří/aktivuje zakázku (ProfiDeník, ServiceM8); dokončená zakázka → nabídne „Vystavit fakturu" s předvyplněnými položkami z nabídky; záloha se automaticky odečte v konečné faktuře.
4. **Zákazník bez účtu – magic link.** Nabídka i faktura mají veřejnou stránku s unikátním tokenem (Fakturoid web faktura, Jobber Client Hub). Tlačítka *Přijmout* / *Odmítnout* / *Požádat o úpravu*; po přijetí potvrzení jménem (volitelně podpis prstem). Pro opakovaný přístup do portálu ověření e-mailem nebo posledními číslicemi telefonu (Jobber).
5. **Odeslání přes kanál, který řemeslník reálně používá:** SMS, WhatsApp/sdílení (Web Share API), e-mail. Nabídka = odkaz, PDF je příloha, ne hlavní nosič.
6. **„Zobrazeno" jako signál.** Notifikace „Pan Novák otevřel nabídku" (ProfiDeník, Tradify, Joist). Levné na implementaci, řemeslníci to milují.
7. **Faktura s QR platbou (SPAYD) vždy a zdarma**, ISDOC automaticky v příloze / ke stažení z webové faktury. Nedávat do vyššího tarifu – v ČR je to hygienický standard (Fakturoid ho má i v Zdarma).
8. **ARES lookup** při zadání IČO (zákazník i vlastní firma při onboardingu) – vyplní 80 % údajů.
9. **Onboarding < 5 minut:** IČO → ARES → bankovní účet → logo (přeskočitelné) → rovnou „Vytvořte první nabídku". Plátce DPH a číselné řady odvodit/nastavit default, upravit později.
10. **Položky „naposledy použité" a duplikace dokumentu** místo nutnosti budovat ceník předem. Ceník je pozdější funkce; recenze ServiceM8 výslovně chtějí „duplikovat zakázku jedním klikem".
11. **Velké dotykové cíle, jedna ruka, offline-tolerantní koncept.** KALKULite (rukavice), Vesta Work/Parťák (offline sync). MVP: aspoň lokální koncept, který se neztratí bez signálu.
12. **Fotky jako první-třídní občan zakázky:** fotit z obrazovky zakázky jedním tapem, automaticky časová značka (ProfiDeník watermark).
13. **Varianty v nabídce** (Tradify „quote options", Fergus verze): zákazník si vybere variantu A/B, akceptuje se jedna. Pro řemeslo velmi typické (levnější/dražší materiál). Lze odložit za MVP, ale doménový model na to připravit.
14. **Revize místo editace odeslaného dokumentu:** po odeslání se nabídka verzuje (Tradify, Fergus, ŘemeslníkPro), aby zákazník neviděl „posunutou" cenu bez stopy.
15. **Widget poptávky = jeden formulář → Poptávka v inboxu** s notifikací; víc formulářů/odkazů pro různé kanály (Jobber). Nutná antispam ochrana (Jobber komunita hlásí spam).

---

## 5. Anti-patterny

1. **Klíčová funkce v drahém tieru** – Fakturoid nabídky jen v Na maximum, Joist omezuje dokumenty a zamyká funkce, Tradify online přijetí až od Pro. Pro sólo řemeslníka musí být nabídka → faktura → QR → portál v základním tarifu.
2. **Cena za uživatele u malých týmů** – nejčastější stížnost na Jobber; Raynet a Tradify per-user. Lepší: firemní cena s balíčkem uživatelů (Vesta Work: cena za firmu), případně levný příplatek.
3. **Limit „počet zakázek měsíčně" jako hlavní metrika** – ServiceM8 to umí, ale uživatelé si stěžují na nepředvídatelné měsíce. Pro CZ trh spíš ne (ProfiDeník Start má limit 30 – zvážit, zda to není frustrující).
4. **Povinná sekvence kroků** (nutnost mít poptávku, aby šla nabídka, nebo nabídku, aby šla faktura).
5. **CRM-pipeline mentalita** (Raynet): fáze obchodu, pravděpodobnosti, aktivity – řemeslník to nepoužívá.
6. **Účet/heslo pro koncového zákazníka.**
7. **Mobilní aplikace jako ořezaná verze webu** (Housecall Pro stížnosti). U nás je mobil primární, desktop je rozšíření pro kancelář.
8. **Skryté „chytré" defaulty s dopadem na peníze** – Joist: faktura odeslaná s online platbou omylem. Důležité volby (záloha, platba kartou, DPH) zobrazovat explicitně na náhledu před odesláním.
9. **Nastavení před první hodnotou** – číselné řady, šablony, ceník, role… vše až po první odeslané nabídce.
10. **Beta bez exportu/zálohy** – ŘemeslníkPro sám doporučuje vlastní zálohu; u nás musí být export (ISDOC, CSV, PDF ZIP) od prvního dne, jinak nedůvěra.
11. **Licence na zařízení / desktop instalace** (Remesel) – neodpovídá práci v terénu.

---

## 6. Cenové benchmarky pro CZ

| Segment | Nástroje | Rozpětí (měs.) |
|---|---|---|
| Čistá fakturace (OSVČ) | Fakturoid, iDoklad, Vyfakturuj | 0 Kč (≤ 5 odběratelů) · 175–280 Kč běžný tarif · 476–750 Kč top |
| Řemeslnické all-in-one, sólo | ŘemeslníkPro, KALKULite, ProfiDeník Start | 149 Kč (zaváděcí) · 299 Kč · 599 Kč (s kalendářem/trasami) |
| Řemeslnické, tým/firma | Vesta Work, ProfiDeník Pro (+199 Kč/uživ.), KALKULite Profík | 458–1 199 Kč za firmu |
| Obecný CRM | Raynet | 449–1 199 Kč **za uživatele** |
| Zahraniční (pro srovnání) | Joist $12–32, ServiceM8 $29–149, Jobber $29–529, HCP $59–329, Tradify $47–61/uživ. | ≈ 280 – 12 000 Kč |

Běžné obchodní mechaniky: roční platba = 2 měsíce zdarma (KALKULite, Joist, Vesta, ŘemeslníkPro 1 měsíc), sleva pro nové IČO 50–80 % (Fakturoid, Vyfakturuj), trial 14–30 dní bez karty, free tarif s limitem 5 odběratelů (fakturační nástroje) nebo 10 aktivních zakázek (KALKULite).

**Doporučená kotva (návrh k diskusi):** Zdarma s limitem (např. 5 zákazníků nebo 3 dokumenty/měs.) · Sólo ~249–299 Kč · Tým (do 5 uživatelů) ~599–799 Kč za firmu · roční platba −2 měsíce. Nad 300 Kč pro sólo se začíná porovnávat s Fakturoidem + kalendářem zdarma.

---

## 7. Otevřené otázky pro product ownera

1. **Zakázka jako kontejner, nebo oddělené objekty?** Má být nabídka/faktura vždy uvnitř zakázky (ServiceM8 styl), nebo samostatné dokumenty s volitelnou vazbou (Jobber styl)? Ovlivňuje celý datový model a navigaci.
2. **Jsme fakturační nástroj, nebo nad ním?** Konkurujeme Fakturoidu (plnohodnotná fakturace, párování plateb, DPH přiznání), nebo nabízíme export/integraci do Fakturoidu/iDokladu/Pohody a fakturaci držíme jednoduchou?
3. **Plátce vs. neplátce DPH, přenesená daňová povinnost ve stavebnictví (§ 92e ZDPH)** – je v MVP? Pro stavební řemeslníky je to častý případ (?) a zásadně mění fakturu.
4. **Zálohové faktury a daňový doklad k přijaté platbě** – v MVP ano/ne?
5. **Rozsah zákaznického portálu:** jen dokumenty přes magic link, nebo i přehled všech zakázek zákazníka, komentáře, fotky průběhu (ProfiDeník deník přes PIN, Vesta sdílení průběhu)?
6. **Podpis zákazníka:** stačí „Přijímám" + jméno + IP/čas, nebo podpis prstem? Potřebujeme právní stanovisko k závaznosti.
7. **Nativní aplikace vs. PWA?** Konkurence v CZ je převážně web/PWA, iOS chybí (KALKULite, Vesta, ProfiDeník). Je PWA pro MVP přijatelná (notifikace na iOS, fotoaparát, offline)?
8. **Offline režim** – požadavek MVP, nebo „nice to have"?
9. **SMS odesílání** – placený kanál; zahrnout v ceně, kreditový systém, nebo jen sdílení přes telefon (zdarma)?
10. **Cenový model:** za firmu vs. za uživatele; free tarif ano/ne; limit na čem (zákazníci, dokumenty, zakázky)?
11. **Diferenciace:** co nabízíme navíc oproti ProfiDeníku/ŘemeslníkPro (oba už mají nabídka-odkaz-zakázka-faktura-QR)? Kandidáti: rychlost (první faktura < 2 min), hlas/AI vytváření nabídky (KALKULite ukazuje směr), veřejný profil s poptávkovým widgetem (u CZ konkurence jsme ho neviděli – ověřit), kvalita mobilního UX.
12. **Migrace stávajících uživatelů Remeslobotu** – jaké entity a stavy musí nový model umět importovat?
13. **Online platby kartou** (Stripe/GoPay/Comgate) u faktur – MVP, nebo stačí QR SPAYD?

---

## 8. Hlavní zdroje

- Fakturoid ceník: https://www.fakturoid.cz/cenik · ISDOC: https://www.fakturoid.cz/podpora/faktury/isdoc
- iDoklad ceník: https://www.idoklad.cz/cenik · Vyfakturuj ceník: https://www.vyfakturuj.cz/cenik/
- Raynet ceník: https://raynet.cz/cenik
- ProfiDeník: https://profidenik.cz/ · ŘemeslníkPro: https://portal.smartness.cz/home · KALKULite: https://www.kalkulite.cz/ · Vesta Work: https://vestawork.app/ · Apexloop: https://www.apexloop.io/cs/reseni/remeslnici/ · Chytré nástroje: https://chytrenastroje.cz/ · Remesel: https://www.remesel.cz/
- Jobber: https://www.getjobber.com/pricing/ · https://help.getjobber.com/en/articles/what-do-your-clients-see-in-client-hub/ · https://help.getjobber.com/en/articles/request-basics/
- Tradify: https://www.tradifyhq.com/pricing · https://help.tradifyhq.com/hc/en-us/articles/360016571573
- ServiceM8: https://www.servicem8.com/pricing · https://support.servicem8.com/questions/quotes/can-servicem8-allow-customers-to-approve-quotes-online
- Fergus: https://www.fergus.com/pricing · https://help.fergus.com/en/articles/10614319-quote-versions
- Housecall Pro: https://www.housecallpro.com/pricing/
- Joist: https://www.joist.com/pricing/ · recenze https://capterra.com/p/230138/Joist/reviews/
- Recenze Jobber: https://www.capterra.com/p/127994/Jobber/reviews/ · ServiceM8: https://capterra.com/p/110711/ServiceM8/reviews/
