# Remeslobot: co v návrhu ještě chybí (kolo 2)

> Podklad pro Claude Design. Navazuje na `ui-podklady.md`. Popisuje **co** a **jak se chová**, ne jak to vypadá: vizuální systém (sekce 7, 8, 15 návrhu) platí dál.
> Vychází z exportu návrhu 1. 11. 2026 (sekce 7–28) porovnaného s vizí v4. Všechny tři části jsou zadání. Část C obsahuje rozhodnutí zakladatele z 1. 11. 2026.

---

## A. Drobné každodenní věci

Malé věci, které dělá každý dobrý asistent a které v součtu udělají nejvíc práce. Pro všechny platí stejný vzor:

1. **Řekneš to Báře** jednou větou, hlasem nebo textem („přidej na nákup silikon“).
2. **Bára podá blok** v rozhovoru, ze kterého je vidět, co si zapsala.
3. **Odškrtáváš sám**: ťuknutím na řádek, nebo větou („lepidlo mám“). Odškrtnutí jde vrátit.
4. **Bára odškrtne sama jen to, co pozná z reality** (například vyfocená účtenka z prodejny obsahuje lepidlo), a řekne to. Nikdy nehádá.
5. **Všechno je dohledatelné v šuplíku** a nic se tam samo nepřeskupuje.

### A1. Nákupní seznam (materiál)
- Vzniká třemi cestami: větou („na nákup silikon a dvě balení lepidla“), z nabídky nebo zaměření („k Horákové bude potřeba 14 m lišt a lepidlo, dát na seznam?“) a z ranního „co vzít s sebou“.
- U položky je vidět, ke které zakázce patří a odkud se vzala (z nabídky, řekl jsi v 7:10).
- Jeden společný seznam, který jde zúžit na zakázku („co potřebuju ke Svobodovi“).
- Seznam jde jedním ťuknutím poslat ven pod tvým jménem: do prodejny, kolegovi, manželce. Bára se pod něj nepodepisuje.
- Ve chvíli nákupu musí jít seznam ovládat jednou rukou s vozíkem v druhé: velké řádky, odškrtnutí ťuknutím kamkoli na řádek.
- Odškrtnuté položky se složí na konec a nezmizí, dokud seznam nevyčistíš („nákup hotový“).

### A2. Úkoly bez času
- „Musím vrátit míchačku do půjčovny“, „objednat vzorník pro Horákovou“. Úkol nemá čas, na rozdíl od připomínky.
- Bára je nepřipomíná pořád. Zmíní je jednou ráno, když se hodí („cestou jedeš kolem půjčovny“), a ve večerním shrnutí počet otevřených.
- Úkol jde přepnout na připomínku větou („připomeň mi to v pátek“) a naopak.
- Úkol může patřit k zakázce nebo k ničemu.

### A3. Připomínky
Blok 7c už existuje. Doplnit:
- relativní čas („za 20 minut“, „po obědě“, „zítra až skončím u Svobody“);
- opakované („každý měsíc podklady účetní“);
- odložení z notifikace („za hodinu“, „zítra ráno“);
- přehled všech připomínek a úkolů na jednom místě: přihrádka Zápisník (C7).

### A4. Zaměření jako blok (klíčové pro podlaháře, po pilotu)
- V pilotu krystalizuje jen faktura, položka a termín; zaměření z diktátu je další modul vět po pilotu (ADR 0042).
- Diktuješ na místě: „obývák pět dvacet krát čtyři, chodba tři krát jedna dvacet, dveře dvakrát“. Bára skládá místnosti s rozměry, plochou a počtem metrů lišt.
- U každého čísla je původ (řekl jsi v 14:12) a co je nejasné, je označené („chodba: jedna dvacet, nebo dvacet?“).
- Prořez jako pravidlo („k vinylu přidávej 8 %“), které se uloží do Dohod.
- Ze zaměření jedním potvrzením vznikne nabídka a materiál na nákupní seznam.
- Zaměření se uloží k zakázce a jde ho podat znovu („kolik měla Horáková chodba?“).

### A5. Účtenky a výdaje
- Vyfotíš účtenku z prodejny. Bára ji přečte a zeptá se, ke které zakázce patří (když to nepozná z kontextu).
- Materiál z účtenky nabídne přeúčtovat do faktury zákazníkovi („lepidlo 1 970 Kč dát do faktury Svobodovi?“).
- Účtenka jde do měsíčních podkladů pro účetní.
- Nečitelnou položku označí a zeptá se jen na ni.

### A6. Osobní blok v kalendáři
- „V pátek odpoledne mám doktora“, „v úterý vezu dceru“. Bára čas zablokuje, ve výloze ho nenabídne a zákazník nevidí důvod, jen že termín není volný.
- Soukromé položky se nezobrazují mezi zakázkami v šuplíku ani v deníku Báry jinak než jako „soukromé“.

### A7. Lidé, kteří nejsou zákazníci
- Dodavatel, prodejna, kolega, pomocník, účetní. „Zavolej Pepovi z prodejny“, „pošli Pepovi nákupní seznam“.
- Bára je nikdy neoslovuje sama a nikdy jim nepíše jako AI za tebe, pokud to výslovně neřekneš.
- V šuplíku v Lidech je přepínač pohledu Zákazníci / Ostatní (nanejvýš jeden přepínač, jak platí pro přihrádky).

### A8. Poznámky
- „Zapiš si, že u Horákové je v chodbě nerovný podklad.“ Patří-li k člověku, jde do „Co si pamatuju“ u něj (to už existuje).
- Poznámka, která nepatří nikomu („nová lepička stojí 2 400 u Pepy“), se uloží jako obecná a jde ji najít přes lištu „Zeptej se Báry“.

### A9. Předání zakázky
- Po dokončení může Bára nabídnout krátký předávací protokol: co se udělalo (z nabídky), fotky po, podpis zákazníka prstem na tvém telefonu, kopie zákazníkovi odkazem.
- Volitelné, zapíná se větou. Uloží se k zakázce a jde do příběhu dokladu.

### A10. Cesty do Báry mimo aplikaci
Většina drobností vzniká, když aplikace není otevřená. Navrhni:
- **Sdílení do Báry** ze systémového sdílení: fotka, PDF, SMS nebo e-mail od zákazníka („Přepošli parťákovi“ z vize). Bára se zeptá jen na to, co nepozná (ke kterému zákazníkovi).
- **Mikrofon na zamčené obrazovce a na ploše** (widget) a hlasová zkratka systému. Jedno stisknutí, mluvíš, Bára zapíše.
- **Foťák a přílohy v liště.** Spodní lišta má teď jen pole a mikrofon. Kde se fotí zaměření, účtenka nebo fotka „před“? Cesta musí být viditelná, ne jen gestem.
- Ekvivalenty na Androidu: trvalá notifikace místo živé aktivity, otisk prstu místo Face ID, sdílení a widgety podle Androidu. Aplikace je od prvního dne pro obě platformy.

---

## B. Chvíle z vize, které v návrhu nejsou

### B1. Výloha jako rozhovor
Sekce 18a ukazuje řemeslníka, ceny a tlačítko „Napsat“. Chybí to podstatné, co se děje po něm:
- Bára mluví první, představí se jako AI a nabídne rychlé volby: „Mám problém, potřebuju opravu“, „Chci nabídku na větší práci“, „Kdy má pan Hájek čas“, „Radši zavolám“.
- Doptá se (fotka, kde, jak naléhavé).
- Cena jen jako sazba z ceníku, při uvedené ploše orientační rozpětí s výslovným „orientačně“.
- Dva konkrétní termíny zaměření z kalendáře, s vysvětlením, že jde o rezervaci, kterou pan Hájek potvrdí.
- Zákazník pošle fotku.
- „Radši zavolám“ je dostupné vždy.

### B2. Mimo scénář
Zákazník chce slevu, reklamuje nebo tvrdí „pan Hájek říkal padesát procent“. Bára má jedinou možnou akci:
- **Zákazníkovi:** „Tohle vám radši řekne pan Hájek sám, napíšu mu to.“
- **Tobě:** otázka s citací zákazníka a návrhem odpovědi („Horáková chce slevu 10 %. Co jí mám říct?“), plus „odpovím sám“.

### B3. „S ní mluvím jen já“
- V místnosti se zákazníkem jde jednou větou nebo ťuknutím přepnout režim, kdy Bára za tebe zákazníkovi nic neříká: na zprávu odpoví jen předáním („Tohle vám řekne pan Hájek sám, napíšu mu to.“), v hovoru ho vysloví a vezme vzkaz, a odpověď ti připraví jako návrh (vize 3.2, ADR 0041).
- Režim je v místnosti trvale vidět a jde vypnout.
- Totéž opačně: „Horákové odpovídej sama.“

### B4. Soukromý, nebo pracovní hovor
- Číslo z tvých kontaktů, které není v šuplíku, je soukromé. Bára jen řekne „pan Hájek vám zavolá zpátky“, nic nezjišťuje a dá ti vědět.
- Neznámé číslo: „Voláte kvůli práci, nebo panu Hájkovi osobně?“
- Člověk, který je soukromý i zákazník (tchán si objedná podlahu): Bára se tě jednou zeptá, jestli od něj brát hovory.
- V záznamu hovoru je vidět, že Bára na začátku ohlásila, že je AI a že se hovor nahrává. Živý hovor v aplikaci s převzetím (21a) je až v další fázi.

### B5. Další šablony Hlídače
Sekce 28 ukazuje rezervaci bez potvrzení. Ze šablon z vize chybí:
- **Hotovo, nevyfakturováno:** „U Svobody jsi skončil ve čtvrtek. Fakturu jsem připravila z nabídky, pošlu?“
- **Rozpracované bez pohybu:** „Dvořák deset dní mlčí. Čekáme na něj, nebo to padlo?“ s odpověďmi Čekáme / Padlo. „Padlo“ zakázku uzavře jako ztracenou, bez dalších připomínek.
- **Termín zítra bez potvrzení:** zákazníkovi „Zítra v 8:00 u vás, platí?“, tobě ráno materiál z nabídky.
- **Poptávka bez rozhodnutí:** „Kučerová čeká od včera.“
- **Upomínky po stupních:** první milá, druhá důraznější, po třetí návrh dalšího kroku tobě (zavolat, splátky, nechat být).

### B6. Pravidla, jak vznikají a zanikají
Sekce 23 řeší úroveň samostatnosti. Chybí:
- **Pravidlo z věty:** „Tchánovi nikdy nepřipomínej.“ Bára ho zopakuje vlastními slovy a nechá potvrdit.
- **Pravidlo z pozorování:** „Všimla jsem si, že Dvořákovi voláš po týdnu ticha. Mám to hlídat?“
- **Pravidlo, které třikrát zahodíš, se samo vypne a řekne to.**
- **Návrh změny ceny z chování:** „Posledních 5 faktur jsi pokládku účtoval 380, v ceníku je 350. Změnit?“

### B7. Nabídka odmítnutá nebo k úpravě
- Zákazník nabídku odmítne nebo napíše „Mám dotaz“ (18b). Co vidíš ty a co Bára navrhne.
- Úprava nabídky: vznikne nová verze, původní zůstává v příběhu a zákazníkovi přijde nový odkaz.

### B8. Oprava vystavené faktury
Tlačítko „Vystavit dobropis“ existuje (10d), tok ne:
- „Svobodovi jsem tam dal špatně metry.“
- Bára vysvětlí, že vystavená faktura se nemění.
- Připraví dobropis a novou fakturu ke schválení a zprávu zákazníkovi.
- V příběhu dokladu jsou všechny tři věci propojené.

### B9. Sloučení dvou záznamů
„Vypadá to jako stejný Novák. Sloučit?“ Návrh vzniká jen ze shody jména a adresy a nikdy se neprovede sám. Liší se od sekce 24: tam jde o výběr mezi dvěma lidmi, tady o jednoho člověka zapsaného dvakrát.

### B10. Účetní
Blok 7h posílá podklady účetní. Chybí, co účetní dostane: odkaz bez aplikace, měsíční balík (PDF, ISDOC, CSV) a hledání nad doklady.

### B11. První dny a prázdno
- **První ráno po onboardingu:** šuplík je skoro prázdný a Bára nemá co hlásit. Co řekne a co nabídne (například „pošli mi odkaz na výlohu zákazníkům“).
- **První týden:** jak Bára postupně ukazuje, co umí, bez návodů a bez herních prvků.

### B12. Předplatné skončilo
Pilot skončí nebo neprojde platba. Co Bára řekne tobě, co se stane s výlohou a hovory (zákazník nesmí zůstat bez odpovědi) a že šuplík jde vždy stáhnout.

### B13. Přístupnost jako chování
Velké systémové písmo a čtečka obrazovky: bloky se nesmí rozpadnout a každá akce musí mít popis. Hlasové ovládání je pro tuto skupinu hlavní cesta, ne doplněk.

---

## C. Rozhodnuto 1. 11. 2026: zapracuj do návrhu

### C1. Adresa výlohy
Všechny odkazy pro zákazníka běží na `remeslobot.cz/<jméno>`: výloha, nabídka, rezervace i faktura (`remeslobot.cz/hajek`, `…/hajek/n/018`, `…/hajek/r/kucerova`, `…/hajek/f/042`). Nahoře na stránce je vždy řemeslník, Remeslobot je jen v patičce spolu s označením, že odpovídá AI. Vlastní doména řemeslníka v návrhu není.

### C2. E-mail
Výchozí cesta je vlastní adresa Báry (`hajek@remeslobot.cz`). Faktury a nabídky jdou odtud a odpovědi zákazníků přicházejí sem. Čtení řemeslníkovy schránky je **volitelný přístup**: jde zapnout a vypnout, a návrh musí fungovat i bez něj. Jestli ho Bára bude mít, je zatím otevřené.

### C3. Banka a WhatsApp
V mockupu zůstávají. Navrhni ale i pilotní variantu bez nich, protože pilot začne bez banky i bez WhatsAppu:
- **Bez banky:** před každou upomínkou se Bára zeptá „Novák zaplatil?“ s odpověďmi Ano / Ne, připomeň. „Zaplaceno“ pak nese původ „řekl jsi 9:14“, ne „banka“.
- **Bez WhatsAppu:** zprávy zákazníkům jdou SMS nebo e-mailem.

### C4. Přístupy postupně, ne v onboardingu
Onboarding chce jen to, bez čeho Bára nemůže začít: hlas a jméno, oslovení, živnost z ARESu, ceník z fotky a oznámení (s vysvětlením proč). Kalendář, přesměrování hovorů, kontakty, e-mail, banka, poloha a galerie přijdou později. Každý přístup:
- přijde jako **jedna bublina ve chvíli, kdy dává smysl**, s jednou větou, co z toho budeš mít;
- „Teď ne“ si Bára zapamatuje a dva týdny se neptá;
- všechny přístupy jdou zapnout i vypnout v Účtu (22a).

| Přístup | Kdy se Bára zeptá |
|---|---|
| Kalendář | První poptávka chce termín: „Kučerová chce zaměření. Když mi dáš kalendář, nabídnu jí volno sama.“ |
| Přesměrování nepřijatých hovorů | Po prvních dnech, nebo když zákazník napíše, že se nedovolal: „Když nestihneš hovor, vezmu ho já. Nastavíme to? Zabere to dvě minuty.“ Navazuje **průvodce přesměrováním u operátora** (kód nebo nastavení v telefonu, ověřovací hovor). |
| Kontakty | Spolu s hovory: „Abych poznala, kdo ti volá soukromě, potřebuju kontakty. Soukromé hovory nikdy nevezmu.“ |
| E-mail | Až zákazník napíše na starou adresu řemeslníka a ten mu to přepošle (C2, otevřené). |
| Banka | Po několika otázkách „zaplatil?“: „Kdybys mi dal banku, uvidím platby sama a nebudu se ptát.“ |
| Poloha | Později: „Když mi dovolíš polohu u zakázek, zapíšu ti hodiny sama.“ |
| Galerie | Po první fotce poslané ručně: „Mám si fotky ze zakázek brát z galerie sama?“ |

### C5. Rezervace bez potvrzení: rytmus
Tímhle se mění chování sekce 28. Teď Bára po dvou dnech zákazníkovi napíše, že se řemeslník ozve osobně, a nechá ho čekat dál. To nechceme, protože zákazník tak neví, na čem je, a odejde ke konkurenci.

**Proč je to takhle:**
- **Bára termín nikdy nepotvrdí sama.** Kalendář nezná všechno: řemeslník může mít domluvenou práci jen v hlavě nebo vědět, že se zakázka protáhne. Potvrzení je jeho slib zákazníkovi.
- **Zákazník ale nesmí zůstat viset.** Nejpozději druhý den v poledne musí vědět, na čem je. Buď má potvrzený termín, nebo dostane omluvu a dva jiné termíny.
- **Mlčení řemeslníka nikdy neznamená souhlas.** Když nereaguje, termín se uvolní. Sám se nepotvrdí.
- **Zprávy, které Bára zahajuje sama, nejdou zákazníkům mimo 8–18** (tiché hodiny); odpověď zákazníkovi, který napsal nebo volá první, odejde hned (vize 4.3, ADR 0041). Řemeslníkovi nic mimo jeho pracovní dobu.

Bára smí sama rezervovat jen **zaměření** (krátké okno z kalendáře), nikdy práci. Čas je v kalendáři do potvrzení podržený jako návrh: řemeslník ho vidí, ve výloze se už nenabízí.

**Stavy k návrhu:**
1. **U řemeslníka:** bublina ke schválení v rozhovoru, oznámení na zamčené obrazovce (typ „schválení“) a jejich postupně naléhavější znění podle tabulky.
2. **U zákazníka na stránce rezervace:**
   - čeká na potvrzení (s časem, dokdy se ozveme);
   - potvrzeno;
   - termín uvolněn a nabídka dvou jiných termínů;
   - zrušeno zákazníkem.
3. **Výsledek v rozhovoru u řemeslníka po poledni:** stopa „Kučerové jsem termín uvolnila a nabídla čt 10:00 a pá 8:00“. Když si zákazník vybere nový termín, začíná rytmus znovu.

| Kdy | Řemeslníkovi | Zákazníkovi |
|---|---|---|
| Hned po rezervaci | Bublina ke schválení a oznámení: Potvrdit / Jiný čas / Odmítnout | „Žádost máme, pan Hájek ji potvrdí.“ |
| 17:00 | Druhé oznámení | nic |
| 20:00 | Poslední připomínka dne | nic |
| Ráno 7:00 | Oznámení | v 8:00 (tiché hodiny): „Ještě potvrzujeme, ozveme se do poledne.“ |
| 12:00 bez potvrzení | „Kučerové jsem termín uvolnila a nabídla jiný.“ | Omluva a dva další volné termíny z kalendáře jako nová žádost. |

- Když rezervace přijde večer, 17:00 a 20:00 odpadnou a zůstane ranní připomínka a poledne dalšího dne.
- Stránka rezervace u zákazníka (28b) vždy říká, dokdy se dozví odpověď.
- Upravit karty 28a a 28b:
  - 28a: „Když to do zítřka do 12:00 nepotvrdíš, termín uvolním a nabídnu jí jiný. Za tebe ho nepotvrdím.“
  - 28b: „Pan Hájek termín potvrdí do zítřka do 12:00. Když to nestihne, nabídneme vám jiný.“

### C6. Kdy je potřeba Face ID
Opravuje rozpor v sekci 16. Text tam říká, že peníze chtějí Face ID, ale 16c posílá fakturu bez odemčení. Rozhodnutí nemá zdržovat: většina věcí se vyřídí jedním ťuknutím. Kde jde o peníze zákazníka nebo nevratný krok, chceme pojistku proti omylu v kapse nebo v rukavicích.

Pravidlo: **ověření obličejem (na Androidu biometrie nebo PIN) je potřeba, když akce vytvoří nebo změní částku, kterou zákazník platí, nebo když nejde vrátit.** Ověření proběhne přímo na zamčené obrazovce, bez otevření aplikace.

| Bez ověření (ťuknutí nebo hlas) | S ověřením |
|---|---|
| odpověď na otázku | vystavení a odeslání faktury |
| návrh nebo potvrzení termínu | dobropis |
| zpráva zákazníkovi bez peněz | odeslání nabídky s cenou |
| upomínka k už vystavené faktuře (částku nemění) | sleva, změna ceníku |
| připomínky, nákup, úkoly | zvýšení samostatnosti u čehokoli s penězi |
| | smazání čehokoli, smazání účtu |

- 16c: tlačítko „Schválit a poslat“ ukáže, že se ověří obličejem. Text sekce 16 tomu odpovídá.
- Když řemeslník u faktury řekne hlasem „jo, pošli“, Bára odpoví „Na tohle potřebuju tvůj obličej“ a vyvolá ověření.

### C7. Šuplík: přejmenování a nová přihrádka

**„Jak to dělám já“ → „Dohody“.**
- Bára je člověk a s asistentkou se člověk domlouvá.
- Název pokryje i to, co nejsou tvoje zvyky: co smí Bára sama, co se naučila a pevné hranice.
- Další možnosti: „Jak to máme domluvené“, „Naše dohody“.

Dohody jsou jedna stránka s pěti oddíly v pevném pořadí:
1. **Co smí Bára sama.** Úrovně samostatnosti po druzích práce (dnešní 23a), zamčené řádky se zámkem a důvodem.
2. **Pravidla.** Věty řemeslníka s původem: „Nabídky urguj po pěti dnech“ (řekl jsi 3. 9.), „Tchánovi nikdy nepřipomínej“. Každé jde zrušit.
3. **Co se naučila.** Měkké věci, které se učí sama: tón, zkratky („kolínko“ = položka X), kdy máš klid, prořez k vinylu. S původem, každá jde zapomenout větou „tohle zapomeň“.
4. **Čeká na tvoje ano.** Návrhy od Báry, které ještě nepotvrdil: nové pravidlo z pozorování, změna ceny z chování, víc samostatnosti. Když nic nečeká, oddíl se nezobrazí.
5. **Pevné hranice.** Nejdou vypnout: peníze sama nikdy nepotvrdí, vždy řekne, že je AI, zákazníkům sama nezačne psát mimo 8–18 a má strop zpráv, které zákazníkovi sama zahajuje, slevu, storno ani doklad neudělá sama.

**Nová přihrádka „Zápisník“** pro drobnosti z části A.
- Jedna stránka se čtyřmi oddíly v pevném pořadí: Nákup, Úkoly, Připomínky, Poznámky.
- Každý oddíl ukazuje otevřené položky, hotové se složí na konec.
- U položky je vidět zakázka a původ.
- Nic se tu nevyplňuje: přidává se větou Báře, odškrtává se ťuknutím.

**Šuplík má devět pevných přihrádek** v tomto pořadí: Lidé, Zakázky, Doklady, Peníze, Dny, Zápisník, Ceník, Dohody, Co udělala Bára. Pod nimi Odnes si všechno a Účet a předplatné. Pořadí se nikdy samo nemění.

---

## D. Kolo 3: opravy po exportu (sekce 28–33)

Části A, B a C jsou zapracované. Zbývají rozpory uvnitř návrhu a pár chybějících chvil.

### D1. Rozpory uvnitř návrhu
1. **Hlídač je mimo šuplík.**
   - 30f zavádí „Šuplík › Hlídač“ jako desáté místo, přitom šuplík má devět pevných přihrádek. Šablony Hlídače patří do Dohod, do oddílu „Pravidla“: každá šablona je pravidlo ve větě s původem („ze šablony podlahářů“) a jde vypnout.
   - Věta „Bára přidává nové sama“ neplatí. Bára nová pravidla jen navrhne v oddílu „Čeká na tvoje ano“ a řemeslník je potvrdí.
2. **Šablony v 30f si odporují s jinými sekcemi:**
   - Nepotvrzená rezervace: „připomene po 1 dni, zákazníkovi napíše po 2“ odporuje rytmu v 28. Správně je „připomíná do zítřka 12:00, pak termín uvolní a nabídne jiný“.
   - Zákazník čeká na odpověď: má být po 2 hodinách v pracovní době, ne po 4.
   - Chybí šablony: Hotovo, nevyfakturováno („U Svobody jsi skončil ve čtvrtek. Fakturu jsem připravila z nabídky, pošlu?“), Rozpracované bez pohybu („Dvořák deset dní mlčí. Čekáme, nebo to padlo?“), Termín zítra bez potvrzení („Zítra v 8:00 u vás, platí?“), Poptávka bez rozhodnutí („Kučerová čeká od včera“).
   - „Po předání poprosí o fotku a recenzi“ je zpráva zákazníkovi navíc. Výchozí úroveň má být „vždy se zeptej“ a šablona je ve výchozím stavu vypnutá.
3. **Sleva v Dohodách se tluče s pevnou hranicí.** 33b navrhuje „Malému počítat 10 % rovnou“ a o kus níž stojí „Slevu neudělá sama“. Návrh nahraď změnou ceny z chování: „Posledních 5 faktur jsi pokládku účtoval 380 Kč, v ceníku je 350. Změnit ceník?“ (potvrzuje se obličejem).
4. **Chybí ověření obličejem tam, kde ho pravidlo z 16g chce:**
   - 30g „Vystav dobropis a pošli“;
   - 30b „Dej 5 %“ (sleva mění částku);
   - 33b „Ano“ u návrhu s cenou.

   U všech tří ať je vidět, že se ověří obličejem.
5. **Staré obrazovky po přejmenování:**
   - 10b má v nadpisu pořád „osm pevných přihrádek“, správně je devět.
   - 11g „Dohody · pravidla ve větách“ je stará verze s jinou strukturou. Nahraď ji 33a/33b, nebo ji smaž.
6. **Čísla u Horákové nesedí** a podlahář to pozná na první pohled. Sjednoť na jednu sadu a nech ji spočítat, ne odhadnout:
   - Plocha: 29c má 24,6 m², 18b a 9a mají 22 m².
   - Lišty: v 29c je po místnostech 16,2 + 8,4 = 24,6 m, ale celkem „bez dveří“ 22,8 m, takže dveře jsou odečtené dvakrát. 29a má lišty 16 m, 18b má 14 m.
   - Vinyl: 29a objednává 24 m² (11 balení), přestože se zaměřením a prořezem 8 % vychází 26,6 m².

### D2. Výloha jako rozhovor (30a) potřebuje doplnit
- **První věta Báry musí říct, že je AI** („Dobrý den, jsem Bára, asistentka pana Hájka. Jsem AI…“). Popisek v hlavičce nestačí, AI se musí ohlásit v první zprávě každého kanálu.
- **Rychlé volby pod první zprávou:** „Mám problém, potřebuju opravu“, „Chci nabídku na větší práci“, „Kdy má pan Hájek čas“, „Radši zavolám“. „Radši zavolám“ je dostupné vždy.
- **Orientační cena:** zákaznice napsala 12 m² vinylu, takže Bára řekne sazbu a rozpětí („pokládka od 350 Kč/m², za 12 m² orientačně 4–5 tisíc za práci, přesná cena po zaměření“).

### D3. Chvíle z části B, které pořád chybí
- **B6** Pravidlo z věty: řemeslník řekne „Tchánovi nikdy nepřipomínej“, Bára ho zopakuje vlastními slovy a nechá potvrdit. Pravidlo, které třikrát zahodí, se samo vypne a Bára to řekne.
- **B7** Zákazník nabídku odmítne nebo napíše „Mám dotaz“. Úprava nabídky vytvoří novou verzi, původní zůstává v příběhu.
- **B9** „Vypadá to jako stejný Novák. Sloučit?“ Návrh, nikdy automaticky.
- **B10** Co dostane účetní: odkaz bez aplikace, měsíční balík a hledání nad doklady.
- **B12** Předplatné skončilo nebo neprošla platba: co se stane s výlohou a hovory a že šuplík jde vždy stáhnout.
- **B13** Velké systémové písmo a čtečka obrazovky: ukaž aspoň jednu obrazovku rozhovoru a jeden blok ve velkém písmu.
- **A10** Android: widget a trvalá notifikace místo živé aktivity, aspoň jedna ukázka.

---

## E. Kolo 4: úpravy podle technického researche (`docs/research/04-rn-nativni-plochy.md`)

Platformy (iOS i Android) neumí všechno, co návrh slibuje. Tohle uprav, ať návrh neukazuje něco, co nepůjde postavit.

### E1. Face ID u peněz (16c, 16f, 16g, C6)
Ověření obličejem nejde provést úplně bez aplikace. Nový průběh:
- Řemeslník ťukne na „Schválit“ v oznámení.
- Telefon na okamžik ukáže **jen krátký potvrzovací list**, ne celou aplikaci: komu, co a částku.
- Proběhne Face ID (na Androidu otisk nebo PIN).
- List zmizí a telefon zůstane na zamčené obrazovce.

Změny v textech:
- V 16c, 16f a 16g nahraď „telefon zůstane zamčený / bez odemčení“ textem „ověří obličejem v krátkém potvrzení s částkou“.
- Navrhni ten potvrzovací list: hlavička Báry, příjemce, co odejde, částka, Face ID, zrušit.
- Akce bez peněz (odpovědi, termíny, zprávy bez peněz) zůstávají jedním ťuknutím bez otevření.

### E2. Mikrofon mimo aplikaci (29i, A10, 16d)
Nahrávání přímo ze zamčené obrazovky nebo z widgetu bez otevření aplikace v pilotu nebude.
- Widget, ovládací prvek, Action button i zkratka na ikoně otevřou **aplikaci rovnou do nahrávání**. Na zamčeném iPhonu po Face ID.
- 29i: „Jedno ťuknutí = Bára poslouchá, bez otevření aplikace“ změň na „Jedno ťuknutí otevře Báru rovnou v poslechu“.
- 16d (hlasová odpověď na otázku bez odemčení): systém umí jen **nadiktovaný text** do pole odpovědi, ne nahrávku. Ukaž to jako diktování do textové odpovědi v oznámení.

### E3. Hlasová zkratka (A10)
Siri neumí česky, takže nic jako „Hej Siri, řekni Báře…“. Hlasová zkratka je **tlačítko**: Action button, ovládací prvek v Ovládacím centru, widget, nebo dlouhé podržení ikony aplikace. Nikde v návrhu nepiš o hlasovém příkazu systému.

### E4. Android: další zastávka (34k)
Trvalá notifikace s další zastávkou jde na Androidu odsunout. Bára ji po odsunutí ten den znovu nezobrazí. Výrazný „čip“ v horní liště je jen pro stav „jedeš k zákazníkovi“ nebo „jsi na zakázce“, ne pro plán dne.

### E5. Kontakty (32d)
Na iOS může řemeslník sdílet jen část kontaktů. Číslo, které Bára nevidí, pro ni není „soukromé“, ale „nevím“.
- Ve 32d přidej volbu „Vybrat jen některé kontakty“.
- U neznámého čísla, které se ozve poprvé, ukaž, že ho jde označit jako soukromé.
- Před systémovou výzvou je vždy vysvětlení (karta 32d), to Google vyžaduje.
