---
status: accepted pro variantu A; spike B přijat jako krok před prvním zákazníkem; C až po změřené potřebě
---

# Dojezdy: geocoding a trasy, varianty stacku a otevřené otázky

Návrh k #143 (krok 1). Podklady, ceny a odkazy: `docs/research/08-dojezdy-geocoding-trasy.md`. Zakladatel rozhodl 21. 11. 2026 (níže); platí stav po #816–#819 (Google Places za portem `Geocoding`, vlastní OSRM za portem `Routing`).

## Rozhodnutí zakladatele (21. 11. 2026, výběrem, doslova)

- Stack: „A + spike RÚIAN (Recommended)“. Do pilotu zůstává Google Places a OSRM, špičky Bára pokryje rezervou. Před prvním zákazníkem proběhne spike RÚIAN na zhruba 50 adresách. Provoz (Google Routes) až po změřené potřebě.
- Klíč Google pro spike: „Ano, do 50 volání (Recommended)“.
- GDPR (Google EEA bod 4.2, Controller–Controller): „Právník před 1. zákazníkem (Recommended)“, zapsáno jako bod v #163.

Spike RÚIAN je popsaný v rešerši, bod 6a: proběhl na 51 adresách (RÚIAN) a 25 z nich přes Google (47 volání, souhlas zakladatele „Ano, do 50 volání“). Žádná služba není jednoznačně lepší: Google snáší volnou řeč, ale občas vrátí jinou budovu bez varování (Sněmovní 176/6 místo 176/4); RÚIAN je u přesné adresy spolehlivější, ale nesnese skloněné město, PSČ s mezerou a části obcí. Doporučení: RÚIAN jako druhý ovladač k ověření a trvalému uložení místa, ne jako náhrada Google; výchozí zůstává Google do právního posouzení (#163) a měření na větším vzorku.

## Co je jisté (už rozhodnuto)

- Geocoding i trasy jsou porty s ovladači (`App\Domain\Geocoding`, `App\Domain\Routing`); jádro se podle poskytovatele nevětví a nový poskytovatel je nový ovladač s registrací.
- Kód dojezd nehádá: nejde-li zjistit, Bára se zeptá (CONTEXT.md, Dojezd). Termín bez adresy kód neblokuje, Bára si o adresu řekne sama („Důvod, ne podmínka“, 19. 11. 2026).
- Které časy nabídnout, rozhoduje model z podkladů; kód počítá dojezdy a hlídá hranice (ADR 0041).
- Čas, který řekne sám řemeslník, platí, i když na něj podle výpočtu nestihne cestu; karta ho jen upozorní. Cesta se hlídá u časů, které vybírá Bára nebo zákazník (zakladatel 23. 12. 2026: „Můj čas platí, Bára jen upozorní (Doporučeno)“).

## Co je potřeba rozhodnout

1. **Kdo geokóduje české adresy** (peníze nejsou problém, podmínky ano).
2. **Jak se řeší dopravní špička** u nabízení časů.
3. **Zarovnání a rezerva při nabízení časů** a **který člen firmy pojede** (otevřené z rozhodnutí manažera 5. 11. 2026).

## Varianty

### A. Ponechat dnešní stav: Google Places + OSRM (doporučeno pro pilot)

- Geocoding Google Places (hotovo), trasy OSRM (hotovo). Cena za pilot 0 USD při odhadu z #816, server asi 0,7 GB RAM.
- Špička: OSRM dává čas bez provozu. Bára dostane dojezd s označením „bez provozu“ a rezervu na špičku určí sama (jako jiné časy, žádná tabulka násobků v kódu); řemeslníkova korekce je zapamatovaná dohoda.
- Rizika: Google v podmínkách pro EHP zakazuje poskytovat Googlu osobní údaje koncových uživatelů a mezi námi je jen Controller-Controller smlouva (bod 4.2 a 4.5); adresa zákazníka je osobní údaj. Poloha se smí držet 30 dní, pak se musí znovu zjistit (dnes 28 dní).
- Doporučení k jistotě: před prvním zákazníkem dát #163 a právníkovi přečíst EEA podmínky.

### B. RÚIAN (ČÚZK) jako geocoder, OSRM na trasy

- Druhý ovladač `Geocoding` nad bezplatnou službou ČÚZK, nebo nad vlastní kopií otevřených dat RÚIAN (CC BY 4.0).
- Výhody: bezplatné, registr všech českých adres s čp/čo, výsledek smíme ukládat bez 30denního limitu a bez osobních údajů u americké firmy (u vlastní kopie dat vůbec). Bez účtu a klíče.
- Nevýhody: neumí podniky ani překlepy tak jako Google; kvalita na reálných adresách neměřena (v rešerši jen dva zkušební dotazy); služba nemá známé SLA, vlastní kopie dat znamená údržbu.
- Předpoklad: spike s asi 50 adresami od řemeslníků (rešerše, bod 6).

### C. Google celé: Places + Routes s dopravou

- Routes API se `TRAFFIC_AWARE` a budoucím `departureTime` odpoví na „v úterý v 7:30“. Jediný ověřený zdroj dopravy.
- Cena po prvcích matice přeroste pilot: řádově stovky USD měsíčně při 10 000 nabídkách po 15 prvcích (rešerše, bod 5). Použít jen na zúžený výběr nejlepších kandidátů z OSRM, ne na všechny.
- Osobní údaje a ukládání jako u A: souřadnice 30 dní.
- Má smysl, až se ukáže (z rozhovorů a pilotu), že špička mění nabídky.

### Zamítnuto

- **Mapy.cz API jako základ.** Podmínky (čl. 4.6.2) zakazují ukládat a cachovat výsledky API; `JobSite` polohu potřebuje trvale a dojezdy se musí znovu počítat. Rozšířený tarif je jen pro bezplatné veřejné aplikace. Jako záloha jen po písemném upřesnění se Seznamem.

## Doporučení (přijato jako A + spike B)

**A pro pilot, B jako spike před prvním zákazníkem, C jen po změřené potřebě.** A je hotové a nic nestojí. B odstraňuje právní otevřenou věc s Googlem a 30denní limit, ale chce změřit kvalitu; protože je to jen další ovladač za stávajícím portem, nic z A se nezahodí. C přidává to, co OSRM neumí (provoz), ale stojí řádově víc a nic o špičce zatím nevíme.

## Otázky pro zakladatele (zodpovězeny, viz Rozhodnutí; otevřená zůstává jen 3)

1. Souhlasíš s doporučením (A, spike B, C jen po potřebě), nebo chceš jinou variantu?
2. Smí se pro spike kvality adres použít klíč Google (50 volání, centy, v bezplatném limitu)? Bez toho se spike omezí na RÚIAN a porovnání vyjde jen z reálných adres bez srovnání.
3. Je pro pilotní zákazníky (podlaháři, Praha a okolí) dopravní špička důležitá natolik, že chceš provoz hned (C)? Jinak ji bereme jako rezervu, kterou určí Bára.
4. Právní: máme považovat vyhledání adresy zákazníka v Google za poskytnutí osobních údajů (bod 4.2 EEA podmínek) a spadá to do #163, nebo to před zákazníkem posoudí právník?

## Důsledky po potvrzení

- Z rozpadu v rešerši (bod 7) se založí tickety kroku 2; `TODO(#143)` v kódu zůstávají, dokud nabízení časů nepřevezme dojezdy.
- Nová terminologie není (Dojezd a Ověřené místo jsou v CONTEXT.md). Při variantě B přibude ovladač `ruian` a proměnné v `.env.example`; při C ovladač `google_routes` za `RoutingEngine`.
