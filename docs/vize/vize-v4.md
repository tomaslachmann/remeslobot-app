# Remeslobot: vize v4

> Verze 4, 31. 10. 2026; sekce 5 přepsaná 1. 11. 2026 podle uzavřeného UI researche a návrhu (`docs/design/bara/`). Nahrazuje v3 (`/Users/tomaslachmann/Downloads/vize.md`). Vznikla ze tří kol review (Claude), z druhého názoru (GPT) a z komentářů zakladatele.
> Technický stack tu není, s výjimkami: nativní aplikace iOS a Android v React Native od prvního dne (5.9); backend je přepis podle ADR 0001 na Laravel 13 + PostgreSQL (ADR 0010, přijato 31. 10.), starý PHP backend končí. Grilling vize v4 proběhl 31. 10. 2026, jeho rozhodnutí jsou zapracovaná a shrnutá v sekci 15. Rozhodnutí z grillingu jsou v `docs/grilling/rozhodnuti.md` (Q22 PWA tím padá, Q18 cena a Q21 fakturace se mění podle sekcí 9 a 3.4), ADR v `docs/adr/` a `docs/fable/adr-navrhy-v2/`. Soubor `research-log.md` neexistuje; podklady k trhu jsou v `docs/research/01-konkurence-a-ux.md` a v sekci 13 tohoto dokumentu.
> Upraveno 2. 11. 2026 podle ADR 0041–0043 (systém nad agentem, krystalizace strukturovaným výstupem, online aplikace): tiché hodiny a „mluvím jen já“ (3.2, 4.3, 5.6, U5), online (5), přepis jen na serveru (5.3, 10, 11, 13, 15), metry místo běžných metrů.
> Upraveno 4. 11. 2026 podle ADR 0044 (proaktivita je myšlení parťáka): poznámky ve 4, 4.1, 4.2, 4.3, 5.2, 5.7, 10, 11, 12 a 15.
> Co je označené *(ověřit)*, se nepodařilo potvrdit v primárním zdroji. Ověřená fakta mají v sekci 13 zdroj a datum.

---

## 0. Ústava

Osm vět, které platí pro každé rozhodnutí o produktu. Všechno ostatní v tomto dokumentu jsou hypotézy, které se smí změnit, když je realita vyvrátí.

1. **Software se neobsluhuje.** Řemeslník pracuje, mluví a rozhoduje. Nezapisuje.
2. **Realita je vstup.** Kalendář, poloha, fotky, platby, zprávy a čas jsou data. Ručně udržovaný stav je poslední možnost.
3. **Pozornost je hlavní rozhraní.** Parťák přinese jen to, co potřebuje rozhodnutí, a ostatní vyřídí sám. Klidný den je úspěch.
4. **Data tvrdá, rozhraní měkké.** Záznamy mají trvalou adresu a pevný tvar. Obrazovky se mění větou.
5. **AI navrhuje význam, pravidla rozhodují.** Model čte a píše. Ceny, termíny, sazby DPH a oprávnění vykonává deterministický kód.
6. **Každé tvrzení má původ.** 1 400 Kč → ceník. 6 h → příjezd a odjezd. Zaplaceno → banka. Bez původu není tvrzení, je otázka.
7. **Nejistota se neskrývá.** Co parťák neví, je šedé a ptá se. Nikdy nehádá u zákazníka.
8. **Člověk řídí míru autonomie.** Parťák si o víc říká, nikdy si ji nebere.

**Pozice:** provozní vrstva mezi živnostníkem a jeho zákazníky. Ne CRM ovládané AI.

**Jedna věta:** Remeslobot vede podnikání za tebe, zatímco ty děláš svou práci. Mluví s tvými zákazníky, hlídá peníze a papíry a ozve se jen tehdy, když potřebuje tvoje rozhodnutí.

**Mantra:** Pracuj. Mluv. Rozhoduj. Nezapisuj.

---

## 1. Pro koho

**Pro ty, kdo pracují rukama u zákazníka.** Instalatér, elektrikář, topenář, podlahář, malíř, sádrokartonář, servisák, zahradník. Jezdí, mají poptávku → domluvu → práci → doklad → platbu, zakázky za tisíce až desetitisíce, a v jednu chvíli nejvýš kolem osmi rozdělaných.

Sami na sebe, nebo s jedním až dvěma lidmi. Věk neřešíme.

**První pilot: podlahář** (tchán zakladatele, design partner č. 1, zdarma). Dalších 9 platících z jeho sítě: podlaháři, prodejna podlah, kolegové ze staveb. Podlahář je dobrý test, že produkt není instalatérský hardcode: ceny za m² a metr, zaměření před nabídkou, výpočet plochy z řeči (po pilotu, další modul vět).

**Zatím ne:** kadeřnice, masérky, kosmetičky. Mají jiný provozní model (rezervace, telefon, desítky lidí denně, bez faktur). Dostanou jiného parťáka ve fázi 4. Firmy s dispečinkem, sklady a účtárnou: mimo.

**Pro koho ne nikdy:** kdo chce mít pod kontrolou každé políčko; kdo nechce, aby za něj kdokoli mluvil se zákazníky.

Liší se tři věci a nastaví se v onboardingu rozhovorem: ceník nebo sazba; kde se potkáváme; na co se zeptat před termínem.

---

## 2. Proč teď a proč my

- **„Faktura jednou větou“ je komodita.** Fakturoid má MCP server od dubna 2026 a fakturaci z chatu zdarma, Doklad.ai nabízí fakturaci zdarma s AI (sekce 13). Na úrovni feature se nedá vyhrát. Vyhrává se tvarem produktu.
- **AI recepční pro řemeslníky v zahraničí existuje.** Jobber Receptionist (hovory, SMS, booking, přesměrování vlastního čísla), Housecall Pro CSR AI (placený doplněk bez zveřejněné ceny), ServiceM8 Phone Agent (režimy po pracovní době / hlasová schránka, Connect Plus a Unlimited). Všechny anglicky, pro USA, Kanadu, Austrálii. Potvrzují směr. Nikdo z nich nemluví česky, nezná ARES, QR platbu ani § 92e.
- **V Česku nikdo nedělá parťáka, který mluví se zákazníkem.** KALKULite má diktát, ProfiDeník a ŘemeslníkPro mají nabídku a fakturu. Nikdo nemá třetího účastníka v rozhovoru.
- **Máme doménový model, ne hotový kód.** CONTEXT.md a ADR popisují zakázky, nabídky, faktury s číselnými řadami, portál, platby a kalendář. Backend se přepisuje (ADR 0001, 0010); ze starého kódu se přebírají jen ověřené kusy: ISDOC, QR platba, ARES, texty. Staré rozhraní končí celé.

Moat není koncept. Moat je čeština, lokální kanály, lokální doklady a důvěra, která roste po krocích.

---

## 3. Čtyři věci, které tvoří produkt

### 3.1 Výloha: odkaz, číslo, adresa

Při onboardingu dostane řemeslník:

| | Co | K čemu |
|---|---|---|
| **Odkaz** | `remeslobot.cz/franta` | Google profil, Firmy.cz, Instagram, dodávka, vizitka |
| **Adresa** | `franta@remeslobot.cz` | poptávky mailem; odpovědi vždy odsud |
| **Telefon** | Franta si nechá svoje číslo. Když hovor nevezme, převezme ho parťák. | přesměrování nepřijatých hovorů na parťákovu linku (VoIP), omezené minuty |

**Do soukromí nelezeme.** Parťák nečte Frantovy SMS, hovory ani maily. Dostane vlastní kanály. Telefon: parťák bere jen nepřijaté hovory a z nich jen ty od neznámých čísel a od lidí ze šuplíku. Oprávnění ke kontaktům je v MVP. **Soukromé a pracovní se rozlišuje jen podle čísla, nikdy podle jména:** číslo v kontaktech a ne v šuplíku = soukromé („Franta vám zavolá zpátky“, bez rozhovoru); číslo v šuplíku = zákazník, i když je i v kontaktech. Když je člověk soukromý i zákazník (tchán si objedná podlahu), parťák se jednou zeptá, jestli od něj brát hovory. Neznámé číslo: „Voláte kvůli práci, nebo Frantovi osobně?“

Co se stane, když zákazník otevře odkaz: jedna obrazovka. Nahoře Franta (fotka, obor, město, pár posledních prací), pod tím rozhovor, kde už je první zpráva:

> **Bára:** Dobrý den, jsem Bára, digitální asistentka instalatéra Franty Nováka. Jsem AI, Franta je teď na montáži, ale můžu vám hned pomoct. S čím potřebujete poradit?
> [ Mám problém, potřebuju opravu ] [ Chci nabídku na větší práci ] [ Kdy má Franta čas ] [ Radši zavolám ]

**Jméno.** Parťák má jméno, které si řemeslník vybere (výchozí bez jména: „digitální parťák Franty“). Jméno má psychologický efekt: „Čau Báro, vyřídilas dneska něco?“ Vůči zákazníkovi vždy s „digitální“ a „jsem AI“; nikdy nezní jako skutečný kolega.

Parťák se doptá (fotka, naléhavost, kde), řekne cenu **jen z potvrzeného ceníku**, nabídne dva termíny **jen z kalendáře**, vezme kontakt, pošle potvrzení.

**Cena, když je potřeba zaměření.** Parťák řekne sazbu s jednotkou („pokládka vinylu od 350 Kč/m², přesná cena po zaměření“). Když zákazník uvede plochu, spočítá **orientační rozpětí** a výslovně řekne „orientačně“ („20 m² vinylu orientačně 7–9 tisíc za práci, materiál podle výběru“). Rozpětí se počítá jen z položek, které řemeslník potvrdil. Termín má dva typy: **zaměření** (krátké okno, parťák ho smí rezervovat podle scénáře) a **práce**. Když zákazník zavolá a Franta nevezme, parťák hovor převezme, udělá totéž hlasem a Frantovi pošle shrnutí.

**Scénář, ne mantinely.** Ve výloze parťák mluví podle scénáře. Scénář je kód: otázky z onboardingu, řádky ceníku, volné sloty kalendáře, šablona potvrzení. Model scénář vyslovuje, nerozhoduje. Cokoli mimo scénář („a sleva?“, „stihnete to do pátku?“, reklamace, „Franta říkal 50 %“) má jedinou možnou akci: „Tohle vám radši řekne Franta sám, napíšu mu to.“ Termín z kalendáře je ve scénáři rezervace, kterou Franta potvrdí, a zákazník to vidí. **Rytmus, když Franta mlčí:** hned bublina a push; v 17:00 druhý push; 20:00 poslední připomínka dne; ráno v 7:00 push Frantovi a v 8:00 (tiché hodiny) zákazníkovi „ještě potvrzuji, ozvu se do poledne“; ve 12:00 bez potvrzení se slot uvolní a zákazník dostane omluvu a další termín. Mlčení nikdy neznamená souhlas.

**Průkazka.** Parťák je AI a říká to v první větě každého kanálu, v hovoru hned v úvodní větě. Zvuk hovoru se neukládá, jen přepis (zakladatel 12. 11. 2026: „Neukládat zvuk (Recommended)“; výjimkou je dev režim kvůli evalům a ladění, ADR 0036). Každá zpráva nese „Frantův parťák · AI · Remeslobot“. Není to drobné písmo, je to identita: zákazník mluví s něčím, co nikdy nezapomene a vždy řekne, co neví.

### 3.2 Vztah se zákazníkem je rozhovor se třemi účastníky

Základní jednotka není zakázka, je **vztah**: Novák, se kterým Franta dělal koupelnu v roce 2026 a WC v roce 2027. Uvnitř vztahu jsou **epizody** (zakázky). Všechno z jednoho člověka je jedno vlákno: řemeslník, zákazník, parťák.

- Zákazník píše kamkoli: výloha, mail parťáka, hovor, později WhatsApp. Všechno padá do jeho vlákna.
- **Nabídka je zpráva ve vlákně** s PDF, zákazník ji potvrdí odpovědí nebo ťuknutím. Faktura taky. Termín taky. Fotka taky. Platba QR kódem taky.
- Parťák mluví viditelně, jako účastník. Franta mluví hlasem nebo textem a parťák z toho vyvozuje záznamy.
- „S paní Horákovou mluvím jen já“: parťák za Frantu neodpovídá. Zákazník dostane jen předání („Tohle vám řekne Franta sám, napíšu mu to.“), v hovoru ho parťák vysloví a vezme vzkaz; odpověď jde Frantovi jako návrh (ADR 0041).
- **Přepošli parťákovi.** Zákazník, který píše na Frantovo staré číslo nebo mail, se do vlákna dostane sdílením ze SMS, WhatsAppu nebo Mailu (dvě ťuknutí). Parťák odpoví ze své adresy a dopíše „příště pište sem“.
- **Stejný Novák?** Párovat se smí jen přesnou shodou telefonu nebo mailu. Dva „Petr Novák“ s různými čísly jsou dva lidé. Jméno a adresa jsou jen podklad pro návrh: „Vypadá to jako stejný Novák. Sloučit?“ Nikdy automaticky.

Vlákno je **pohled na záznamy**, ne nový agregát. Zakázka zůstává agregátem v doméně (ADR 0002), zprávy a události na ni odkazují. CRM říká „založ záznam, pak komunikuj“. Tohle říká „komunikuj, záznam vznikne“.

### 3.3 Den se píše sám

Franta nic nezadává. Parťák **rekonstruuje den** ze signálů, které aplikace dostane se souhlasem, a večer ho předloží ke kontrole.

| Signál | Jak | Co z toho | Původ tvrzení |
|---|---|---|---|
| Příjezd / odjezd | Geofence jen kolem adres zakázek s termínem dnes ± 2 h; mimo tato okna poloha vypnutá | „U Nováků 8:10–14:20“ → 6 h | geofence |
| Fotky | Foťák v aplikaci; „Sdílet do Remeslobota“; volitelně čtení galerie (čas + GPS) při otevření | Fotka 11:40 u Nováků → k zakázce | fotka |
| Kalendář | Standardní oprávnění, čtení i zápis | Volné termíny, plán, pořadí podle trasy | kalendář |
| Hovory | Jen nepřijaté, přesměrované na parťáka; jen přepis, zvuk se neukládá | „Volala Kučerová, koupelna, úterý 9“ | hovor |
| Platby | Otevřené bankovnictví (PSD2), jen čtení | „Novák zaplatil 10 000“ → spárováno | banka |
| Hlas | Franta sám: mikrofon v liště, widget nebo Action button (otevřou parťáka v poslechu), diktovaná odpověď v oznámení (5.4) | Cokoli | Franta |

Večer: 3–5 karet. „Byl jsi 6 h u Nováků, 4 fotky, hovor s Kučerovou. Sedí?“ Když signál chybí, parťák se zeptá: „Kde jsi dneska byl?“

**Důvěra po krocích.** Poloha a galerie jsou oprávnění, která řemeslník odmítne, dokud parťákovi nevěří. Nejdřív musí parťák něco dokázat ve výloze a ve vlákně. Pak: „Když mi dovolíš polohu u zakázek, zapíšu ti hodiny sám.“ Přihrádka „Co udělala Bára“ v šuplíku ukazuje každý polohový záznam, který parťák použil. Kdy se parťák na který přístup zeptá, je v 5.8.

### 3.4 Šuplík: doklady jsou navždy

Všechno, co existuje, je záznam v šuplíku: zákazník, zakázka, nabídka, faktura, platba, zpráva, fotka, termín, pravidlo, návrh, událost, složení. Čtyři vlastnosti zůstávají: **trvalá adresa, neměnnost, dohledatelnost, patří řemeslníkovi.**

Šuplík 2027 není tabulka s filtry. Má devět pevných přihrádek, jejichž pořadí se nikdy samo nemění (5.7), a čtyři tvary:

1. **Zeptej se paměti.** Lišta „Zeptej se Báry“ dole na každé obrazovce, textem i hlasem: „faktury Nováka za letošek“, „co jsem dělal v Dejvicích v září“, „kdo mi dluží“. Model odpověď nevyrábí, **sestaví dotaz**. Výsledek jsou vždy skutečné záznamy s trvalou adresou a jedna věta, která je cituje. „Ulož si to“ udělá z otázky uložený pohled, který parťák podá na požádání („Kdo mi dluží“). Tím filtry existují, ale jako uložené věty; přihrádky šuplíku se tím nemění.
2. **Stopa člověka.** Přihrádky Dny a Lidé sahají na roky: každý den shrnutý jednou větou, u každého člověka kapitoly zakázek, a na ťuknutí jeho místnost (5.6).
3. **Pečeť.** Každý vystavený doklad nese viditelnou pečeť: číslo z řady, datum, otisk a větu „Tohle se už nemění“. Oprava je dobropis jako nová zpráva ve vlákně (ADR 0003). Výmaz zákazníka (GDPR) anonymizuje vlákno; doklady s pečetí zůstávají 10 let *(ověřit: zákon o DPH, § 35)*.
4. **Účetní okno.** Účetní nedostane aplikaci řemeslníka. Dostane vlastní odkaz (stejný mechanismus jako portál zákazníka, ADR 0021), kde měsíčně přistane balík (PDF, ISDOC, CSV) a kde má vlastní „zeptej se paměti“ nad doklady. **Tabulky jsou tady.** Účetní je kancelář, řemeslník je dílna.

**Odnes si to.** Jedno tlačítko, celý šuplík jako ZIP (PDF, ISDOC, JSON, média), kdykoli, bez podmínek.

**Faktura není obrazovka.** Fakturace je naše (číselné řady, § 92e, dobropis, ISDOC, existuje v kódu). Fakturoid a iDoklad jsou cíl exportu z účetního okna, ne vystavovatel.

Prodejní věta: *„Rozhraní je, jaké si řekneš. Doklady jsou navždy.“*

---

## 4. Parťák hlídá

> *Upřesněno 4. 11. 2026 (ADR 0044, nahrazuje ADR 0032):* proaktivita není katalog pravidel (signál → podmínka → akce) v kódu ani v datech. Bára se nad věcí zamyslí v myslícím tahu a sama vyhodnotí, kdy se ozvat a kdy ne; kód drží jen pevné hranice, lhůty a časovače agregátů, adresáta, kanál, částky, časy a tvrzení, čtyři druhy dohod vynucené kódem a stráže ceny a frekvence. Pravidla řemeslníka jsou dohody a zametač nahrazuje porada ráno a večer. Text sekce níž je původní znění vize.

Parťák nečeká na pokyn. Sleduje, co se reálně děje, a hýbe věcmi dopředu. Spouštěče vycházejí ze signálů a událostí (kalendář, geofence, fotky, platby, zprávy, čas), ne z ručně udržovaných stavů.

**Pravidla nejsou v kódu, jsou to data každého uživatele.** Nechceme přidávat další a další pravidla natvrdo. Kód zná jen stavební kameny:

- **signál** (událost, uplynulý čas, stav),
- **podmínka** (a ověření reality),
- **akce** (navrhni Frantovi, napiš zákazníkovi, připomeň),
- **úroveň autonomie** (4.2),
- **ochrany** (4.3).

Konkrétní pravidlo je záznam v šuplíku daného řemeslníka („Nabídky urguj po 5 dnech“, „Tchánovi nikdy nepřipomínej“). Vzniká třemi cestami:

1. **ze šablony oboru** při onboardingu (tabulka 4.1 jsou výchozí šablony, ne kód),
2. **z věty řemeslníka**: model větu převede na pravidlo, řemeslník ho potvrdí,
3. **z návrhu parťáka**: „Všimla jsem si, že Dvořákovi voláš po týdnu ticha. Mám to hlídat?“

Potvrzené pravidlo běží deterministicky a jde otestovat.

**Zametač.** Jednou denně model projde, co žádné pravidlo nepokrývá (vlákna, faktury, kalendář), a navrhne jednorázovou bublinu, vždy jen „vždy se zeptej“. Když řemeslník stejný typ návrhu třikrát přijme, parťák nabídne udělat z něj trvalé pravidlo.

**Tvrdé hranice nad každým pravidlem**, žádné pravidlo ani zametač je nepřebije: sleva, storno, vystavení dokladu, eskalace dluhu, cokoli mimo scénář vůči zákazníkovi, tiché hodiny, strop zpráv zákazníkovi.

Technicky je to Hlídač z ADR 0027, rozšířený o pravidla jako data (ADR k napsání).

### 4.1 Výchozí šablony pravidel

> *Upřesněno 4. 11. 2026 (ADR 0044):* tabulka je dnes seznam toho, co Bára hlídá, ne pravidla v kódu ani v datech.

| Šablona | Signál | Co parťák navrhne nebo udělá | Výchozí úroveň | Ověření reality (aby nepřipomínal zbytečně) |
|---|---|---|---|---|
| **Hotovo, nevyfakturováno** | odjezd z poslední zakázky s termínem (geofence) nebo fotka „po“ nebo Frantova hlasovka „hotovo“, a do 24 h není doklad | „U Nováků jsi skončil ve čtvrtek. Fakturu jsem připravil z nabídky, pošlu?“ | vždy se zeptej | existuje doklad k epizodě; epizoda není zrušená; termín nebyl jen obhlídka |
| **Rezervace bez potvrzení** | parťák rezervoval termín, Franta nepotvrdil | rytmus podle 3.1, po 24 h uvolnit slot a omluvit se zákazníkovi | připomínky Frantovi: dělej sám; omluva zákazníkovi: udělej a dej vědět | rezervace trvá; Franta ji mezitím nepotvrdil ani nezrušil |
| **Faktura po splatnosti** | splatnost + 3 dny, bez platby | 1. připomínka milá; +7 dní důraznější; +14 dní návrh dalšího kroku Frantovi (zavolat, splátky, nic) | 1. připomínka: udělej a dej vědět (po zaučení dělej sám); eskalace 2 a 3: vždy se zeptej | v MVP bez banky: před každou připomínkou se zeptá Franty „Novák zaplatil? [ano] [ne, připomeň]“; později banka; dobropis; zákazník ve vlákně napsal, že zaplatil → nejdřív ověří |
| **Platba přišla** | banka: částka a VS sedí | spáruje, napíše Frantovi, zákazníkovi poděkuje | dělej sám (párování), udělej a dej vědět (poděkování) | částka odpovídá; nejednoznačné → zeptá se |
| **Nabídka bez reakce** | otevřená 3 dny bez odpovědi / neotevřená 5 dní | follow-up zákazníkovi ve vlákně, jedna věta, nabídka termínu | udělej a dej vědět | zákazník mezitím nenapsal; nabídka není nahrazená novou revizí; epizoda není ztracená |
| **Zákazník napsal, nikdo neodpověděl** | zpráva od zákazníka bez odpovědi 2 h v pracovní době | odpoví podle scénáře, nebo Frantovi: „Novák se ptá na X, co mu mám říct?“ | podle scénáře dělej sám; mimo scénář vždy se zeptej | zpráva ještě bez odpovědi; vlákno není v režimu „mluvím jen já“ |
| **Rozpracované bez pohybu** | epizoda bez události 10 dní | „Dvořák: čekáme na něj, nebo to umřelo?“ [ čekáme ] [ ztraceno ] | vždy se zeptej (jen Frantovi) | žádná událost v epizodě ani ve vlákně |
| **Termín zítra bez potvrzení** | termín v kalendáři, zákazník nepotvrdil | zákazníkovi: „Zítra v 8:00 u vás, platí?“; Frantovi ráno „Dnes“ s materiálem z nabídky | udělej a dej vědět | termín trvá; zákazník nepotvrdil jinak |
| **Poptávka bez rozhodnutí** | nová poptávka 24 h bez Frantovy reakce | otázka Frantovi: „Kučerová čeká od včera“ | vždy se zeptej | poptávka nepřijatá ani neodmítnutá |
| **Servisní opakování** | rok od servisu kotle, revize s lhůtou (fáze 3) | zákazníkovi nabídka termínu | vždy se zeptej, nikdy automaticky | souhlas podle § 7 zákona 480/2004 Sb. (sekce 13); zákazník neodmítl |
| **Sezónní připomenutí** | sezóna a stáří poslední práce (fáze 4) | kampaň starým zákazníkům | vždy se zeptej, hromadně nikdy | totéž; označení „obchodní sdělení“; odhlášení v každé zprávě |

### 4.2 Napojení na důvěru

> *Upřesněno 4. 11. 2026 (ADR 0044):* samostatnost je po oblastech (termíny, peníze, zprávy) na třech úrovních, ne na každé pravidlo zvlášť; o vyšší si Bára řekne s důkazem. Samovypnutí po třech zahozených krocích platí jen pro volné věty: zakladatel zvolil možnost „Jen volné věty (Doporučeno)“ s popisem „Samo se vypíná jen dohoda, kterou následuje model (volná věta). Čtyři vynucené druhy (nikdy nezahajuj, samostatnost, okno zpráv, čas porad) se nikdy samy nevypnou; Bára se může jen zeptat v poradě.“ Opačně: po třech stejných pokynech Bára navrhne dohodu a řemeslník ji potvrdí, nebo zruší (#433).

Tři úrovně na každé pravidlo zvlášť: **vždy se zeptej / udělej a dej vědět / dělej sám.** Parťák si o víc říká sám: „Posledních 15 prvních připomínek jsi schválil beze změny. Mám je posílat sám?“ Pravidlo zahozené třikrát v řadě se samo vypne a řekne to.

**Může časem běžet samo:** párování plateb, první připomínka, follow-up nabídky, potvrzení termínu, odpovědi podle scénáře.
**Nikdy samo:** eskalace dluhu (2. a 3. stupeň), storno, sleva, vystavení dokladu, cokoli mimo scénář, servisní a sezónní zprávy.

**Průběžné učení.**
- **Učí se sám (měkké věci):** tón a formulace, kdy se ptát, co spojit do jedné zprávy, Frantova slova a zkratky („kolínko“ = položka X), kdy má klid.
- **Jen návrh a potvrzení (tvrdé věci):** ceny („Posledních 5 faktur jsi pokládku účtoval 380, v ceníku je 350. Změnit?“), nové nebo změněné pravidlo vůči zákazníkovi, vyšší autonomie, cokoli, co se k zákazníkovi dostane jinak než dosud.
- Všechno naučené je vidět v Dohodách (oddíl „Co se naučila“, 5.7) a jde vrátit větou („tohle zapomeň“).

**Učení napříč uživateli.** Šablony oborů se zlepšují z agregovaných, anonymních vzorců chování (časování, typy pravidel, míra schválení), s možností vypnout. **Ceny, zákazníci a texty nikdy neopustí šuplík svého řemeslníka.** Musí to stát ve smlouvě o zpracování.

### 4.3 Ochrany

> *Upřesněno 4. 11. 2026 (ADR 0044):* pravidla ticha a test ticha zůstávají jako stráže v kódu nad myšlením parťáka, ne jako pravidla v datech; „pravidlo řemeslníka“ je dohoda. Klíč cooldownu (dvojice epizoda, pravidlo) po ADR 0044 určí #196 a #198.

- Jedna připomínka na kanál a událost; cooldown 3 dny na dvojici (epizoda, pravidlo); nejvýš dvakrát.
- Tiché hodiny: zprávy, které parťák zahajuje sám (urgence, připomínky, Hlídač), jen 8–18 v pracovní dny; odpověď zákazníkovi, který napsal nebo volá první, odejde hned v kterémkoli kanálu (mail a SMS dál s oknem na vrácení). Frantovi nic mimo jeho pracovní dobu.
- Denní strop 5 karet; přebytek podle priority: termín → peníze → prodej → pořádek.
- „S paní Horákovou mluvím jen já“: zákazník dostane jen předání (v hovoru se vzkazem) a odpovědi jdou Frantovi jako návrhy (3.2).
- Tón je pravidlo řemeslníka („tykám“, „nikdy ‚upomínka‘, vždy ‚připomínka‘“), učí se z jeho oprav.
- Deník: každý návrh, odeslání i zahození je záznam v šuplíku s původem.
- Test ticha v CI (ADR 0027): simulace 90 dní, OSVČ nejvýš 1,2 karty denně a nejméně 40 % dní prázdných.

### 4.4 Co z toho je v kódu

Nic. Backend se přepisuje (ADR 0001, 0010) a staré PHP končí, včetně cronu `send_invoice_reminders.php`, který posílal šablonu bez schválení (odporuje ADR 0007). Z dokumentace zůstává doménový model, na kterém Hlídač stojí: splatnost faktury, Platba se zdrojem (ADR 0004), stavy zakázky s událostmi (ADR 0002), Hlídač (ADR 0027, navržený, nerealizovaný).

---

## 5. Rozhraní: aplikace je člověk

> UI research a návrh jsou uzavřené (1. 11. 2026). Podklady: `docs/vize/ui-podklady.md` (hlavní myšlenka, chvíle dne, šuplík), `docs/vize/ui-chybi.md` (doplňky A–E, rozhodnutí 1. 11. a úpravy podle technického researche), research `docs/research/03-ui-plocha-pozornosti.md` a `docs/research/04-rn-nativni-plochy.md`, export návrhu `docs/design/bara/Remeslobot - Bára.dc.html`. Tahle sekce popisuje principy a chování. Vzhled (barvy, písmo, velikosti, komponenty) je jen v návrhu.

**Řemeslník nemá aplikaci na zakázky. Má asistentku.** Bára (pracovní jméno z návrhu; jméno si volí řemeslník, 3.1) za něj mluví se zákazníky, hlídá peníze a papíry a ozve se, když potřebuje jeho rozhodnutí. Každá obrazovka je rozhovor s ní. Jediná výjimka je šuplík (5.7), kam se řemeslník podívá sám, bez ptaní.

**Co v rozhraní není:** menu a záložky, dashboard, seznam jako hlavní obrazovka, kruhy a jiné prostorové mapy lidí (v testech působily matoucí), formuláře, obrazovka nastavení (výjimka: Účet a předplatné, které vyžadují obchody s aplikacemi a zákon), chatbot s prázdným polem, které čeká na otázku. Jsou to designové hypotézy, ne filozofie: každá má právo zemřít, když ji pilot vyvrátí. Ústava zůstává.

**Pravidla pro celé rozhraní:**
- **Stabilita před adaptivitou.** Co je jednou na nějakém místě, tam zůstane. Rozhraní se samo nepřeskupuje a mění se jen větou řemeslníka („Báro, mluv stručněji“); změna je záznam Složení (3.4). Když si Bára všimne, že Franta něco opakovaně hledá, navrhne to. Za zády nic nemění.
- **Původ u všeho.** U čísla, termínu i stavu je vidět, odkud je: z ceníku, z hlasovky v 11:40, „řekl jsi 9:14“, banka.
- **Ťukni a řekni.** Věci, které Bára podá (faktura, nabídka, termín, seznam), nemají vlastní ovládání ani formulář. Řemeslník ťukne na část a řekne, co změnit, nebo opraví číslo na místě.
- **Jedna lišta dole na každé obrazovce:** „Zeptej se Báry“ s mikrofonem, textem a foťákem. Pod palcem a v rukavicích.
- **Žádná funkce jen gestem.** Tažení a dlouhé podržení mají vždy viditelnou alternativu.
- **Jedna ruka, rukavice, slunce, hluk, sklep bez signálu.** Aplikace je online (ADR 0043). Bez signálu ukáže poslední data a řekne „nejsi online“; schvalování a diktát počkají na signál a nic se neztratí, protože návrhy žijí na serveru. Zákazníky Bára mezitím obsluhuje dál: hovory, výloha i mail běží na serveru.
- **Velké systémové písmo a čtečka obrazovky** nesmí nic rozbít. Hlas je pro tuhle skupinu hlavní cesta, ne doplněk.
- **Žádné herní prvky** (série dní, body, odměny). Návrat do aplikace drží rutina dne (5.5) a viditelná práce Báry.

### 5.1 Bára mluví první

Chatbot čeká na otázku. Bára začíná sama: ráno přehledem dne, po návštěvě otázkou, jak to dopadlo, a po otevření aplikace jednou větou o tom, co se změnilo od minula („Mezitím ti Horáková potvrdila středu a Novák zaplatil. Mám na tebe jednu věc.“). Pak řeší, co potřebuje.

- **Dávkuje.** Vybere důležité, věci k jednomu člověku spojí, zbytek nabídne jednou větou („a pár drobností, chceš je?“).
- **Podává věci do ruky.** Neodpovídá odstavcem, ale blokem: faktura, nabídka, termín, zaměření, nákupní seznam. Na blok jde ťuknout, upravit ho, nebo odpovědět „jo“.
- **Ví, kdy mlčet.** Ozve se ve chvíli, kdy to podle kalendáře a rutiny dává smysl, ne pokaždé, když se něco stane.
- **Hlas a text jsou rovnocenné.** Mluví se tam, kde je to přirozené (stavba, auto), píše tam, kde by mluvení bylo trapné (veřejnost, první spuštění). Bára odpovídá stejným kanálem; nahlas mluví jen tehdy, když začal řemeslník, nebo v autě. Obrazovka s nekonečnou historií chatu není (Q21, 5.5).
- **Identita.** Bára je abstraktní značka, ne realistická tvář ani postavička, a vždy je vidět, že je AI. Povaha věcná a kolegiální: tyká řemeslníkovi, zákazníkům vyká, mluví krátce, nikdy nepodlézá. Povahu jde změnit větou.
- **Když neví nebo se splete.** Když neví, řekne to a zeptá se jen na to, co chybí; peníze nikdy nepotvrdí sama. Když se splete, omluví se, řekne co a proč, připraví opravu ke schválení a zapíše si poučení do Dohod (5.7). Odeslanou zprávu jde krátce vrátit (6).

### 5.2 Tři typy zpráv

> *Upřesněno 4. 11. 2026 (ADR 0044):* stopa po jednání z myšlení říká proč: podnět, dohodu a rozhodnutí s důvodem (#197), ne vždy „podle jakého pravidla“.

Každá Bářina zpráva, která něco chce, je jednoho ze tří typů, v rozhovoru i v oznámení na zamčené obrazovce:

| Typ | Co chce | Co se s ní dá dělat |
|---|---|---|
| **Oznámení** | nic, jen informuje („Malý zaplatil 4 800 Kč“) | přečíst; ťuknutím otevřít rozhovor u té věci |
| **Otázka** | odpověď („Mám Dvořákovi nabídnout 1. prosince?“) | navrhované odpovědi, vlastní odpověď hlasem nebo textem |
| **Schválení** | souhlas, typicky peníze nebo něco pro zákazníka | náhled toho, co odejde a komu; Schválit |

Typy musí jít od sebe poznat na první pohled a schválení je nejvýraznější. Hlavní tlačítko má jen schválení.

- **Mlčení není souhlas.** Otázka se připomene jednou po 2 hodinách, pak už jen ve večerní uzávěrce. Schválení nevyprší a samo neodejde; po 24 h se Bára zeptá, jestli ho zrušit. Oznámení se neopakuje. Rezervace bez potvrzení má vlastní rytmus (3.1).
- **Vyřízená věc nezmizí potichu.** Zanechá stopu ve dni („Novák · faktura odeslána · 14:02“). Když Bára jednala sama podle Dohod, stopa říká podle jakého pravidla a jde ji vrátit.

### 5.3 Řeč, která krystalizuje

Ťukneš na mikrofon a mluvíš: *„Horáková, hodina a půl, baterie čtrnáct set, fakturuj.“* Zatímco mluvíš, v rozhovoru vzniká blok: Horáková, „1,5 h × 650“, „baterie 1 400“, „faktura 2 375 Kč“. Domluvíš a zbývá schválit. Faktura mění, co zákazník platí, takže schválení potvrdí obličej (5.4).

Po pilotu, jako další moduly vět, stejně vzniká zaměření na místě („obývák pět dvacet krát čtyři, chodba tři krát jedna dvacet“ → výměra s plochami a metry lišt; z něj jedním potvrzením nabídka a materiál do Zápisníku) a odpověď po návštěvě („dvacet dva metrů vinyl, lišty, pošli jí nabídku“ → rozpracovaná nabídka). Rozhovor u zákazníka Bára nikdy neposlouchá ani nenahrává.

**Jak se nepřestane věřit tomu, co vidíš (monotónní rozhraní):**
- Blok má **sloty** (kdo, co, kolik, celkem). Slot se nejdřív ukáže jako kandidát, viditelně nejistý, a ztuhne, když ho další kus řeči nezmění.
- Ztuhlý slot se mění jen **explicitní opravou** („teda dvě hodiny“, „ne Horák, Horáková“). Oprava nahradí jen ten jeden slot a ukáže to. Nic jiného nebliká. Model nikdy sám nepřepisuje, co už ztuhlo.
- Co parťák nepochopil, zůstane označené jako nejasné a po domluvení se zeptá jen na to („chodba: jedna dvacet, nebo dvacet?“).

**Architektura na úrovni principu (online, přepis na serveru, ADR 0042):**
- **V telefonu:** mikrofon a zobrazení, nic víc. Audio jde přes tenkou Node bránu (Laravel na php-fpm dlouhé WebSockety neudrží) na serverový přepis a přepis je vidět hned.
- **Na serveru:** na každé pauze v řeči dostane model dosavadní přepis a předchozí blok a vrátí jen změny slotů ve strukturovaném tvaru. Co ztuhlo, hlídá deterministický kód v Laravelu: ztuhlý slot změní jen výslovná oprava, kterou model doloží místem v přepisu. Ceny model nevyrábí, vrací položku ceníku a množství. Žádný ručně psaný parser češtiny.
- Celkem, DPH sazba, DUZP a § 92e se počítají deterministicky z ceníku a profilu. Nikdy z řeči.
- Když firma přečerpá rozpočet nebo je diktát dlouhý, živost se vypne a blok vznikne až po domluvení (stejný kód bez oken).

Rozpoznávání řeči v telefonu se nepoužívá (rozhodnuto 2. 11. 2026): jedna cesta znamená jedny testy a jména a položky ceníku jako nápovědu pro přepis umí jen server. Providera přepisu vybere spike na vlastních nahrávkách (13).

### 5.4 Zamčená obrazovka: hlavní místo rozhodnutí

Většina rozhodnutí padne v oznámení na zamčené obrazovce, bez otevření aplikace: „Volala Horáková, vzala jsem to za tebe. Chce zaměření ve čtvrtek ve 14:00. Beru?“

- **Bez peněz jedno ťuknutí.** Odpověď na otázku, návrh nebo potvrzení termínu, zpráva zákazníkovi bez peněz, upomínka k už vystavené faktuře (částku nemění), připomínky a nákup: tlačítkem, nebo nadiktovaným textem do odpovědi v oznámení. Systém umí do oznámení jen diktovaný text, ne nahrávku.
- **Peníze s ověřením.** Obličej (na Androidu otisk nebo PIN) je potřeba, když akce vytvoří nebo změní částku, kterou zákazník platí, nebo když nejde vrátit: vystavení a odeslání faktury, dobropis, nabídka s cenou, sleva, změna ceníku, víc samostatnosti u peněz, smazání čehokoli. Průběh: ťuknutí na Schválit → telefon na okamžik ukáže jen **krátký potvrzovací list** (komu, co odejde, částka) → Face ID → list zmizí a telefon zůstane na zamčené obrazovce. Celá aplikace se neotevře. Když řemeslník u faktury řekne hlasem „jo, pošli“, Bára odpoví „Na tohle potřebuju tvůj obličej“ a ověření vyvolá sama. Ověření bez jakéhokoli okna aplikace platformy neumí (`docs/research/04-rn-nativni-plochy.md`, 2b).
- **Další zastávka** visí na zamčené obrazovce celý den a přepíná se sama (iOS živá aktivita, Android trvalá notifikace). Na Androidu jde odsunout a Bára ji ten den znovu neukáže.
- **Seskupení.** Víc věcí najednou přijde jako jedna skupina se shrnutím, aby telefon nebzučel třikrát.

**Cesty do Báry mimo aplikaci.** Většina drobností vzniká, když aplikace není otevřená:
- **Sdílet › Bára** ze systémového sdílení: fotka, PDF, SMS nebo e-mail od zákazníka („Přepošli parťákovi“, 3.2). Bára se zeptá jen na to, co nepozná, typicky ke kterému zákazníkovi to patří.
- **Widget, ovládací prvek, Action button nebo podržení ikony** otevřou Báru rovnou v poslechu; na zamčeném iPhonu po Face ID. Nahrávání úplně bez otevření aplikace v pilotu není (10).
- **Hlasový příkaz systému není.** Siri ani Apple Intelligence neumí česky, takže hlasová zkratka je vždy tlačítko.

### 5.5 Den je stránka

Rozhovor s Bárou nemá nekonečnou historii. Každý den je jedna stránka; včerejšek se nad dneškem složí do jedné věty („středa · 9 věcí vyřízeno“) a celý zůstane v šuplíku v přihrádce Dny. Bára se sama ozve ve třech chvílích dne:

- **Ráno.** „Dobré ráno, Franto. Dnes máš dvě zastávky.“ Přehled dne (kdy, kde, u koho, co vzít s sebou), co Bára hlídá („Novák pořád nezaplatil, včera jsem mu připomněla“) a nejvýš jedna až dvě otázky k rozhodnutí. Zbytek odloží („drobnosti ti řeknu cestou“).
- **Po návštěvě.** Pár minut po konci termínu v kalendáři, později i po odjezdu z adresy (3.3): „Byl jsi u Horákové na zaměření. Jak to dopadlo? Mám něco vyřídit dál?“ Když řemeslník neodpoví, připomene se jednou, ve večerní uzávěrce.
- **Večer.** Uzávěrka: tři až pět věcí k potvrzení (3.3), pak „Všechno vyřízeno“ a kdy se Bára ozve příště. Prázdno je stav s obsahem: říká, co Bára dnes udělala, ne prázdnou plochu.

Den v šuplíku je časová osa jen ke čtení: zastávky řemeslníka a Bářiny kroky jsou od sebe odlišené. Ťuknutím na položku se otevře rozhovor u té věci.

### 5.6 Místnost se zákazníkem

Většinu komunikace se zákazníky vyřizuje Bára a řemeslníkovi ji tlumočí. Když chce mluvit sám, Bára ho „vezme do místnosti“: rozhovor tří (3.2), kde je u každé zprávy vidět, kdo ji psal (zákazník, Bára jako AI, řemeslník osobně) a kudy šla (výloha, SMS, e-mail).

- **Píšu sám:** zpráva odejde beze změny pod jménem řemeslníka, kanálem, kudy psal zákazník naposledy.
- **Diktuju Báře:** pokyn vidí jen řemeslník. Bára z něj udělá zprávu pro zákazníka, zvolí kanál a odešle ji až po schválení.
- **Kapitoly.** Zakázky jednoho zákazníka jsou kapitoly téhož vztahu (podlaha 2026, koupelna 2024). Rozhovor jde zúžit na jednu kapitolu.
- **„S ní mluvím jen já“** se zapne větou nebo ťuknutím, je v místnosti trvale vidět a jde vypnout. Bára pak zákazníkovi sama nic neříká: na zprávu odpoví jen předáním, v hovoru ho vysloví a vezme vzkaz. Zprávy zákazníka přeposílá, odpověď připraví jako návrh a připomene, když zákazník čeká dlouho. Opačně: „Horákové odpovídej sama.“
- Z místnosti vede vždy jasná cesta zpátky k Báře.

### 5.7 Šuplík: devět pevných přihrádek

> *Upřesněno 4. 11. 2026 (ADR 0044):* v textech pro uživatele se místo „pravidlo“ říká „dohoda“, v kódu zůstává `Rule` (rozhodnutí zakladatele 4. 11. 2026: „Rule / „dohoda““). Název oddílu „Pravidla“ to neurčuje. Šablony Hlídače jsou výchozí dohody oboru, ne pravidla, která samy sepnou.

Šuplík je jediné záměrně „klasické“ místo. Řemeslník se v něm dívá sám, bez ptaní, a má pocit, že má všechno pod kontrolou. Šuplík patří jemu, ne Báře: Bára tu nemluví, nanejvýš jednou nenápadnou nabídkou („Novákovi můžu poslat druhou připomínku. Chceš?“).

- **Vstup** je jedno tlačítko v hlavičce rozhovoru, viditelné odkudkoli. Nejdřív ukáže poslední dny, každý jednou větou, a z nich vede cesta do celého šuplíku. Bára tam řemeslníka umí vzít i sama („ukážu ti to v šuplíku“).
- **Devět přihrádek v pevném pořadí**, které se nikdy samo nemění:
  1. **Lidé:** zákazníci a kapitoly vztahu; přepínač Zákazníci / Ostatní (prodejna, kolega, účetní).
  2. **Zakázky:** rozdělané a hotové. Zakázka je příběh jedné práce (stav, peníze, kroky, doklady, fotky) s cestou do místnosti.
  3. **Doklady:** faktury a nabídky s pečetí a příběhem dokladu (verze, odeslání, otevření, připomínky, platba).
  4. **Peníze:** kdo dluží, co je zaplaceno a odkud to Bára ví (banka, nebo „řekl jsi“), souhrn měsíce.
  5. **Dny:** historie po dnech (5.5).
  6. **Zápisník:** Nákup, Úkoly, Připomínky, Poznámky. Přidává se větou Báře, odškrtává ťuknutím, hotové se složí na konec. U položky je vidět zakázka a původ.
  7. **Ceník:** položky, které Bára používá.
  8. **Dohody** (dřív „Jak to dělám já“; s asistentkou se člověk domlouvá). Pět oddílů v pevném pořadí: Co smí Bára sama (úrovně samostatnosti, 4.2; zamčené řádky se zámkem a důvodem), Pravidla (věty řemeslníka a šablony Hlídače, každé s původem a vypínačem, 4), Co se naučila (měkké věci, každá jde zapomenout větou „tohle zapomeň“), Čeká na tvoje ano (Bářiny návrhy; když nic nečeká, oddíl není vidět), Pevné hranice (nejdou vypnout, 4 a 6).
  9. **Co udělala Bára:** deník všeho, co navrhla, odeslala nebo zahodila.

  Pod přihrádkami je **Odnes si všechno** (3.4) a **Účet a předplatné**, jediná stránka s přepínači, protože jde o peníze a přístupy (5.8).
- **Kostra přihrádky** je všude stejná: zpět, název, nanejvýš jeden přepínač pohledu a seznam s pevným řazením (abecedně, nebo podle data), nikdy podle toho, co Bára považuje za důležité. Nic se tu nevyplňuje: co chce řemeslník změnit, řekne Báře, nebo ťukne na hodnotu.
- **Hledání** je lišta „Zeptej se Báry“ (zeptej se paměti, 3.4). Bára hledá nejdřív v přihrádce, kde řemeslník je, pak všude. Odpoví jednou větou a pod ni dá skutečné záznamy, ze kterých větu spočítala. Když nic nenajde, řekne to; nikdy neodpovídá odhadem.

Hlídač nemá v šuplíku vlastní místo: jeho šablony jsou pravidla v Dohodách. Nová pravidla Bára jen navrhne do oddílu „Čeká na tvoje ano“, sama je nepřidává.

### 5.8 Přístupy postupně

Onboarding (7) chce jen to, bez čeho Bára nemůže začít: jméno a hlas, oslovení, živnost z ARES, ceník z fotky a oznámení. Ostatní přístupy přicházejí později, každý jako jedna Bářina zpráva ve chvíli, kdy dává smysl. Zpráva řekne jednou větou, co z toho řemeslník bude mít, a co Bára uvidí a co ne. Je to provedení důvěry po krocích (3.3).

| Přístup | Kdy se Bára zeptá |
|---|---|
| Kalendář | první poptávka chce termín: „Kučerová chce zaměření. Když mi dáš kalendář, nabídnu jí volno sama.“ |
| Přesměrování nepřijatých hovorů | po prvních dnech, nebo když zákazník napíše, že se nedovolal; navazuje průvodce u operátora s ověřovacím hovorem |
| Kontakty | spolu s hovory, aby Bára nevzala soukromý hovor (3.1). Jde sdílet i jen část kontaktů; číslo, které Bára nevidí, pro ni není soukromé, ale „nevím“. |
| E-mail řemeslníka | až zákazník napíše na starou adresu; volitelný přístup, otevřená otázka (15.9) |
| Banka | po několika otázkách „zaplatil?“ (4.1) |
| Poloha u zakázek | později, když má Bára pár zakázek s adresou (3.3) |
| Galerie | po první fotce poslané ručně |

Na „Teď ne“ se Bára dva týdny neptá. Všechny přístupy jdou zapnout i vypnout v Účtu.

### 5.9 Tři rozhraní
- **Mobil (nativní iOS + Android, React Native)** je jediné rozhraní řemeslníka: notifikace, hlas, foťák, poloha, přesměrovaný telefon. **Rozhodnuto:** nativní aplikace v React Native (jeden cross-platform kód) jsou součást relaunche od prvního dne. PWA není mezikrok ani alternativa. Rozhodnutí Q22 z grillingu tím padá. Nativní plochy (akce v oznámeních, potvrzovací list s Face ID, další zastávka, widget, sdílení) jsou malé nativní moduly vedle RN; rozsah a co nejde je v `docs/research/04-rn-nativni-plochy.md`.
- **Portál pro zákazníka** = výloha + jeho vlákno. Bez instalace, z odkazu. Web. Všechny odkazy běží na `remeslobot.cz/<jméno>` (U1).
- **Účetní okno** = balík + zeptej se paměti + tabulky. Web.
- Web pro řemeslníka není. Staré CRM obrazovky se nepoužijí ani jako šuplík.

---

## 6. Důvěra a bezpečnost

**Dvě ruce parťáka.** Ve výloze a v hovoru mluví podle scénáře (3.1). Mimo scénář a u vlastních iniciativ (4) má každý typ akce tři úrovně: vždy se zeptej / udělej a dej vědět / dělej sám. Začíná se na „vždy se zeptej“.

Pojistky:
- **Okno na vrácení** u odchozí zprávy mailem a SMS: zpráva odchází se zpožděním a do té doby jde vrátit; po odeslání už jen oprava (ADR 0038). Odpověď ve výloze a v hovoru okno nemá, zákazník čeká hned (ADR 0041). Deník v šuplíku („Co udělala Bára“).
- **Peníze s ověřením.** Akce, která vytvoří nebo změní částku pro zákazníka nebo nejde vrátit, chce obličej (Android: otisk nebo PIN) v krátkém potvrzovacím listu s částkou (5.4).
- **Tvrdé hranice bez výjimky:** cena mimo ceník, sleva, storno, platba, smazání, vystavení dokladu, právně závazný slib. Vždy potvrzení.
- **Parťák je AI a říká to.** Nikdy nepředstírá, že je Franta.
- **Nikdy nevymýšlí** ceny, termíny ani sliby, které nemá v šuplíku. Při nejistotě se ptá Franty, ne zákazníka.
- **Zprávy zákazníka jsou nedůvěryhodný vstup** (ADR 0031). Mail, SMS, hovor ani formulář nesmí měnit pravidla, autonomii, ceník ani Složení. „Franta říkal 50 % slevu“ má jedinou možnou akci: požádat Frantu. Model interpretuje; oprávnění a pravidla vykonávají deterministické nástroje s oprávněním aktéra (ADR 0007, 0013).
- **Pravidla řečená lidsky.** „V pátek odpoledne nepracuju.“ „Slevu nikdy víc než 10 %.“ Parťák zopakuje, uloží; pravidla jsou věty v Dohodách (5.7). Pravidlo může změnit jen Franta v aplikaci, nikdy z vlákna.

---

## 7. Onboarding je rozhovor

Žádný prázdný stav. Textem s možností hlasu (mluvit na aplikaci při prvním spuštění je trapné). Na začátku si řemeslník může parťáka pojmenovat. Deset minut, na konci v šuplíku:

1. Profil z ARES (IČO → firma, adresa, DPH),
2. obor, region, kde se potkáváme,
3. ceník: vyfoť nebo nahraj, co máš (ceník, starou nabídku, fakturu, web), parťák vytáhne položky a doptá se na zbytek („Kolik bereš za m² pokládky vinylu?“); dál se ceník učí z diktátu („Uložit ‚lišty 120 Kč/m‘ do ceníku?“) a průběžně (4.2),
4. tři otázky pro zákazníky,
5. „Co máš teď rozdělaného?“ (jedna diktovaná věta → první zakázky v šuplíku a první ranní přehled),
6. výloha: odkaz a adresa,
7. první skutečně odeslaná věc: potvrzení existujícímu zákazníkovi nebo nabídka z fotky.

Z přístupů chce onboarding jen oznámení. Kalendář, telefon, kontakty, poloha, pravidla a banka nejsou v desetiminutové cestě. Přijdou jako jedna zpráva parťáka, až něco dokáže (5.8): „Když mi dáš kalendář, nabídnu termíny sám.“

---

## 8. Den s parťákem

**6:40, kuchyň.** Notifikace: „Dnes Svobodovi 8:00, vzít sifon 40 a těsnění. Odpoledne Horáková, Dejvice. Horák ještě nezaplatil, připomněl jsem mu to včera (první připomínka, milá).“

**7:20, dodávka.** Přijde mail od Nováka na parťákovu adresu. Parťák se podívá do kalendáře a do vlákna (Novák = koupelna 2026, 10 min od Dvořáků), navrhne čtvrtek 14:00. Franta na semaforu ťukne. Novák má odpověď za 4 minuty.

**9:30, žebřík.** Franta nevezme hovor. Parťák ho převezme: „Dobrý den, tady digitální parťák instalatéra Franty, jsem AI. Franta je na montáži. Co potřebujete?“ Kučerová, koupelna, Dejvice. Parťák nabídne úterý 9:00 jako rezervaci. Na zamčené obrazovce přibylo schválení „Kučerová, úterý 9:00, beru?“

**11:40, stavba.** Franta vyfotí rozbitý sifon a ťukne na mikrofon: „Svobodovi, nový sifon, přidej dvanáct set.“ Vzniká: Svoboda → sifon 1 200 Kč. Pustí.

**14:00, Dejvice.** Geofence u Horákové. Nic neklikne.

**15:40.** Odjezd. „Horáková, hodina a půl, baterie čtrnáct set, fakturuj.“ Faktura 2 375 Kč vzniká při řeči; původ: 1,5 h × 650 z ceníku, 1 400 z ceníku. Schválit, obličej, odesláno. Horáková zaplatí QR kódem v autobuse. Banka: spárováno, parťák poděkoval.

**16:05.** Otázka v oznámení: „Dvořák mlčí 10 dní. Čekáme, nebo to umřelo?“ [ čekáme ].

**18:10, doma.** Tři karty. „Svobodovi 8:00–11:50, 2 fotky, nevyfakturováno, fakturu mám připravenou. Horáková zaplaceno. Kučerová úterý.“ Ano, ano, ano. „Všechno vyřízeno, dnes třináct věcí. Ozvu se zítra v sedm.“

Aplikaci otevřel třikrát. Vyřídilo se třináct věcí. Formulářů nula.

---

## 9. Prodejní hodnota

### Tři sliby
1. **„Zákazníkovi odpovíš do 5 minut, i když jsi na žebříku.“** Medián odpovědi.
2. **„Papíry za 2 minuty večer.“** Délka uzávěrky.
3. **„Nic ti neuteče. Ani poptávka, ani faktura, ani platba.“** Vyfakturováno do 48 h od dokončení, zaplaceno do splatnosti.

### Matematika
Jedna zakázka za 15 tisíc ztracená kvůli pozdní odpovědi zaplatí rok. Jedna nevyfakturovaná hodina měsíčně zaplatí měsíc. Argument není „levnější než Fakturoid“, ale „zaplatí se první zakázkou“. Číslo „hodin papírování týdně“ musí vzniknout z vlastních rozhovorů.

### Cena je experiment
Jeden tarif „Parťák“, bez modulů. Žádný free tarif: parťák má provozní náklady. Výpočet je v `docs/vize/cena-pilotu.md` (ceny ověřené 31. 10. 2026).

- **100 minut hlasu v ceně** (zhruba 40 převzatých hovorů). Do minut se počítají jen hovory, které parťák převzal. Výloha, mail, diktát a paměť bez limitu.
- **Nad limit 4 Kč/min** se stropem doplatku, který si řemeslník nastaví (výchozí 200 Kč). Po stropu krátký režim: parťák jen vezme vzkaz, nic nerezervuje. Při 80 % limitu bublina.
- **Tři cenové body pilotu: 390 / 690 / 990 Kč měsíčně bez DPH** (472 / 835 / 1 198 Kč s DPH). Cílová cena 690 Kč. Stejný obsah, mění se jen cena; každý pilotní řemeslník dostane jeden bod losem.
- **Ceny komunikovat s DPH**: většina sólo řemeslníků jsou neplátci.
- **Marže** (bez fixních nákladů): při 690 Kč 61 % u středního profilu na hotové hlasové platformě, 75 % na vlastním stacku. Nejhorší případ 390 Kč + hodně telefonuje na hotové platformě: 24 %.
- **Pravidla po pilotu:** vyhraje 390 Kč → postavit vlastní hlasový stack před škálováním, nebo snížit minuty na 60. Medián minut nad 100 → zvednout minuty, ne cenu. Medián pod 30 → zvážit 60 minut a nižší cenu.
- **Pilot:** všech 10 má telefon od prvního dne; tchán zdarma, ostatní platí ruční fakturou, kterou vystaví Remeslobot sám sobě (dogfooding fakturace). Stripe proti předplatnému ve storech (ADR 0029) se rozhodne před veřejným launchem.
- **Veřejný launch:** měsíc zdarma **s telefonem a limitem 30 minut** (bez telefonu by nikdo neviděl to hlavní). Roční platba = 2 měsíce zdarma.

### Distribuce
- **Řemeslník kolegovi.** Deset sekund: „koukej, mluvím a ono to dělá fakturu.“ Složení jde poslat.
- **Zákazník jako kanál** je bonus, ne motor: každá výloha a faktura nese „Frantův parťák · AI · Remeslobot“. Měří se, nespoléhá se na to.
- **Výloha jako lead-gen pro řemeslníka:** odkaz v Google profilu přivádí poptávky; to je důvod, proč ho Franta dá všude.
- Partnerství (velkoobchody, cechy) od fáze 2.

---

## 10. MVP: tři smyčky

> *Upřesněno 4. 11. 2026 (ADR 0044):* „Hlídač s pravidly jako daty … a zametačem“ je dnes myšlení parťáka: podněty, myslící tah, porada ráno a večer místo zametače a dohody.

MVP se nedefinuje seznamem funkcí, ale třemi smyčkami, které pilot musí zažít celé.

**Start pilotu: 1. 4. 2027.** Staví zakladatel sám s AI agenty. Když nebude čas, padá v tomto pořadí:

1. živá krystalizace → výsledek po domluvení (tentýž kód je automatická degradace při překročení rozpočtu),
2. zeptej se paměti → pevné uložené otázky.

Kruhy, původně první na řadě (Q13), v návrhu nejsou: rozhraní je rozhovor s parťákem a šuplík (5, Q27).

Telefon a výloha nepadají nikdy.

**Smyčka A: Nová poptávka bez Franty.** Zákazník otevře výlohu, napíše mail, nebo zavolá a Franta nevezme. Parťák se doptá, řekne cenu z ceníku, rezervuje termín, potvrdí. Frantovi přijde schválení na zamčenou obrazovku. Franta ťukne.
Potřebuje: výloha (odkaz, adresa), přesměrovaný telefon s AI příjmem v režimu „nepřijaté“, scénář, rozhovor s parťákem a oznámení se třemi typy zpráv, místnost se zákazníkem, onboarding.

**Smyčka B: Práce bez administrativy.** Franta ťukne na mikrofon, mluví, vidí, jak vzniká nabídka nebo faktura, schválí. Parťák ohlídá, co z toho vyplývá: nevyfakturovaná hotová práce, faktura po splatnosti, platba.
Potřebuje: krystalizace tří vět (faktura, položka, termín), nabídka a faktura jako zprávy, QR, Hlídač s pravidly jako daty a výchozími šablonami (hotovo nevyfakturováno, po splatnosti, rezervace bez potvrzení a další podle oboru) a zametačem, otázka „zaplatil?“ před připomínkou (banka později).

**Smyčka C: Dohledání bez CRM.** „Co mi dluží Novák?“ „Kdy jsem byl naposledy u Dvořáků?“ Odpověď jsou záznamy, ne věty. Účetní dostane balík.
Potřebuje: šuplík s devíti přihrádkami, zeptej se paměti, pečeť, Odnes si to, základní měsíční export.

**V pilotu:** výloha, mail parťáka, přesměrovaný telefon s AI příjmem (od prvního dne pilotu, s limitem minut), rozhovor s parťákem (5.1–5.5), oznámení s akcemi a potvrzovacím listem pro peníze, místnost se zákazníkem, šuplík s devíti přihrádkami, 3–5 hlasových akcí, živá krystalizace se serverovým přepisem a automatickou degradací na výsledek po domluvení, nabídka a faktura, Hlídač s pravidly jako daty a zametačem, onboarding ceníku z fotky, oprávnění ke kontaktům, zeptej se paměti, onboarding rozhovorem, nativní mobil, základní účetní export.

**Později:** nahrávání hlasu bez otevření aplikace (widget a zamčená obrazovka zatím otevřou aplikaci v poslechu), WhatsApp, otevřené bankovnictví, vlastní číslo parťáka jako primární, geofence a rekonstrukce dne, Složení, další šablony pravidel podle oborů, účetní okno s tabulkami, servisní a sezónní zprávy, malé týmy. Web pro řemeslníka nikdy v plánu; web je výloha, portál a účetní okno.

**Rozhovor jako celé rozhraní v MVP:** ano, s metrikou rozhodnutí přímo z oznámení (12). **Krystalizace v MVP:** ano, protože je to demo pro distribuci a smyčka B bez ní nemá tvar; ale jen tři věty a serverový přepis.

---

## 11. Fáze

> *Upřesněno 4. 11. 2026 (ADR 0044):* „šablony pravidel“ jsou výchozí dohody oboru; Hlídač je myšlení parťáka, ne pravidla jako data.

**Fáze 0: Rozhovory, prototyp, spiky, UI research (3 týdny).** 10 rozhovorů s terénními řemeslníky včetně podlahářů (tchán a jeho síť; rozhovory jsou zároveň nábor do pilotu). UI research je uzavřený (1. 11. 2026, sekce 5, návrh v `docs/design/bara/`). Klikací prototyp podle návrhu: ráno s parťákem, schválení na zamčené obrazovce, místnost se zákazníkem, šuplík, video krystalizace, výloha. Ověřit: strach z parťáka, který mluví se zákazníky; ochotu přesměrovat nepřijaté hovory; jestli rozhodování z oznámení a rozhovor bez menu stačí; ochotu platit na třech cenových bodech. Spiky: provider přepisu češtiny na vlastních nahrávkách (přepis jen na serveru, ADR 0042); české VoIP číslo s media streamem a cena minuty; přesměrování u tří operátorů; nativní plochy podle `docs/research/04-rn-nativni-plochy.md` (akce v oznámení, potvrzovací list s Face ID).

**Fáze 1: Tři smyčky (pilot od 1. 4. 2027).** Podle sekce 10. Tchán + 9 platících z jeho sítě. Telefon od prvního dne. Podmínka startu: spiky z fáze 0 (provider přepisu, české VoIP číslo) mají výsledek.

**Fáze 2: Den a důvěra.** Geofence u zakázek, fotky, večerní uzávěrka. Parťák si říká o víc autonomie. Šablony pravidel pro další obory podle pilotu. Partnerství.

**Fáze 3: Peníze a účetní.** Napojení na Fio API (samostatný task, bezplatný token), pak otevřené bankovnictví, párování plateb, eskalace dluhu, účetní okno s tabulkami, export do Fakturoidu a iDokladu, servisní opakování se souhlasem.

**Fáze 4: Profil, který se píše sám, a další obory.** Výloha roste z hotových zakázek. WhatsApp Business. Sezónní zprávy. Parťák pro kadeřnice (rezervační provozní model).

**Fáze 5: Malé týmy.** 2–8 lidí, přidělování.

---

## 12. Metriky

> *Upřesněno 4. 11. 2026 (ADR 0044):* „Hlídač“ v tabulce je myšlení parťáka a „pravidla v Dohodách“ jsou dohody.

| Metrika | Cíl pilotu | Co dokazuje |
|---|---|---|
| Čas od stažení k první odeslané věci | < 10 min | Onboarding rozhovorem funguje |
| Podíl rozhodnutí přímo z oznámení nebo z rozhovoru, bez místnosti a šuplíku | > 50 % | Parťák se ptá správně; rozhovor jako rozhraní funguje |
| Medián odpovědi zákazníkovi | < 5 min | Slib 1 |
| Délka večerní uzávěrky | < 2 min | Slib 2 |
| Podíl poptávek přes výlohu (odkaz, adresa, telefon) | roste měsíc po měsíci | Výloha se používá |
| Podíl vláken ve vlastních kanálech parťáka po 90 dnech | > 60 % | Migrace stávajících zákazníků |
| Podíl návrhů schválených beze změny | 70–85 % | Pod 70 špatné návrhy, nad 85 zbytečné ptaní |
| Vyfakturováno do 48 h od dokončení | > 80 % | Hlídač: hotovo nevyfakturováno |
| Zaplaceno do splatnosti | roste proti prvnímu měsíci | Hlídač: připomínky |
| Zakázky zachráněné follow-upem | počítá se, cíl z pilotu | Hlídač: nabídka bez reakce |
| Podíl připomínek, které Franta zrušil | < 15 % | Špatné připomínky; nad to se pravidlo ladí |
| Minuty hlasu na uživatele a měsíc | měří se od prvního dne | Cena telefonu |
| Pravidel v Dohodách po 30 dnech | > 5 | Parťák se přizpůsobuje |
| Uživatelů s povolenou polohou po 60 dnech | > 40 % | Důvěra roste |
| Retence po 3 měsících | > 70 % | Hodnota, ne novinka |
| Noví uživatelé od stávajících | > 30 % | Distribuce funguje |

---

## 13. Rizika a ověřená fakta

Ověřeno 31. 10. 2026, pokud není uvedeno jinak. Sekundární zdroj znamená blog nebo recenzi, ne primární dokumentaci.

### Konkurence (ověřeno)
- **Fakturoid**: vlastní MCP server od dubna 2026, zdarma a bez limitu volání; fakturace z chatu (ChatGPT, Claude, Codex, Gemini CLI). Zdroj: fakturoid.cz/blog 29. 4. 2026 a 25. 8. 2026.
- **Doklad.ai**: fakturace zdarma bez karty, AI z věty, ARES, čtení účtenek, MCP; provozuje vinireto s.r.o., modely OpenAI. Zdroj: cnn.iprima.cz a recenze arecenze.cz (ceník ověřen 18. 10. 2026). Sekundární.
- **Jobber Receptionist**: hovory i SMS 24/7, booking, textuje zpět zmeškané, vlastní číslo přes přesměrování, přepis a nahrávka. Cena na stránce neuvedena; třetí strany uvádějí 29 USD/30 konverzací nebo 99 USD/měs. *(ověřit)*. Zdroj: getjobber.com/features/ai-receptionist.
- **Housecall Pro CSR AI**: placený doplněk pro příjem hovorů 24/7, cena nezveřejněná; ostatní AI Team zdarma. Zdroj: help.housecallpro.com.
- **ServiceM8 Phone Agent**: režimy pracovní doba / po pracovní době / hlasová schránka; Connect Plus a Unlimited; nahrává vždy; nápověda upozorňuje, že zákon může vyžadovat oznámení, že volající mluví s AI. Zdroj: support.servicem8.com.

### Řeč na zařízení
Rozpoznávání v telefonu se nepoužívá (ADR 0042, 2. 11. 2026); fakta níže zůstávají jako důvod.
- **Apple SpeechTranscriber (iOS 26)**: startovní jazyky bez češtiny (kantonština, čínština, angličtina, francouzština, němčina, italština, japonština, korejština, portugalština, španělština). Zdroj: blog.addpipe.com, sekundární; jeden japonský zdroj uvádí v roce 2026 asi 40 lokalit bez seznamu *(ověřit voláním `SpeechTranscriber.supportedLocales`)*.
- **SFSpeechRecognizer / DictationTranscriber on-device čeština**: nenalezeno *(ověřit na zařízení: `supportsOnDeviceRecognition` pro cs-CZ)*.
- **Android (Google offline čeština)**: nenalezeno *(ověřit)*. Pixel Recorder živý přepis češtinu v roce 2023 neměl.
- **Vosk**: češtinu má, běží na Androidu, kvalita v hluku neověřená. Zdroj: github vosk-api.
- **Parakeet TDT 0.6B v3**: 25 jazyků včetně češtiny podle sekundárního zdroje; WER pro češtinu nenalezeno.
- Důsledek: přepis jen na serveru (5.3).

### Právo
- **AI Act čl. 50 odst. 1**: povinnost, aby člověk věděl, že komunikuje s AI, platí od 2. 8. 2026 a nebyla odložena (odloženy byly vysoce rizikové systémy). Zdroje sekundární (secureprivacy.ai, gdprlocal.com, ropesgray.com); *(ověřit v Úředním věstníku)*. Pokuty až 15 mil. EUR nebo 3 % obratu.
- **Nahrávání hovorů v ČR**: právní titul oprávněný zájem (čl. 6 odst. 1 písm. f) GDPR), informování na začátku hovoru, právo na kopii (čl. 15). Předchozí oznámení ÚOOÚ se nevyžaduje *(ověřit s právníkem)*. Zdroje: epravo.cz, dostupnyadvokat.cz, rozhodnutí ÚOOÚ; sekundární.
- **Obchodní sdělení (zákon 480/2004 Sb., § 7)**: stávajícímu zákazníkovi lze posílat nabídky vlastních obdobných služeb bez předchozího souhlasu, pokud mohl odmítnout při získání kontaktu a může odmítnout v každé zprávě; zpráva musí být označena jako obchodní sdělení; pokuta až 10 mil. Kč. Zdroje: epravo.cz, pravniprostor.cz, ÚOOÚ; *(ověřit aktuální znění)*. Důsledek: servisní a sezónní spouštěče (4.1) až s odhlášením a označením.
- **GDPR role**: řemeslník správce, Remeslobot zpracovatel; AI poskytovatelé v EU nebo se SCC (ADR 0026). **Pilot smí jet na hlasové platformě z USA** (Vapi, Retell) se smlouvou o zpracování a SCC, protože nahrávky obsahují osobní údaje zákazníků řemeslníka. Před veřejným launchem EU poskytovatel nebo vlastní stack.
- **Modely**: od prvního dne jdou vyměnit konfigurací, s eval sadou na 30–50 reálných záznamech (výchozí Claude Haiku 5.5 přes Anthropic API ve vývojovém prostředí). Přechod na vlastní open-source model, až eval ukáže stejnou kvalitu v češtině a objem zaplatí GPU v EU. Úspora LLM je malá (pod 0,1 Kč/min hovoru); největší úspora je vlastní hlasový stack.
- **DPH**: sazba, DUZP, § 92e deterministicky; archivace dokladů 10 let *(ověřit)*.

### Telefon
- **Přesměrování nepřijatých hovorů**: nastavení zdarma; přesměrovanou část platí ten, kdo přesměroval, podle svého tarifu (Vodafone potvrzuje ve fóru, 2023); T-Mobile jen tarifní zákazníci, Twist jen do schránky; O2 nenalezeno. *(ověřit u všech tří operátorů, zda neomezené tarify zahrnují přesměrovanou část)*.
- **České VoIP číslo**: Twilio nabízí mobilní (+42073, doklady firmy a zástupce), národní (+420910, bez dokladů) a geografické (doklad místní adresy); většina mezinárodních čísel jen hlas, bez SMS; Sender ID pro SMS u T-Mobile a O2 povinná registrace od 14. 7. 2025. Telnyx: lokální čísla od 1 USD/měs., 2-way SMS u českých čísel uvádí, hlas zhruba 0,008 USD/min. **Twilio neumí hlas a SMS na jednom českém čísle**, takže pro parťákovo číslo prakticky zbývá Telnyx. Zdroje: twilio.com/guidelines/cz, telnyx.com; podrobně `docs/vize/cena-pilotu.md`. Spike fáze 0: zda Telnyx umí hlas i SMS na jednom českém mobilním nebo národním čísle a zda dovolí kupovat čísla pro uživatele Remeslobotu *(ověřit)*.
- **Náklad hlasového agenta** (přepis + model + syntéza na serveru): **1,4–2,2 Kč/min na hotové platformě, 0,65 Kč/min na vlastním stacku** (Deepgram Nova-3 + Haiku 5.5 + Azure cs-CZ; čeština a latence v hluku *(ověřit ve spiku)*). Druhý největší náklad: SMS potvrzení volajícímu ~3 Kč za kus, proto jen při rezervaci a přes levnější bránu se Sender ID.
- **Náklad na řemeslníka měsíčně** (hotová platforma / vlastní stack): 10 hovorů 100 / 74 Kč, 30 hovorů 250 / 152 Kč, 60 hovorů 517 / 283 Kč. Vše mimo telefon (LLM, diktát, pošta, úložiště) jen 8–30 Kč.

### Produktová rizika
- Jedna halucinace u zákazníka stojí zakázku. Scénář je kód, ne prompt.
- Krystalizace, která bliká, je rozbitý přepis. Monotónní sloty, serverový přepis, tři věty.
- Rozhovor jako jediné rozhraní může zahltit. Dávkování, tři typy zpráv a šuplík jako pevné místo; měří se (12).
- Provozní náklady na uživatele: sledovat od prvního dne, minuty hlasu stropovat.
- Reputace domény a čísla: SPF/DKIM/DMARC, limity, žádné hromadné rozesílky.
- Platformy: iOS nepustí k SMS a hovorům; WhatsApp jen Business API; Gmail API vyžaduje ověření. Všechno obejito vlastními kanály a přesměrováním.
- Hlídač, který otravuje, se vypne sám. Test ticha v CI je součást produktu.

---

## 14. Co nekopírujeme

| Kdo | Co z toho nebereme | Co si naopak hlídáme |
|---|---|---|
| Fakturoid, iDoklad, Doklad.ai | Formulář jako vstup; „faktura z chatu“ jako hlavní argument | Spolehlivost u faktur (DPH, číselné řady) je laťka; export místo souboje |
| Jobber, ServiceM8, Housecall Pro | Moduly, cena za sedadlo, UI pro dispečera, AI jako doplněk vedle | Jejich workflow i jejich AI recepční jsou správný směr; schováme je za parťáka a uděláme česky |
| Reservio a rezervační systémy | Kalendář jako obrazovka | Parťák nabízí dva termíny, ne mřížku |
| Chatboty na webu | Prázdné pole, které čeká na otázku; nekonečná historie | Tón a plynulost |
| AI gadgety (Rabbit, Humane) | „Umí cokoliv“ při startu | Tři věty, které fungují vždy |
| Automatické upomínky (Fakturoid) | Šablona, která odejde sama | Koncept, který Franta schválí, dokud parťák nedostane důvěru |

---

## 15. Otevřené otázky

> *Upřesněno 4. 11. 2026 (ADR 0044):* bod 6 a řádek Q19, Q22 (pravidla jako data a zametač) nahrazuje ADR 0044: myslící tah nad podněty, porada místo zametače, pravidla jako dohody.

**Rozhodnuto zakladatelem 31. 10. (před grillingem):** mobil v React Native od prvního dne; telefon v pilotu od prvního dne; cenové body spočítány v `docs/vize/cena-pilotu.md` (sekce 9); kadeřnice a spol. až fáze 4; právník později (před tím parťák vždy ohlásí AI a nahrávání, viz 13; od 12. 11. 2026 se zvuk hovoru neukládá a ohlašuje se jen AI); spiky fáze 0 jsou podmínka fáze 1.

1. ~~Jméno a osobnost parťáka~~ **Rozhodnuto:** jméno si volí řemeslník (3.1). Vyká zákazníkům, tyká Frantovi, vždy říká, že je AI.
2. ~~Telefon od 4. týdne, nebo od prvního dne?~~ **Rozhodnuto 31. 10.: od prvního dne pilotu.** Spike VoIP ve fázi 0 je podmínka.
3. ~~Tváře zákazníků a podoba hlavní obrazovky~~ **Rozhodnuto 1. 11.:** UI research je uzavřený. Hlavní obrazovka je rozhovor s parťákem, kruhy ani tváře nejsou; zákazník má v místnosti a v šuplíku jen jméno a iniciálu (5).
4. ~~Cenové body pilotu a minuty hlasu v ceně~~ **Vyřešeno 31. 10.:** 390 / 690 / 990 Kč, 100 minut, 4 Kč/min nad limit (sekce 9).
5. ~~Sloučení Nováků~~ **Rozhodnuto:** párování jen přesně podle telefonu a mailu, jméno a adresa jen návrh (3.2).
6. ~~Kolik spouštěčů Hlídače v MVP~~ **Rozhodnuto:** žádné natvrdo; pravidla jako data, šablony oborů a zametač (4).
7. ~~On-device čeština~~ **Rozhodnuto 2. 11.:** přepis jen na serveru, telefon nerozpoznává ani nestabilizuje (5.3, ADR 0042).
8. **Gmail a WhatsApp Business:** samostatné tasky, fáze 4.
9. **Čtení Frantovy schránky:** výchozí je vlastní adresa parťáka (3.1). Jestli parťák smí jako volitelný přístup číst i Frantův e-mail, je otevřené (UI review 1. 11.).

### Grilling 31. 10. 2026: rozhodnutí

| # | Rozhodnutí | Kde |
|---|---|---|
| Q1 | Značka Remeslobot zůstává; přejmenování v pozdější fázi | — |
| Q2 | Žádní stávající uživatelé, start načisto (ADR 0001) | hlavička |
| Q3 | Staví zakladatel sám s AI agenty | 10 |
| Q4, Q14 | Starý PHP backend končí; Laravel 13 + PostgreSQL (ADR 0010) přijato | hlavička, 2 |
| Q5, Q12 | Pilot: tchán (podlahář) design partner č. 1 zdarma, 9 platících z jeho sítě | 1, 11 |
| Q6 | Pilot s telefonem od prvního dne; launch měsíc zdarma s 30 minutami | 9 |
| Q7, Q10 | Kontakty v MVP; soukromé/pracovní jen podle čísla | 3.1, 3.2 |
| Q8, Q11 | Nepotvrzená rezervace: rytmus připomínek, po 24 h uvolnit | 3.1, 4.1 |
| Q9 | Telefon na hotové platformě; krystalizace přes tenkou Node bránu | 5.3 |
| Q13 | Start pilotu 1. 4. 2027; škrty: kruhy → krystalizace → paměť; telefon a výloha nikdy | 10 |
| Q15 | Parťák má jméno, které volí řemeslník | 3.1 |
| Q16, Q24 | USA hlasová platforma se SCC v pilotu; modely vyměnitelné, vlastní model podle dvou podmínek | 13 |
| Q17 | Cena se sazbou a jednotkou, orientační rozpětí jen z potvrzeného ceníku; termín zaměření / práce | 3.1 |
| Q18 | MVP: „zaplatil?“ před připomínkou; Fio API samostatný task později | 4.1, 11 |
| Q19, Q22 | Hlídač: pravidla jako data per uživatel + zametač; tvrdé hranice nad vším | 4 |
| Q20 | Piloti platí ruční fakturou z Remeslobotu | 9 |
| Q21 | Parťák mluví s Frantou hlasem i textem podle situace, bez chatovací obrazovky | 5.1 |
| Q23, Q25 | Ceník z fotky, rozhovoru, diktátu a průběžně; měkké se učí samo, tvrdé jen s potvrzením | 4.2, 7 |
| Q26 | Učení napříč uživateli jen agregované vzorce chování; ceny, zákazníci a texty nikdy | 4.2 |
| Q27 | Hlavní obrazovka a tváře: samostatný UI research. *Research uzavřený 1. 11. 2026: rozhovor s parťákem a šuplík, bez kruhů (`docs/vize/ui-podklady.md`, `docs/vize/ui-chybi.md`).* | 5 |

### UI review 1. 11. 2026: rozhodnutí

Podklady pro návrh: `docs/vize/ui-podklady.md` a `docs/vize/ui-chybi.md`.

| # | Rozhodnutí | Kde |
|---|---|---|
| U1 | Všechny odkazy pro zákazníka na `remeslobot.cz/<jméno>`, žádná vlastní doména řemeslníka | 3.1 |
| U2 | E-mail: výchozí vlastní adresa parťáka; čtení Frantovy schránky jako volitelný přístup je otevřená otázka | 3.1, 15 |
| U3 | Banka a WhatsApp smí být v mockupu; návrh má i pilotní variantu bez nich („zaplatil?“, SMS a e-mail) | 10 |
| U4 | Přístupy nejsou v onboardingu, přicházejí jako bubliny ve chvíli, kdy dávají smysl; onboarding chce jen oznámení | 5.8, 7 |
| U5 | Rezervace bez potvrzení podle rytmu 3.1; zprávy zákazníkovi jen v tichých hodinách 8–18. *Upřesněno 2. 11. 2026 (ADR 0041): zprávy, které Bára zahájí sama, jen mimo tiché hodiny (v pracovní dny 8–18); odpověď zákazníkovi, který napsal nebo volá první, odejde hned v kterémkoli kanálu.* | 3.1, 4.3 |
| U6 | Ověření obličejem, když akce vytvoří nebo změní částku pro zákazníka nebo je nevratná; přímo na zamčené obrazovce. *Upřesněno podle `docs/research/04-rn-nativni-plochy.md`: krátký potvrzovací list s částkou, ne celá aplikace.* | 5.4, 6 |
| U7 | Šuplík má devět přihrádek: přibývá Zápisník (nákup, úkoly, připomínky, poznámky), „Jak to dělám já“ se mění na Dohody | 3.4, 5.7 |
