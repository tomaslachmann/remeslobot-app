---
status: accepted
---

# Peníze v haléřích, doklad počítaný zdola i shora, úhrada mimo doklad, zřetězená pečeť

Částky jsou `bigint` v haléřích s `currency char(3)` (zatím CHECK = 'CZK', aby EUR nebyla migrace). Množství `numeric(12,3)`. Položka nese snapshot sazby `vat_rate_bp` (2100 = 21 %), kód sazby a `vat_mode` (`standard`, `reverse_charge_92e`, `exempt`, `non_payer`). Sazby DPH jsou data `vat_rates(code, rate_bp, valid_during)` a vybírají se podle data uskutečnění plnění, ne vystavení.

Doklad má `price_basis`: `net` (ceny bez DPH, výpočet zdola) nebo `gross` (ceny s DPH, výpočet shora podle § 37 ZDPH). Převádět cenu s DPH na cenu bez DPH při zadání je chyba: 20 m² × 400 Kč s DPH by dalo 8 000,04 Kč místo 8 000 Kč. DPH se počítá v rekapitulaci po sazbách, zaokrouhlení je half-up od nuly i pro záporné částky, zaokrouhlení hotovosti je samostatný řádek. Jediná čistá funkce `DocumentTotals` dává výsledek pro nabídku, fakturu, zálohu, dobropis, PDF, ISDOC i QR a golden fixtures v JSON ověřují PHP i TS (krystalizace ukazuje celkem).

Vystavení (realizace ADR 0003, přebírá navržený ADR 0015): číslo pod `FOR UPDATE` na řádku řady `(company, type, rok)` v transakci vystavení; vlastní řady pro faktury, dobropisy, zálohové faktury a daňové doklady k platbě; snapshot dodavatele, odběratele, položek, rekapitulace a celkových částek, které se už nikdy nepřepočítají; `locale` a `template_version` na dokladu; PDF/A-3 s ISDOC se renderuje asynchronně a jeho hash se uloží zvlášť. **Pečeť** je hash kanonického JSON dokladu (JCS) zřetězený s pečetí předchozího dokladu firmy, takže chybějící nebo změněný doklad je poznat.

Stav úhrady se na doklad nezapisuje. Platby se k dokladům přiřazují přes `payment_allocations(payment_id, document_id, amount)` (vztah M:N, součet alokací ≤ částka dokladu) a stav úhrady dokladu i zakázky (ADR 0014) je odvozená tabulka. Tabulka `documents` je po vystavení úplně neměnná a hlídá to trigger.

## Consequences

- Nahrazuje navržený ADR 0016 (převod ceny s DPH při zadání je chyba) a navržený ADR 0015 v části, která povolovala UPDATE odvozených sloupců úhrady na zapečetěném dokladu.
- Golden fixtures (plátce, neplátce, § 92e, záloha a vyúčtování, dobropis, ceny s DPH) ověří účetní před pilotem.

## Dodatek (#46, 5. 11. 2026)

- Ověření výpočtu v TS je zastaralé. Golden fixtures i výpočet jsou jen v PHP podle #46 a `docs/fable/system-nad-agentem.md` §6.2.
- Fixtures záloha a vyúčtování přešly do #502, který navazuje na #46 a #487.

## Dodatek (#1452, 25. 11. 2026)

- PDF se renderuje asynchronně po vystavení: konzument `document.issued` pošle job, ten uloží soubor přes modul Files (subjekt `document`, třída uchování `document`, lhůta podle #487) a zapíše řádek do `document_renders`.
- `document_renders` drží soubor, otisk PDF (SHA-256), otisk šablony (SHA-256 všech souborů šablony) a verzi rendereru: verzi Typstu a otisk písem z repa. Písma předává renderer, ne šablona, proto patří k jeho verzi. Doklad má nejvýš jeden render, řádek je pod RLS a trigger ho nedovolí změnit ani smazat.
- Verze šablony a rendereru se zapisují do `document_renders`, ne na doklad. Tabulka `documents` se kvůli PDF nemění a `template_version` na dokladu z rozhodnutí výše není.
- Když render selže i po všech pokusech, zapíše se chyba do logu aplikace a řemeslník dostane oznámení u zakázky dokladu. Selhání se trvale dohledá v logu událostí firmy jako `document.pdf_render_failed` (doklad, zakázka, počet pokusů, druh výjimky), na doklad nejvýš jedno; odtud ho vypíše administrace (zakladatel 25. 11. 2026). Job jde pustit znovu, protože hotový render přeskočí.

## Dodatek (#2444, 27. 12. 2026)

- Sleva z nabídky je vždycky řádek dokladu se zápornou částkou, do cen položek se nerozpočítává (zakladatel 27. 12. 2026). Nahrazuje rozhodnutí ze 17. 12. 2026 („Snížit ceny položek“) i rozpočítání slevy v korunách do cen za jednotku z první podoby #2444: ceny za jednotku přesnou částku často nedají a položka tvořící zlomek nabídky pak nesla nepoměrný díl slevy.
- Sleva z celé nabídky stojí na konci položek, sleva z jedné položky hned pod ní. Řádek má množství 1, jednotku paušál, původ `discount` a režim i sazbu DPH položek, ze kterých odečítá. U nabídky s víc sazbami je řádek na každou sazbu, má sazbu v názvu („Sleva 500 Kč s DPH (21 %)“, jak ji tiskne doklad) a sleva se mezi ně dělí v poměru jejich cen; zbylé haléře dostanou skupiny s největším zbytkem. Rekapitulace DPH se počítá ze součtu skupiny jako dřív, řádek slevy je v ní jako každý jiný.
- Sleva v korunách u plátce je z ceny s DPH (o tolik míň zákazník zaplatí), ze základu jen když řemeslník řekne „bez DPH“. Řádek nese částku bez DPH (u cen s daní částku s DPH), nejmenší, se kterou cena skupiny klesne aspoň o svůj díl slevy: kde zaokrouhlení DPH přesnou částku nedá, zaplatí zákazník míň: za každou slevu v korunách s DPH nejvýš o haléř na každou sazbu DPH, ve které sleva stojí (jedna sleva ve dvou sazbách až dva haléře, čtyři slevy v jedné sazbě až čtyři), a nic se nedohání. Je to vždy ve prospěch zákazníka, nikdy naopak. Při platbě hotově se až potom zaokrouhluje částka k úhradě na koruny, a to může slevu posunout až o 50 haléřů oběma směry jako u každého hotovostního dokladu.
- Verze nabídky nese, co řemeslník řekl (`quote_revisions.discounts`: druh a výše slevy, s DPH nebo bez, cíl), a řádky slev z toho dopočítá kód při každém zápisu verze (`DiscountLines`). Po úpravě položek tedy koruny zůstanou a procenta se přepočtou; sleva na položku, která v nabídce už není, zmizí. Položku sleva drží jejím klíčem řádku (`quote_lines.line_key`): číslem stálým v celé nabídce, které si položka nese mezi verzemi a které se po smazání položky znovu nepoužije (`quotes.last_line_key`). Přejmenování, jiná cena ani jiné místo položky slevu nezmění a řádek slevy má vždy její současný název. Úprava větou posílá u položky klíč, karta položky přepisuje na místě. Zápis verze klíče ověří: klíč, který nabídka nepřidělila, nebo týž klíč u dvou položek odmítne.
- Víc slev: nejdřív slevy na položku, potom slevy z celé nabídky, každá z ceny, jak po předchozích zůstala; procenta i koruny z celé nabídky se tedy počítají z ceny po slevách na položky (zakladatel 27. 12. 2026). Sleva větší než cena a sleva pod haléř se nezapíšou vůbec a parťák dostane důvod.
- Starý tvar slevy (procenta v cenách položek, sloupec `price_before_discount`) zmizel bez převodu: nasazená databáze s takovými nabídkami není (zakladatel 27. 12. 2026) a migrace se do prvního nasazení upravují na místě.
- Faktura z přijaté nabídky se slevou a dobropis k ní: dodatek #2563 níže. Předávací protokol řádky slev nepřebírá (nejsou práce, kterou řemeslník předává).

## Dodatek (#2563, 27. 12. 2026)

- Faktura z přijaté nabídky nese slevu stejným modelem jako nabídka: koncept faktury si pamatuje, co řemeslník řekl (`documents.discounts`, týž tvar jako `quote_revisions.discounts`), a řádky slev dopočítá týž výpočet (`DiscountLines::applied()`) při každém zápisu konceptu. Faktura z nezměněných položek přijaté verze proto vyjde na haléř jako nabídka, po řádcích i po sazbách. Zákaz faktury k zakázce s přijatou nabídkou se slevou zmizel ze všech cest.
- Sleva na položku se na faktuře drží položky klíčem řádku převzatým z nabídky (`document_lines.line_key`). Úprava konceptu (větou i na kartě) posílá úplný seznam položek bez klíčů; klíč si položka podrží, když je v seznamu beze změny, na stejném místě se stejným názvem, nebo má název, který je před úpravou i po ní jen jednou (`KeptLineKeys`). Položka, kterou tak poznat nejde, je nová: sleva na původní položku zmizí s ní a parťák dostane, která. Po úpravě položek koruny zůstanou a procenta se přepočtou, jako u nabídky.
- Faktura z položek, jak je řemeslník nadiktoval, slevu z nabídky nenese, ani když k zakázce zákazník přijal nabídku se slevou; parťák dostane, že sleva ve faktuře není a jak fakturu z nabídky připravit. Fakturu v přenesené daňové povinnosti koncept faktury zatím neumí vůbec (se slevou ani bez ní), řádek slevy v ní proto nevznikne.
- Haléře DPH v rámci sazby: rozdíl mezi DPH rekapitulace a součtem DPH řádků nesou nejdřív řádky se znaménkem opačným, než má součet skupiny (u nabídky a faktury řádky slev, u dobropisu jejich zrcadla), teprve potom řádky s největší částkou. Položka tak ukáže DPH ze své částky („20 × 350 Kč“ nemá o haléř jinou částku) a faktura i její zrcadlo rozdělí DPH na řádky stejně. Vzorový příklad `payer-gross-split` se tím změnil o haléř na dvou řádcích (rekapitulace a součty ne); čeká na účetní s ostatními (#487).
- Dobropis faktury se slevou: řádek slevy se opravuje zrcadlově (jeho částka jde k nule, položka dobropisu je kladná) a přes nulu nesmí. Dobropis celé faktury je její přesné zrcadlo po řádcích, po sazbách i v částce. Dobropis nesmí vrátit víc, než je na faktuře po slevě: po opravách nesmí žádná sazba faktury zůstat záporná a opravy žádné sazby nesmí fakturu zvýšit. Kdo vrací všechny položky sazby, vrací i její slevu.
