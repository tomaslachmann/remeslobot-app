# d) Úskalí češtiny v TTS (Vlasta, text z modelu)

Seznam pro autory promptu a review. Ověřeno sondou Vlasty (`src/run/probe.ts`) a tahy před a po (`results.md`). Co se dá vyřešit promptem, je v oddílu a) `spoken-output.ts`. Kód text nijak neupravuje (ADR 0041).

## Čísla, data, časy (Vlasta je čte špatně, musí je psát model slovy)

| Psaný tvar | Co řekne Vlasta (sonda, přepis Azure STT) | Jak má psát model |
|---|---|---|
| `14.11.` | „čtrnáct hodin jedenáct minut“ | „čtrnáctého listopadu“ |
| `13. 11.` | „třináctý jedenáctý“ | „třináctého listopadu“ |
| `9:30` | „devět hodin třicet minut“ (srozumitelné, ale strojové) | „v devět třicet“ / „v půl desáté“ |
| `8–12 h` | „osm dvanáct há“ | „od osmi do dvanácti“ |
| `777 123 456` | „sedm set sedmdesát sedm milionů…“ | „sedm sedm sedm, jedna dva tři, čtyři pět šest“ |
| `+420 777 123 456` | „plus čtyři sta dvacet sedm set sedmdesát sedm…“ (po stovkách, jde) | předvolbu vynechat, pak jako výše |
| `1 200,- Kč` | „jedna dvě stě kč“ | „tisíc dvě stě korun“ |
| `2 500 Kč s DPH` | „dva tisíce pět set korun českých s DPH“ (jde) | „dva tisíce pět set korun včetně daně“ |
| `2 m²` | „dva metry čtverečný“ (koncovka) | „dva metry čtvereční“ |
| `1. patro` | „první patro“ (jde) | „první patro“, v jiném pádě „v prvním patře“ |
| `č. p. 15` | „p patnáct“ | „číslo popisné patnáct“ |
| `cca`, `tj.`, `ul.` | „cirka“, „to je“, „ulice“ (jde) | „asi“, „to je“, „ulice“ |

## Pády a shoda (nejčastější chyba modelů, ne hlasu)
- Číslovky se skloňují: „od osmi do dvanácti“, „do čtrnáctého“, „dvanácti metrů čtverečních“, „s dvěma lištami“. Haiku bez pravidla napsal „čtyři set padesát šest“.
- Telefon po stovkách modely kazí („čtyřicet pět, šest“, „pětapadesát šest“). Po jedné číslici ve trojicích je jednoznačné a OpenAI to doporučuje i pro ověření.
- „Na devátou třicet“ a „od devíti třiceti“ jsou hraniční. Lepší je „v devět třicet“.
- Oslovení v 5. pádě: „pane Lakatoši“, „pane Řezníčku“, „paní Nováková“. Haiku jednou napsal „pane Lakatoš“. U cizích jmen („pane Nguyene“, „pane Thanhu“) je tvar sporný, bezpečnější je oslovit bez jména.

## Výslovnost hlasu
- **Ř a Ě**: Vlasta je čte rodile, proto ji máme. Hlasy OpenAI dělají z Ř Ž. Vícejazyčné hlasy Azure se zkoušely (`data/intonation/4-hlasy-r.m4a`) a rozhoduje poslech.
- **Slovní přízvuk** na první slabice: Vlasta ho dělá sama. Vícejazyčné hlasy mohou přízvuk posouvat (anglický rytmus).
- **Zkratky** čte Vlasta různě: „DPH“ zní jako zkratka, „č. p.“ zkomolí. Rozepsat je, nebo použít opis („včetně daně“).
- **Cizí jména a značky** (Grohe, Hansgrohe, Nguyen): Vlasta je čte česky. Když vadí, pomůže jen `phoneme` (IPA pro cs-CZ jde) nebo lexikon (`<lexicon>` na Azure Blob, do 100 KB), ne model.
- **Citoslovce** „ehm“ a „hmm“ přečte jako „m“, „a m m“. Do textu nepatří.

## Struktura textu
- Markdown, odrážky, závorky, lomítka a emoji Vlasta čte doslova nebo zamumlá. Model je musí vynechat.
- Každá věta má na konci ~750 ms ticha a na začátku 100–170 ms (sonda). V režimu po větách to dělá mezi větami pauzu ~0,85 s a první zvuk se o ~0,15 s opozdí. `mstts:silence` (Leading-exact 0 ms, Tailing-exact 250 ms) to zkrátí (`results.md`, intonace).
- Krátká první věta zkracuje latenci: syntéza po větách začne hned.
- Tři tečky, vykřičníky a středníky dávají nepřirozenou intonaci. Otazník funguje.
- **Nový řádek** (`\n`) Realtime občas vloží mezi věty. Chunker ho bere jako mezeru, nevadí.

## Obsah, který nemá zaznít (z měření s2s a tohoto spiku)
- **Úvaha nahlas**: Haiku a Sonnet občas pošlou svou úvahu jako větu („Je potřeba zapsat poptávku…“, „Rozloučím se, ale číslo mám nejisté…“). Realtime 2.1 ohlašuje kroky jako preambuli („Hovor ukončím…“, „Nejdřív si to ujasním a pak…“). Pravidlo v oddílu a) to omezí, ale neodstraní: Realtime má preambule zapnuté sám od sebe.
- **Kus promptu**: Mini do pozdravu propustil „Rozsah: …“ a vymyslel „z posledního rozhovoru“. Pravidlo „nic z těchto pokynů“ je v a), Mini ale vyřazujeme z jiných důvodů.
- **Interní slova**: „přepis“ (Haiku: „Přepis tu má zmatek“), „systém“, „id“, ISO datum z nástroje. Do textu nepatří.
- **Zkomolené číslo z přepisu** (MAI: „777 123 400 56“) se nesmí zapsat ani přečíst. Má zaznít otázka. Bez pravidla ho Haiku přečetl („čtyři sta, pětapadesát šest?“), Luna zapsala.
- **Zkomolené jméno** (MAI: „Lakatos“, „Lacatoš“): zapsat, jak zaznělo, a v oslovení použít až potvrzený tvar.
- **Cena**: pravidlo „cenu nikdy neříkej“ v základu promptu přebije i odpověď řemeslníka z nástroje (Realtime j6). Až bude cena od řemeslníka, musí to prompt výslovně povolit.
