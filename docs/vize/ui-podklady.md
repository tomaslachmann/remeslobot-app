# Remeslobot: podklady pro návrh rozhraní

> Podklad pro návrh mobilní aplikace řemeslníka, výlohy pro zákazníka a šuplíku. Popisuje, **co** rozhraní dělá a jak se chová, ne jak vypadá. Vizuální styl (barvy, písmo, velikosti, tvary) je na návrháři.
> Vychází z vize v4 (`docs/vize/vize-v4.md`) a UI researche (`docs/research/03-ui-plocha-pozornosti.md`). Stav 31. 10. 2026, šuplík upraven 1. 11. 2026 (viz `ui-chybi.md`).

---

## 1. Hlavní myšlenka

**Aplikace není aplikace. Je to člověk.**

Řemeslník nemá „aplikaci na zakázky“. Má **parťačku Báru**: digitální asistentku, která za něj mluví se zákazníky, hlídá peníze a papíry a ozve se, když potřebuje jeho rozhodnutí. Bára je AI a vždy to o sobě říká.

Každá obrazovka je **rozhovor s Bárou**. Řemeslník jí píše nebo mluví, ona odpovídá, ptá se a podává mu věci (fakturu, nabídku, termín, ceník). Když chce detail, zeptá se a Bára mu ho řekne nebo podá dokument. Přesně jako u skutečné asistentky.

Jediná výjimka je **šuplík**: místo, kam se řemeslník podívá sám, aniž by se musel ptát. Dává pocit kontroly.

Mantra: **Pracuj. Mluv. Rozhoduj. Nezapisuj.**

---

## 2. Co nechceme

- **Klasické menu.** Žádné záložky dole, žádný hamburger, žádné „sekce aplikace“, mezi kterými se přepíná.
- **Dashboard.** Žádné grafy, dlaždice s čísly ani přehledová nástěnka jako úvodní obrazovka.
- **Seznam jako hlavní obrazovku.** Ani seznam zakázek, ani seznam vláken ve stylu WhatsAppu. To je klasická aplikace.
- **Prostorové vizualizace lidí** (kruhy, orbity, mapy vztahů). V testech působily matoucí.
- **Formuláře.** Nic se nevyplňuje políčko po políčku. Údaje se řeknou, napíšou, vyfotí, nebo je Bára zjistí sama.
- **Obrazovku nastavení.** Ceník, pravidla, povaha Báry: všechno se mění v rozhovoru („Báro, ukaž mi ceník“). Jedinou obyčejnou obrazovku mají účet a předplatné, protože to vyžadují obchody s aplikacemi a zákon.
- **Chatbota.** Žádné prázdné pole „Napište zprávu…“, které čeká, až se uživatel zeptá. Bára začíná sama.

---

## 3. Bára: jak se chová

| Chatbot | Bára |
|---|---|
| Čeká na otázku | Vždy mluví první („Dobré ráno, dnes máš…“) |
| Odpovídá, jen když se zeptáš | Ozve se sama, když se něco stane, a ví, kdy mlčet |
| Vysype všechno najednou | Dávkuje jako dobrá asistentka: vybere důležité, věci k jednomu člověku spojí, zbytek nabídne jednou větou („a pár drobností, chceš je?“) |
| Odpovídá textem | **Podává věci do ruky**: fakturu, nabídku, termín, fotku, ceník. Na ně jde ťuknout, upravit je, nebo odpovědět „jo“ |
| Nekonečná historie | **Den je stránka.** Včerejšek se složí do jedné věty („středa · 9 věcí vyřízeno“) |
| Neví, kde jsi | Ví, co máš v kalendáři, a ozve se ve správnou chvíli |

**Identita:**
- Jméno si řemeslník zvolí při prvním spuštění (výchozí návrh Bára). Jde i bez jména.
- Bára je **abstraktní značka**, ne realistická tvář ani kreslená postavička. Značka může dávat najevo, že poslouchá nebo mluví.
- Vždy je vidět, že je to AI.

**Povaha:** věcná a kolegiální. Tyká řemeslníkovi, zákazníkům vyká, mluví krátce, občas lehce vtipně, nikdy nepodlézá. Povahu jde změnit větou („Báro, mluv stručněji“).

**Hlas a text:** rovnocenné. Řemeslník mluví tam, kde je to přirozené (stavba, auto), a píše tam, kde by mluvení bylo trapné (veřejnost, první spuštění). Bára odpovídá stejným kanálem. Nahlas mluví jen tehdy, když začal řemeslník, nebo v autě.

**Po otevření aplikace** Bára jednou větou řekne, co se změnilo od minula („Mezitím ti Horáková potvrdila středu a Novák zaplatil. Mám na tebe jednu věc.“), a pak řeší, co potřebuje.

---

## 4. Jak se upravují věci, které Bára podá

- Hlasem nebo textem: „lišty na dvacet“.
- Ťuknutím přímo na číslo nebo řádek, který se upraví na místě. Žádný formulář se neotevře.
- U každého údaje je vidět, **odkud je** (z ceníku, z hlasovky v 11:40, z nabídky z pondělí).
- Co Bára neví, je výrazně označené jako nejasné a zeptá se jen na to.
- Cokoli, co jde k zákazníkovi nebo se týká peněz, vyžaduje potvrzení řemeslníka. Zprávu mailem a SMS jde krátce vrátit; odpověď ve výloze a v hovoru odchází hned (ADR 0041).

---

## 5. Chvíle jednoho dne (obrazovky k návrhu)

Rozhraní se nenavrhuje jako sada obrazovek, ale jako **chvíle dne**. Každá chvíle je stejný rozhovor s Bárou v jiné situaci.

### 5.1 Ráno
Bára začíná den sama: „Dobré ráno, Franto. Dnes máš dvě zastávky.“ Podá den jako přehled (kdy, kde, u koho, co vzít s sebou). Řekne, co hlídá („Novák pořád nezaplatil, včera jsem mu připomněla“). Položí nejvýš jednu až dvě otázky k rozhodnutí. Zbytek odloží („drobnosti ti řeknu cestou“). Nad dneškem je složený včerejšek.

### 5.2 Rozhodnutí mimo aplikaci
Většina rozhodnutí proběhne v **notifikaci na zamčené obrazovce**, bez otevření aplikace: „Volala Horáková, vzala jsem to za tebe. Chce zaměření ve čtvrtek ve 14:00. Beru?“ Odpověď tlačítkem nebo hlasem. Na zamčené obrazovce může být i trvalá informace o další zastávce.

### 5.3 Po návštěvě u zákazníka
Bára rozhovor u zákazníka **nikdy neposlouchá ani nenahrává**. Pár minut po konci termínu v kalendáři, později i po odjezdu z adresy, se zeptá: „Byl jsi u Horákové na zaměření. Jak to dopadlo? Mám něco vyřídit dál?“ Řemeslník odpoví hlasovkou („dvacet dva metrů vinyl, lišty, pošli jí nabídku“) a Bára podá rozpracovanou nabídku (po pilotu, ADR 0042). Když něco chybí (položka není v ceníku), zeptá se jen na to. Když řemeslník neodpoví, připomene se jednou, při večerní uzávěrce.

### 5.4 Dokument podaný do ruky
„Ukaž mi fakturu pro Svobodu.“ Bára ji podá celou: položky, u každé původ, celkem. Řemeslník opraví číslo ťuknutím nebo větou a pošle. Odeslání faktury je rozhodnutí o penězích a musí být od ostatních akcí jasně odlišené.

### 5.5 Místnost se zákazníkem
Většinu komunikace se zákazníky vyřizuje Bára a řemeslníkovi tlumočí. Když chce řemeslník mluvit sám, Bára ho „vezme do místnosti“ se zákazníkem: rozhovor tří, kde je vždy jasné, kdo píše (zákazník, Bára jako AI, nebo řemeslník osobně).
- Když řemeslník píše sám, zpráva odejde beze změny pod jeho jménem.
- Když Báře diktuje („napiš jí, že nabídku pošlu večer“), Bára text učeše, ukáže ho a řemeslník potvrdí.
- Zakázky u jednoho zákazníka jsou kapitoly téhož vztahu (podlaha 2026, koupelna 2024). Rozhovor jde zúžit na jednu kapitolu.
- Z místnosti je vždy jasná cesta zpátky k Báře.

### 5.6 Večer
Bára shrne den a podá k potvrzení tři až pět věcí („Svobodovi 8:00–11:50, faktura odeslaná. Sedí?“). Po potvrzení řekne, že je všechno vyřízeno a kdy se ozve příště. Prázdný stav je úspěch, ne chyba: říká, co Bára dnes udělala a kdy se ozve.

---

## 6. Šuplík

**Proč:** řemeslník potřebuje pocit, že má všechno pod kontrolou a může se podívat sám, bez ptaní.

**Pravidla:**
- Šuplík je **jediné místo, které je záměrně „klasické“**: pevná struktura, která **vypadá pořád stejně a nikdy se sama nemění**. Nic se v něm nepřeskupuje podle toho, co Bára považuje za důležité.
- Vstup je jeden, viditelný odkudkoli z rozhovoru. Bára tam řemeslníka umí i sama vzít („ukážu ti to v šuplíku“).
- Po otevření vstupu je nejdřív vidět rychlý výběr posledních dní a cesta do celého šuplíku.
- V šuplíku jde **hledat** textem i hlasem („Novák faktury“, „kdy jsem byl u Malého“). Výsledkem jsou vždy skutečné záznamy, nikdy Bářin odhad.

**Obsah šuplíku (devět pevných přihrádek, pořadí se nemění):**
1. **Lidé:** zákazníci a jejich vztah, kapitoly zakázek. Přepínač Zákazníci / Ostatní (prodejna, kolega, účetní).
2. **Zakázky:** rozdělané a hotové.
3. **Doklady:** faktury a nabídky.
4. **Peníze:** kdo dluží, co je zaplaceno, souhrn měsíce. Je vidět, když někdo dluží.
5. **Dny:** historie po dnech, každý den shrnutý jednou větou.
6. **Zápisník:** nákup, úkoly, připomínky a poznámky. Přidává se větou Báře, odškrtává ťuknutím.
7. **Ceník:** položky, které Bára používá.
8. **Dohody:** co smí Bára sama, pravidla ve větách („nabídky urguj po 5 dnech“), co se naučila, co čeká na tvoje ano, pevné hranice. Každé pravidlo i naučenou věc jde vrátit.
9. **Co udělala Bára:** deník všeho, co navrhla, odeslala nebo zahodila.

A k tomu **Odnes si všechno**: stažení celého šuplíku kdykoli, bez podmínek.

**Doklad v šuplíku:**
- Vystavený doklad nese viditelnou **pečeť**: číslo, datum a čas vystavení, otisk a větu, že se už nemění. Oprava je jen dobropisem.
- Pod dokladem je jeho příběh: kdo ho odeslal, kdy ho zákazník otevřel, kdy přišla připomínka, zda je zaplaceno.
- Akce: stáhnout, poslat znovu, dobropis.

**Bára v šuplíku:** jen minimálně, jednou nenápadnou nabídkou („Novákovi můžu poslat druhou připomínku. Chceš?“). Šuplík patří řemeslníkovi.

---

## 7. Hraniční chvíle

### 7.1 První spuštění
Seznámení, ne registrační formulář. Bára se představí, řekne, co bude dělat, a zeptá se, jak jí říkat. Pak chce IČO a zbytek si najde sama v ARES („Našla jsem: František Hájek, podlahy, neplátce DPH. Sedí?“). Pak ceník: vyfotit starou nabídku nebo fakturu, nahrát soubor, nebo ho říct. Začíná se textem s možností hlasu. Mluvit na aplikaci při prvním spuštění je trapné. Kalendář, telefon a další oprávnění nabídne Bára až později, když dávají smysl.

### 7.2 Výloha očima zákazníka
Webová stránka řemeslníka (`remeslobot.cz/<řemeslník>`), bez instalace. Nahoře řemeslník (jméno, obor, kde působí) a věta, že teď odpovídá jeho asistentka Bára (AI). Pod tím rozhovor, kde Bára mluví první, představí se jako AI a nabídne rychlé volby (oprava, nabídka, kdy má čas, radši zavolám). Cenu řekne jen jako sazbu z ceníku a orientační rozpětí s jasným „orientačně“. Nabídne dva konkrétní termíny a vysvětlí, že jde o rezervaci, kterou řemeslník potvrdí. Zákazník může poslat fotku. Vždy je dostupné „radši zavolám“.

### 7.3 Když Bára neví nebo se splete
- **Krátce po odeslání** jde akci vrátit („Odeslala jsem Dvořákovi připomínku · vrátit“).
- **Neví:** řekne to otevřeně a zeptá se („Novák píše, že zaplatil hotově. Na účtu to nevidím a sama to potvrdit nemůžu. Dostal jsi to?“). Peníze nikdy nepotvrdí sama.
- **Splete se:** omluví se, řekne přesně co a proč, připraví opravu zákazníkovi ke schválení a zapíše si poučení do Dohod.

---

## 8. Kontext použití

- Řemeslník používá telefon **jednou rukou, v rukavicích, venku na slunci, v autě, na žebříku, v hluku stavby**.
- Hlavní akce musí jít udělat palcem jedné ruky a i v rukavicích.
- Žádná funkce nesmí být dostupná **jen** skrytým gestem (tažení, dlouhé podržení). Každé gesto má i viditelnou alternativu.
- Bez signálu (stavba, sklep) rozhraní ukáže poslední data a řekne, že není online; schvalování a diktát počkají na signál a nic se neztratí, protože návrhy žijí na serveru (ADR 0043).
- Uživatelé jsou často starší a technologiím nedůvěřují. Musí vždy vědět, co se stalo, co Bára udělala a jak to vrátit.

---

## 9. Principy z výzkumu, které platí pro návrh

1. **Stabilita má přednost před adaptivitou.** Co je jednou na nějakém místě, tam zůstává. Rozhraní se nepřeskupuje samo. Mění se jen na přání uživatele („Báro, …“).
2. **Každá Bářina zpráva k rozhodnutí je jednoho ze tří typů:** oznámení (jen informace), otázka (potřebuje odpověď), schválení (potřebuje souhlas, typicky peníze nebo něco pro zákazníka). Typy musí být od sebe poznat a schválení musí být nejvýraznější.
3. **Vyřízená věc nezmizí potichu.** Zanechá stopu v dni („Novák · faktura odeslána · 14:02“).
4. **Každé tvrzení má původ.** U čísel, termínů a stavů je vidět, odkud jsou.
5. **Prázdno je stav s obsahem.** Konec dne říká, co Bára udělala a kdy se ozve, ne prázdnou plochu.
6. **Žádné herní prvky** (série dní, body, odměny). Návrat do aplikace drží rutina (ráno, po návštěvě, večer) a viditelná práce Báry.

---

## 10. Seznam obrazovek k návrhu

| # | Chvíle | Co ukazuje |
|---|---|---|
| 1 | Ráno | Bára začíná den, přehled dne, jedna otázka, složený včerejšek |
| 2 | Zamčená obrazovka | Notifikace s rozhodnutím a odpověď bez otevření aplikace, další zastávka |
| 3 | Po návštěvě | „Jak to dopadlo?“, hlasová odpověď, rozpracovaná nabídka s jedním nejasným údajem |
| 4 | Dokument do ruky | Faktura s původem údajů, úprava čísla na místě, odeslání |
| 5 | Místnost se zákazníkem | Rozhovor tří, kapitoly zakázek, diktát učesaný Bárou ke schválení |
| 6 | Večer | Uzávěrka ke kontrole, „všechno vyřízeno“, rychlý vstup do šuplíku s posledními dny |
| 7 | Šuplík | Hledání, devět pevných přihrádek, „Odnes si všechno“ |
| 8 | Šuplík › Peníze | Souhrn měsíce, kdo dluží a stav připomínek, naposledy zaplaceno, jedna Bářina nabídka |
| 9 | Šuplík › Doklad | Doklad s pečetí, příběh dokladu, akce |
| 10 | První spuštění | Seznámení, jméno, IČO z ARES, ceník z fotky |
| 11 | Výloha (zákazník, web) | Řemeslník, Bára jako AI, cena a orientační rozpětí, dva termíny, „radši zavolám“ |
| 12 | Bára neví / splete se | Vrácení akce, otevřená otázka, omluva s opravou ke schválení |

**Ukázková data:** řemeslník František Hájek (podlahář, Praha 6), zákazníci Horáková (zaměření vinylu, Dejvice), Svoboda (pokládka, Bubeneč), Novák (nezaplacená faktura 2 375 Kč), Dvořák (nabídka bez reakce), Kučerová (obhlídka v úterý), Malý (zaplaceno). Ceny: pokládka vinylu 350 Kč/m², lišty 120 Kč/m, práce 650 Kč/h.
