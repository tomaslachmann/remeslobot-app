# 08 – Dojezdy: geocoding, trasy a časy jízdy pro Česko

*Stav k 21. 11. 2026, rešerše pro #143 (krok 1: rešerše, ADR, rozpad na tickety; žádný kód). Čerpáno z veřejných stránek poskytovatelů a z veřejných podmínek. Žádné placené volání, účet, klíč ani přijetí podmínek. Jediné skutečné volání byly dva dotazy na veřejnou bezplatnou službu ČÚZK (bez registrace). Odkazy jsou u každého tvrzení; co jsem nemohl ověřit, je výslovně řečeno. Právní výklad podmínek není právní rada, před prvním zákazníkem ho má potvrdit zakladatel nebo právník (#163).*

## TL;DR

- **Co už stojí (sloučené #816, #817, #818, #819):** geocoding přes port `App\Domain\Geocoding` s ovladačem Google Places (New) a vlastní OSRM s mapou ČR za portem `App\Domain\Routing`. Zbývá bod 5 z #143: nabízení časů podle dojezdů, a k němu rozhodnutí o špičce, rezervě a výběru člena firmy.
- **Cena není problém.** Při odhadu z #816 (200 řemeslníků × 50 nových adres) je Google Places na hraně bezplatných limitů, OSRM stojí jen server (asi 0,7 GB RAM, 1 GB disku, měřeno v #119).
- **Problém jsou podmínky, ne ceny.** Google v podmínkách pro EHP (naše fakturační adresa) dovoluje ukládat jen `place_id` trvale a souřadnice nejvýš 30 dní, a zakazuje poskytovat Googlu osobní údaje koncových uživatelů; adresa zákazníka je osobní údaj. Mapy.cz API zakazují ukládat a cachovat výsledky API vůbec, takže se pro `JobSite` s polohou nehodí.
- **Nový kandidát, který #816 neznal:** bezplatná služba ČÚZK nad registrem adres RÚIAN (a otevřená data RÚIAN pod CC BY 4.0). Zná české adresy včetně čp/čo, nic neúčtuje a výsledek smíme ukládat. Kvalitu je potřeba změřit na vzorku adres od skutečných řemeslníků.
- **Doporučení:** pro pilot ponechat Google Places + OSRM (už je hotové), do prvního skutečného zákazníka změřit RÚIAN jako druhý ovladač za stejným portem a rozhodnout. Dopravní špičku řešit bez placeného API: Bára dostane čas jízdy bez provozu s tím, že jde o bezprovozní čas, a rezervu určuje sama (ADR 0041). Google Routes s dopravou přidat až po změřené potřebě. Rozhodnutí a otázky jsou v ADR 0046 (návrh).

## 1. Co potřebujeme (zadání)

Zakladatel 2. 11. 2026, doslova: „musíme počítat i vzdálenosti. nemuzeme pocitat 15 minut, kdyz bude hodinova vzdalenost mezi misty....“, „my na tohle vse potrebujeme poradny stack a ne random veci“. 6. 11.: nejdřív adresa přes geocoding, pak schůzky podle vzdálenosti od bydliště, pracoviště a ostatních schůzek, „must have v pilotu“. 19. 11. („Důvod, ne podmínka“): kód termín bez adresy neblokuje, Bára si o adresu řekne sama.

Z toho plynou čtyři schopnosti:

1. **Geocoding:** z adresy, jak ji řekl člověk, ověřené místo s polohou (české adresy, číslo popisné a orientační).
2. **Dojezd:** doba jízdy autem a kilometry mezi dvěma polohami (`DrivingRoute`, CONTEXT.md). Když ho nejde zjistit, Bára se zeptá a neodhaduje.
3. **Více dojezdů najednou:** pro nabídku času je potřeba dojezd od domu a od ostatních zakázek několika dnů, tedy jeden dotaz „odkud kam“ s mnoha prvky (matice).
4. **Čas dne:** jede se jinak v 7:30 než v 11:00. Tohle je otevřená věc (špička).

## 2. Co v repu je

| Věc | Stav | Zdroj |
|---|---|---|
| Port `Geocoding`, ovladač Google Places (New): `places:autocomplete` + `places/{id}` s maskou `id,formattedAddress,addressComponents,location` | sloučeno (#816) | `apps/api/app/Domain/Geocoding/` |
| Paměť poloh po firmách: `place_id` a souřadnice, 28 dní | sloučeno | ADR 0040, `config/geocoding.php` |
| Port `Routing`, ovladač OSRM (profil auto, MLD, mapa ČR z Geofabriku), `GET /route/v1/driving` mezi dvěma body, `radiuses` proti bodům za hranicí | sloučeno (#817) | `apps/api/app/Domain/Routing/`, `docker/osrm/` |
| Měření OSRM: za běhu asi 640 MiB, graf 953 MiB, stavění špička 4,02 GiB RAM po dobu asi 3 minut | zapsáno v #119 | komentář v #119 |
| Dotaz na dojezd mezi dvěma body; **matice (jeden zdroj, víc cílů) není** | chybí | `RoutingEngine::between()` |
| Nabízení časů podle dojezdů, `TODO(#143)` v `AlternativeSlots.php`, `ProposeAppointmentTime.php`, `HoldScene.php`, `MemberHomeBases.php` | otevřené | `git grep 'TODO(#143)'` |

## 3. Kandidáti

### 3.1 Google Maps Platform (Places New, Geocoding, Routes)

**Cena** ([ceník](https://developers.google.com/maps/billing-and-pricing/pricing), USD za 1 000 volání v pásmu do 100 000 za měsíc, pak klesá):

| SKU | Zdarma měsíčně | Cena |
|---|---|---|
| Places Autocomplete Requests | 10 000 | 2,83 |
| Place Details Essentials | 10 000 | 5,00 |
| Geocoding | 10 000 | 5,00 |
| Routes: Compute Routes Essentials | 10 000 | 5,00 |
| Routes: Compute Routes Pro (provoz) | 5 000 | 10,00 |
| Routes: Compute Route Matrix Essentials | 10 000 prvků | 5,00 za 1 000 prvků |
| Routes: Compute Route Matrix Pro (provoz) | 5 000 prvků | 10,00 za 1 000 prvků |

Matice se [účtuje za prvek](https://developers.google.com/maps/documentation/routes/usage-and-billing), tedy počet zdrojů × počet cílů. Dopravě vědomé směrování (`TRAFFIC_AWARE`, `TRAFFIC_AWARE_OPTIMAL`) spadá do vyššího SKU Pro; bez provozu je Essentials. Relace (session token) našeptávání nepomáhá našemu použití: prvních 12 volání v relaci se účtuje jako Autocomplete Requests, takže při jednom dotazu na adresu relace nic neušetří ([Session pricing](https://developers.google.com/maps/documentation/places/web-service/session-pricing)); kód ji proto správně nepoužívá.

**Limity** ([Routes: použití a účtování](https://developers.google.com/maps/documentation/routes/usage-and-billing)): Compute Routes 3 000 dotazů za minutu; matice 3 000 prvků za minutu, nejvýš 625 prvků na požadavek, u `TRAFFIC_AWARE_OPTIMAL` 100.

**Doprava a čas dne:** s `departureTime` v budoucnu se podle [dokumentace](https://developers.google.com/maps/documentation/routes/config_trade_offs) čím dál víc bere v úvahu historický provoz; `TRAFFIC_UNAWARE` je nejrychlejší a nejlevnější. Jediný zdroj z těch, které jsme prověřili, který odpovídá na „kolik to bude v úterý v 7:30“. Plná kvalita provozu pro ČR v dokumentaci není popsaná, neměřeno.

**České adresy:** Places (New) vrací `addressComponents` a typy `street_address`, `premise`, `subpremise`; náš ovladač filtruje na tyto typy. Jak přesně zachází s číslem popisným a orientačním (např. „Vinohradská 1597/174“), jsem nezměřil (nemám klíč a placené volání je zakázané). Změřeno ve spiku, bod 6a.

**Podmínky ukládání** ([Places: zásady](https://developers.google.com/maps/documentation/places/web-service/policies), [EEA Service Specific Terms](https://cloud.google.com/terms/maps-platform/eea/maps-service-terms), poslední změna 28. 10. 2026): `place_id` trvale; souřadnice z Places i Routes nejvýš 30 po sobě jdoucích kalendářních dnů; ostatní obsah (text adresy) ukládat nesmíme, výjimkou je adresa, kterou si uživatel sám vybral při psaní. Zákaz odvozovat obsah (příklad: souřadnice z Places do point-in-polygon).

**Podmínky pro nás, kdo máme fakturační adresu v EHP** ([EEA Terms of Service](https://cloud.google.com/terms/maps-platform/eea), poslední změna 26. 8. 2026; [Places API Permitted Uses](https://cloud.google.com/terms/maps-platform/eea-places-api-permitted-uses)):
- Obsah Places smí sloužit jen k vyjmenovaným účelům; první je „address lookup and autocompletion“, což naše použití je.
- Mimo souřadnice a `place_id` se obsah Places nesmí použít „With any Map“ (zobrazit na mapě nebo vedle ní). Naše aplikace dnes mapu nemá; kdyby ji dostala, narazíme.
- Bod 4.2: „Customer will not provide to Google (a) any End User’s personally identifiable information; or (b) any End User’s Personal Data.“ Adresa, kde zákazník bydlí, vyhledaná v Google, je podle běžného výkladu osobní údaj. Bod 4.5: mezi Google a zákazníkem platí Controller-Controller podmínky, ne zpracovatelská smlouva. **Rozpor s akceptačním kritériem #816 (zpracovatelská smlouva) a s ADR 0040 je potřeba rozhodnout před prvním zákazníkem.** Není to mnou rozhodnutelná věc.
- Routes API: popis a kroky trasy nesmí být s žádnou mapou; souřadnice jen 30 dní.

**Shrnutí:** nejlepší dokumentace a jediná prověřená odpověď na dopravu, ale podmínky nejvíc omezují ukládání a osobní údaje.

### 3.2 Mapy.cz API (Seznam.cz, `developer.mapy.com`)

**Co umí** ([REST API](https://developer.mapy.com/rest-api/)): geokódování, našeptávání, plánování trasy, maticové plánování, mapové dlaždice, výšky, časové pásmo. Trasa má typy auto rychlá, auto rychlá s provozem (jen v ČR) a auto krátká; parametr `departure` je čas odjezdu; matice nejvýš 100 dvojic bez geometrie ([plánování trasy](https://developer.mapy.com/rest-api-mapy-cz/function/routing/)). Dokumentace neříká, jestli je „s provozem“ i v matici ani jestli jde o předpověď, nebo o aktuální provoz.

**Cena** ([ceník](https://developer.mapy.com/pricing/), bez DPH): tarif Basic 250 000 kreditů měsíčně zdarma, nad to 1,60 Kč za 1 000 kreditů (od 5 mil. nižší). Hledání adresy (geocoding, reverzní, našeptávání) 4 kredity, plánování trasy 4 kredity, matice 10×10 40 kreditů. Tedy asi 62 500 hledání či tras měsíčně zdarma. O limitu požadavků za sekundu ceník nic neříká.

**České adresy:** výsledek `regional.address` nese `regionalStructure`, PSČ a polohu ([geokódování](https://developer.mapy.com/rest-api-mapy-cz/function/geocoding/)). Dokumentace nejmenuje zdroj dat (RÚIAN) ani nepopisuje shodu na čísle popisném a orientačním a nemá pole kvality shody. Neměřeno.

**Podmínky** ([Terms and conditions, účinné od 1. 6. 2025](https://developer.mapy.com/terms-and-conditions/)): čl. 4.6.2 zakazuje „storing or caching individual tiles or API function results“ a získávání dat včetně „pre-caching, storing, or exporting“. Rozšířený tarif (10 mil. kreditů zdarma) je jen pro zcela bezplatné veřejné aplikace s mapou Mapy.com (čl. 2.5.2). Basic tarif komerční použití výslovně nezakazuje, ale ani nepotvrzuje.

**Shrnutí:** nejlevnější služba s dopravou v ČR a podle všeho dobré české adresy, ale zákaz ukládání výsledků znemožňuje uložit polohu u `JobSite` ani dojezdy. Používat by se mohla jen jako „vždy znovu dotázat“, což platí pro každý slot a každou zakázku. Nehodí se jako základ; jako záloha jen po upřesnění podmínek se Seznamem (otázka na jejich podporu, ne na nás).

### 3.3 Vlastní OSRM s mapou ČR (dnes)

- Data © OpenStreetMap, [licence ODbL](https://www.openstreetmap.org/copyright): atribuce a share-alike jen pro odvozenou databázi, ne pro výsledky trasy; naše výsledky nejsou databáze map. Neměníme mapu, stavíme z Geofabriku.
- Cena: server. Měření v #119: 640 MiB RAM za běhu, 953 MiB grafu, stavění 4,02 GiB špička (asi 3 min), mapa 908 MiB.
- Čas jízdy z profilu `car.lua`, tedy bez provozu. [Wiki OSRM](https://github.com/Project-OSRM/osrm-backend/wiki/Running-OSRM) říká, že MLD je potrubí, kde jdou dělat živé aktualizace (např. provozu); zdroj dat o provozu ale nemáme a bezplatný pro ČR jsem nenašel.
- Matice: OSRM má službu `table` (jeden dotaz pro více cílů); port ji zatím nevystavuje. Bez limitu počtu dotazů, bez poplatků, žádná data nejdou třetí straně, výsledky smíme ukládat.
- Kvalita pro ČR: mapa z OSM, česká silniční síť je dobře zmapovaná, ale neměřeno proti skutečným dojezdům.

### 3.4 RÚIAN / ČÚZK (nový kandidát na geocoding)

- Registr územní identifikace, adres a nemovitostí je státní registr všech adres. Data jsou [otevřená bezplatně pod CC BY 4.0](https://cuzk.gov.cz/Uvod/Produkty-a-sluzby/Otevrena-data/Otevrena-data-zakladni-informace.aspx) (stránka o RÚIAN v ní sama nejmenuje, jde o obecný rozsah licence na Geoportálu, ověřit s ČÚZK). [Veřejný dálkový přístup](https://vdp.cuzk.gov.cz/vdp/ruian/) nabízí bezplatně a bez registrace stahování ve formátu VFR, od října 2023 i souhrnný formát adres pro celou ČR.
- ČÚZK provozuje [vyhledávací službu nad RÚIAN](https://ags.cuzk.cz/arcgis/rest/services/RUIAN/Vyhledavaci_sluzba_nad_daty_RUIAN/MapServer/exts/GeocodeSOE) (ArcGIS REST, `findAddressCandidates`, `suggest`, reverzní geokódování, jedna řádka adresy do 100 znaků, jen CZ). Souřadnice vrací v S-JTSK (EPSG:5514), je potřeba převést na WGS 84 (parametr `outSR`).
- **Zkouška (21. 11. 2026, dva dotazy, nepředstavuje měření):** „Vinohradská 1597/174, Praha“ vrátila jednoho kandidáta typu AdresniMisto se skóre 100 a přesným textem „Vinohradská 1597/174, Vinohrady, 13000 Praha 3“; „Husova 12, Pelhřimov“ nevrátila nic. Z toho nic nevyplývá o míře shody; je to důvod ke spiku.
- Podmínky provozu služby (SLA, limity, zda je určena pro produkční použití) stránka neuvádí, ověřit s ČÚZK. Stejná data lze vzít z měsíčního CSV či VFR a nahrát do vlastní databáze: pak je geocoder náš, bez volání ven a bez osobních údajů u třetí strany, ale s vlastní údržbou (aktualizace dat, vyhledávání s překlepy, odpovědnost za kvalitu). To je víc práce než ovladač volající API.
- Neumí podniky a místa (POI); pro adresy zákazníka a bydliště řemeslníka to stačí.

### 3.5 Další, jen krátce a neověřeno do hloubky

- **Mapbox:** [dokumentace geokódování](https://docs.mapbox.com/api/search/geocoding/) říká, že dočasné výsledky se nesmějí cachovat; trvalé (`permanent=true`) se smějí ukládat, ale vyžadují kartu nebo podnikovou smlouvu. Ceník a kvalitu českých čísel popisných jsem nezjistil.
- **HERE:** ceník vrátil při automatickém načtení chybu 403, podmínky jsem nečetl. Neposuzováno.
- **Nominatim / Photon z OSM:** vlastní provoz geokodéru nad OSM vyžaduje víc paměti i dat než OSRM a české adresy z OSM jsou úplné jen tam, kde je někdo doplnil z RÚIAN (import existuje, [wiki OSM](https://wiki.openstreetmap.org/wiki/Cs:Import_adres_z_RUIAN)). Proti RÚIAN přímo nemá výhodu.

## 4. Srovnání

| | Google (Places + Routes) | Mapy.cz API | OSRM vlastní | RÚIAN (ČÚZK) |
|---|---|---|---|---|
| Geocoding českých adres | ano, kvalita neměřena | ano, kvalita neměřena | ne | ano (registr), kvalita neměřena |
| Dojezd z A do B | ano | ano | ano | ne |
| Matice | ano, účtuje se za prvek | ano, 100 dvojic za 1 požadavek | ano (`table`) | ne |
| Doprava podle času dne | ano (Pro SKU) | „s provozem“ jen ČR, předpověď nejasná | ne | ne |
| Cena za pilot | 0 USD při odhadu z #816, na hraně limitu | 0 Kč (62 500 volání zdarma) | server | 0 |
| Ukládání polohy | souřadnice nejvýš 30 dní, `place_id` trvale | zakázáno | bez omezení | bez omezení (CC BY 4.0) |
| Osobní údaje u třetí strany | ano (Google, podmínky Controller-Controller; bod 4.2) | ano (Seznam.cz) | ne | služba ČÚZK vidí dotaz; vlastní databáze ne |
| Závislost na třetí straně | ano | ano | ne | služba ano, data ne |

## 5. Odhad objemu (vstupy z #816 a z úvahy, ne z měření)

Předpoklad: 200 řemeslníků, 50 nových adres na každého měsíčně (jako v #816) a na každou nabídku času matice od domu a od zakázek dne a dvou následujících dnů, řádově 15 prvků.

- Geocoding: 10 000 adres/měsíc = 10 000 hledání + 10 000 detailů, tj. přesně limit Google (viz #816).
- Nabídky: 10 000 nabídek × 15 prvků = 150 000 prvků matice za měsíc. Google Essentials: 10 000 prvků zdarma, dalších 90 000 po 5 USD a 50 000 po 4 USD za tisíc, tedy asi 650 USD; s provozem (Pro): 5 000 zdarma, 95 000 po 10 USD a 50 000 po 8 USD, asi 1 350 USD. Mapy.cz: 10 000 požadavků × 4 kredity = 40 000 kreditů, v limitu zdarma. OSRM: 0 Kč.
- Z toho plyne: **placené trasy po prvcích matice přerostou rozpočet pilotu dřív než geocoding.** Proto je výpočet nabídky u vlastního OSRM (bez ceny za dotaz) a Google Routes se hodí jen na zúžený výběr, ne na všechny kandidáty. Čísla jsou řádový odhad podle uvedeného předpokladu, ne měření.

## 6. Co nevíme a jak to zjistit (bez placeného API)

1. **Kvalita českých adres**: vzorek asi 50 adres od skutečných řemeslníků (čp/čo, vesnice bez ulice, nová zástavba) přes RÚIAN (bezplatné) a přes Google (klíč a rozpočet jen se souhlasem zakladatele; 50 volání stojí centy a vejde se do bezplatného limitu). Výstup: tabulka shod.
2. **Přesnost času OSRM** proti Mapy.cz/Google na 20 známých trasách. Mapy.cz a Google jen se souhlasem a klíčem; mimo ně lze porovnat s odhady řemeslníků z rozhovorů.
3. **Jak moc záleží na špičce** u zákazníků pilotu (podlaháři v Praze a okolí?): ptát se v rozhovorech fáze 0, ne měřit.
4. **Podmínky Google v EHP** (osobní údaje, Controller-Controller): právník nebo #163.

## 6a. Spike RÚIAN (21. 11. 2026): výsledky

**Metoda.** 51 dotazů na bezplatnou službu ČÚZK (`findAddressCandidates`, `outSR=4326`, nejvýš 5 kandidátů), jeden dotaz po druhém s odstupem 0,3 s. Adresy jsou veřejné adresy úřadů a institucí a vymyšlené tvary zápisu, jak je může napsat řemeslník nebo zákazník; žádné osobní údaje skutečných lidí. Skript spiku je jednorázový a mimo repo (repo je mimo PHP jen TypeScript); do PR jde jen výsledek. Google: 47 volání (viz níže). Vzorek je malý a vybraný ručně, jde o orientační obraz, ne o statistiku.

| Druh zápisu | Dotazů | Nějaký kandidát | Právě jeden kandidát | Poznámka |
|---|---|---|---|---|
| čp/čo nebo jedno číslo na ulici | 15 | 14 | 10 | číslo orientační nebo popisné samotné se přiřadí k čp/čo (např. „Wilsonova 4“ → „Wilsonova 101/4“); víc kandidátů, když číslo sedí na víc domů |
| jen čp (obec bez ulic) | 5 | 4 | 2 | chyběl jeden dotaz „Hlavní 1, Velké Popovice“ (nemusí existovat) |
| vesnice bez ulic | 5 | 5 | 0 | vždy víc kandidátů (stejnojmenné obce), správný je mezi nimi |
| část obce (Praha 13, Černý Most, Koloděje) | 5 | 2 | 2 | „Stodůlky, Praha 13, Mukařovská 1“, „Černý Most, Chlumecká 1“, „Koloděje 1, Praha 10 - Koloděje“ nenalezeny; Brno-Líšeň a Ostrava-Poruba nalezeny |
| překlep | 5 | 4 | 4 | chybějící háčky a čárky projdou; „Prha“ ve městě neprojde |
| bez PSČ nebo bez města | 3 | 3 | 1 | „Wilsonova 4“ samotná vrátí jako první Soběslav, ne Prahu |
| s PSČ ve tvaru „110 00“ | 2 | 0 | 0 | PSČ s mezerou rozbije hledání; „11000“ bez mezery projde |
| zkratky (nám., nábř.) | 3 | 3 | 3 | všechny správně |
| volná řeč („v Praze“, „u nás v Lomnici…“) | 4 | 1 | 0 | skloněné město neprojde |
| neexistující adresa, adresa mimo ČR | 3 | 0 | 0 | správně nic |
| jen ulice | 1 | 1 | 0 | vrátí ulici, ne adresní místo |
| **Celkem** | **51** | **37 (73 %)** | **22 (43 %)** | |

**Rychlost:** medián 474 ms, 90. percentil 545 ms, rozsah 410 až 862 ms na dotaz. Tj. jedno volání, kde Google potřebuje dvě (návrhy a detail), a ne rychlejší než ten.

**Souřadnice:** s `outSR=4326` služba vrací WGS 84; v S-JTSK (výchozí) je potřeba převod. Porovnání vzdálenosti proti Google se nekonalo (viz níže).

**Zjištění důležitá pro ovladač:**
1. Skóre je u všech nalezených 100, nic nerozlišuje; rozhodovat musí Bára podle počtu a textu kandidátů, což port `Geocoding` už dělá (`needsConfirmation`).
2. Bez města služba najde první shodu v celé ČR (Soběslav místo Prahy). Dotaz bez obce musí vždy skončit potvrzením, ne jistou adresou.
3. Služba neumí skloňovaná jména obcí, PSČ s mezerou ani překlepy ve městě. Přepsat to na pevný tvar by znamenalo parser češtiny, který ADR 0041 zakazuje; správná cesta je, že adresu z řeči normalizuje model (strukturovaný nástroj posílá `street`, `number`, `city`), ne kód.
4. Adresy bez čísla (jen ulice) vrací jako ulici; port musí takový výsledek brát jako „nenalezeno“ (už filtruje typ).
5. Reálná česká adresa, kterou nenašla, se vyskytla: „Betlémské náměstí 4, Praha“ a „Husova 12, Pelhřimov“ vrátily nic. U těchto dvou nevím, jestli adresa existuje; nejde o prokázanou chybu služby.

**Google (srovnání provedl tester s klíčem zakladatele, 47 volání z povolených 50).** 25 adres z téhož souboru: 25× `places:autocomplete` (parametry jako port `Geocoding`) a 22× `places/{id}` k prvnímu návrhu. Vzorek je malý a jde o první návrh, ne o výběr zákazníkem. Vzdálenost je Haversine proti souřadnicím RÚIAN u 17 adres, které našly obě služby.

| | Google Places (New) | RÚIAN (ČÚZK) |
|---|---|---|
| Nalezeno z 25 stejných adres | 22 (nenašel „Koloděje 1“, neexistující adresu a samotnou ulici, poslední dvě správně) | 17 z 22 adres, které našel Google (zbytek viz tabulka výše) |
| Správné číslo čp/čo | čp i čo sedí u většiny; chybné číslo orientační u „Sněmovní 176/4“ (vrátil 176/6), jiná budova u „Dolní Vltavice 1“ (173) a „Žďár nad Sázavou 1“ (část 2); u části adres chybí čp nebo čo v textu (Dominikánské, Wilsonova) | vrací čp/čo ve tvaru z registru, u zkoušených adres správné; samotné číslo přiřadí k čp/čo |
| Souřadnice vůči sobě | 12 ze 17 do 12 m, 3 kolem 36–75 m, 3 daleko (417 m, 759 m, 2 875 m) | – |
| Překlepy, zkratky, bez diakritiky, bez PSČ a města | zvládl stejně jako přesný zápis | zvládl diakritiku a zkratky; neprojde překlep ve městě ani PSČ s mezerou |
| Volná řeč („v Praze“, část obce) | „Na Příkopě 22 v Praze“ našel; „Stodůlky … Mukařovská 1“ spletl, „Koloděje 1“ nic | skloněné město a části obcí Prahy nenašel |
| Víc kandidátů | jeden návrh na adresu, často jiná budova bez varování | víc kandidátů u dvojznačných vstupů, skóre vždy 100 |
| Rychlost | našeptávání medián 82 ms, detail medián 77 ms (max 153); celkem dvě volání | medián 474 ms, p90 545 ms, jedno volání |
| Počet volání | 47 (25 + 22) | 51 |

**Závěr srovnání.**
1. Žádná služba není jednoznačně lepší. Google lépe snáší volnou řeč a překlepy, ale u českých čísel občas vrátí **jinou budovu bez upozornění** (176/6 místo 176/4, čp 173 místo 1, jiná část obce o 2,9 km), a u vesnic má polohu stovky metrů až kilometry jinde než registr. RÚIAN je u přesně zadané adresy spolehlivější, ale nesnese skloněné město, PSČ s mezerou ani části obcí.
2. Obě služby se tedy musí používat s potvrzením: kód nehádá a Bára přečte zákazníkovi nalezenou adresu a nechá ji potvrdit (ADR 0041, #818). Google navíc nevrací víc kandidátů, takže chybnou budovu pozná jen kontrola textu proti tomu, co zákazník řekl.
3. Uložit se u Google smí `place_id` a souřadnice 30 dní; formátovaný text adresy Google je nespolehlivý i právně. RÚIAN dovoluje ukládat všechno.
4. Rychlostí není rozdíl, který by měl vliv: půl vteřiny uprostřed rozhovoru je únosné.

**Doporučení k druhému ovladači.** Přidat RÚIAN jako druhý ovladač za portem `Geocoding` je smysluplné, a to jako **ověření nad Google, ne jako náhrada**: Bára má vždy adresu od zákazníka jako text; ovladače se zkoušejí podle pořadí v registru, a když výsledky nesedí (jiné číslo, jiná obec), zeptá se zákazníka. Nejčistší tvar je ovladač `ruian` pro adresy, kde Google selhal nebo mu nevěříme, a trvalé uložení místa přes RÚIAN (bez 30denního omezení a bez osobních údajů u Googlu). Normalizaci vstupu (ulice, číslo, obec bez skloňování) dělá model před voláním, ne kód. Před přepnutím výchozího ovladače na RÚIAN je potřeba: právní potvrzení (#163), měření na větším vzorku adres od skutečných řemeslníků (50 adres je málo) a souhlas ČÚZK s produkčním používáním veřejné služby. Do té doby zůstává pro pilot Google (varianta A).

## 7. Návrh rozpadu na tickety (krok 2, nezakládám)

Až zakladatel rozhodne (ADR 0046), z bodu 5 vzniknou zhruba tyto tickety (každý do 15 souborů; třída podle rizika):

1. **Matice dojezdů v portu Routing** (`RoutingEngine::from(point)->to(points)`, OSRM `table`, falešný ovladač). risk-n.
2. **Ořez volných oken a výpočet délky zaměření** (z komentáře #26: okno přes začátek dotazu, `surveyMinutes`, `AppointmentKind`). risk-n.
3. **Nabízení časů podle dojezdů** (`AlternativeSlots`): kandidáti s dojezdem od domu a od sousedních zakázek dne; rozhoduje model, kód počítá jen dojezdy a hranice. risk-r. Závisí na 1 a 2 a na rozhodnutí o rezervě.
4. **Výběr člena firmy podle dojezdu** (`HoldScene`, `MemberHomeBases`). risk-r.
5. **Kolize dvou zákazníků s dojezdy** (#352 jen doplnění). risk-r.
6. **Spike kvality adres: RÚIAN vs Google** a případně **ovladač RÚIAN za portem Geocoding** (podle varianty). risk-r (osobní údaje).
7. **Doprava podle času dne** jen u varianty C (viz ADR 0046).

## Zdroje (primární)

- Google Maps Platform [ceník](https://developers.google.com/maps/billing-and-pricing/pricing), [Places policies](https://developers.google.com/maps/documentation/places/web-service/policies), [Session pricing](https://developers.google.com/maps/documentation/places/web-service/session-pricing), [Routes usage and billing](https://developers.google.com/maps/documentation/routes/usage-and-billing), [Routes trade-offs](https://developers.google.com/maps/documentation/routes/config_trade_offs), [EEA Service Specific Terms](https://cloud.google.com/terms/maps-platform/eea/maps-service-terms), [EEA Terms of Service](https://cloud.google.com/terms/maps-platform/eea), [Places Permitted Uses (EEA)](https://cloud.google.com/terms/maps-platform/eea-places-api-permitted-uses).
- Mapy.com [REST API](https://developer.mapy.com/rest-api/), [ceník](https://developer.mapy.com/pricing/), [podmínky](https://developer.mapy.com/terms-and-conditions/), [plánování](https://developer.mapy.com/rest-api-mapy-cz/function/routing/), [geokódování](https://developer.mapy.com/rest-api-mapy-cz/function/geocoding/).
- ČÚZK [VDP RÚIAN](https://vdp.cuzk.gov.cz/vdp/ruian/), [otevřená data](https://cuzk.gov.cz/Uvod/Produkty-a-sluzby/Otevrena-data/Otevrena-data-zakladni-informace.aspx), [GeocodeSOE](https://ags.cuzk.cz/arcgis/rest/services/RUIAN/Vyhledavaci_sluzba_nad_daty_RUIAN/MapServer/exts/GeocodeSOE).
- [OpenStreetMap copyright (ODbL)](https://www.openstreetmap.org/copyright), [OSRM: Running OSRM](https://github.com/Project-OSRM/osrm-backend/wiki/Running-OSRM), [Mapbox Geocoding](https://docs.mapbox.com/api/search/geocoding/).
