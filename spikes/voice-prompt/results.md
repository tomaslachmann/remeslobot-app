# Výsledky: prompt pro textový výstup do Vlasty (spike #18, 12. 11. 2026)

Větev `spike/18-prompt`, složka `spikes/voice-prompt/`. Prompt je v `prompt/`, rešerše v `research.md`.

Spuštění (Node 24; `node_modules` je odkaz na voice-s2s ve worktree spike-18-s2s, nic se neinstaluje):
- `node --no-warnings src/run/probe.ts`: jak Vlasta čte psané tvary a značky SSML.
- `node --no-warnings src/run/turns.ts <realtime|haiku> <before|after|ssml> [id,…]`: odpovědi do `data/answers/`.
- `node --no-warnings src/run/listen.ts <realtime|haiku> [after] [id,…]`: poslech před a po do `data/listen/`.
- `node --no-warnings src/run/ssml.ts <brain> [id,…]`: whitelist a syntéza varianty b).
- `node --no-warnings src/run/tool-check.ts <N> id,…`: Haiku N× před a po, volání nástrojů.
- `node --no-warnings src/run/intonation.ts [1|2|3|4]`: intonace, `data/intonation/`.

Verze promptu: **before** je dnešní hybrid i pipeline (`realtimeBrainInstructions` + `textOutputPreamble` + profil). **after** nahrazuje oddíl Language and Pronunciation oddílem a) (`prompt/spoken-output.ts`). Oddíl a) se ladil ve čtyřech kolech:
1. v1: první návrh.
2. v2: věta před nástrojem jen u kalendáře a řemeslníka, zápis a konec hovoru neohlašovat.
3. v3: telefon zopakovat a zároveň zapsat, nezdržovat loučícího se; střídat začátky.
4. v4: neříkat „přepis“ ani pořadí kroků.

Tabulka ukazuje Haiku v4. U Realtime jsou s5, s6, r4 a x2 z v4, ostatní z v3. Poslechové soubory jsou z v2, kromě haiku s5, r4, j7 a realtime s5, s7, které jsou z v3. Rozdíly v2 až v4 jsou malé (viz výše).

## Sonda: Vlasta (+15 %) bez úprav textu

Syntéza přes REST a přepis zpět Azure STT (`Lexical`). Nahrávky jsou v `data/probe/NN.wav`.

| Vstup | Slyšeno |
|---|---|
| Cena je 2 500 Kč s DPH. | cena je dva tisíce pět set korun českých s dph |
| Je to 12 m² a 2 m² navíc. | … dvanáct metrů čtverečních a dva metry **čtverečný** navíc |
| Přijdeme 14.11. v 9:30. | přijdeme **čtrnáct hodin jedenáct minut** v devět hodin třicet minut |
| Zaměření máte v pátek 13. 11. v 9:00. | … v pátek **třináctý jedenáctý** v devět hodin |
| Vaše číslo je +420 777 123 456. | … plus čtyři sta dvacet sedm set sedmdesát sedm sto dvacet tři čtyři sta padesát šest |
| Vaše číslo je 777 123 456. | … **sedm set sedmdesát sedm milionů** sto dvacet tři tisíc… |
| Bydlíte na Vinohradské 123, Praha 2? | bydlíte na vinohradské sto dvacet tři praha dva |
| Je to 1. patro, č. p. 15, ul. Třebízského 3. | je to první patro **p** patnáct ulice třebízského tři |
| Od 8 do 12 hodin, tedy 8–12 h. | od osmi do dvanácti hodin tedy **osm dvanáct h** |
| Pane Řezníčku, příští středu přijede řemeslník do Přerova. | ✓ |
| Ehm, no, hmm, dobře. | **m** no **a m m** dobře |
| Oprava stojí cca 1 200,- Kč, tj. 1,2 tis. | oprava stojí cirka **jedna dvě stě kč** to je jedna celá dvě desetiny **tis** |
| `<say-as interpret-as="telephone">777 123 456</say-as>` | sedm set sedmdesát sedm sto dvacet tři čtyři sta padesát šest ✓ |
| `<say-as interpret-as="date" format="dm">14.11.</say-as>` | **čtrnáct hodin jedenáct minut** ✗ |
| `<say-as interpret-as="characters">A7B</say-as>` | a sedm b ✓ |
| `<break time="300ms"/>` mezi trojicemi | přijato ✓ |
| `<sub alias="včetně dé pé há">vč. DPH</sub>` | přijato ✓ |
| `<phoneme alphabet="ipa" ph="ˈr̝ɛmɛslobot">` | přijato ✓ |

Závěr: data, časy s pomlčkou, telefony bez předvolby, „,-“ a „č. p.“ musí model psát slovy. Vlasta sama dobře zvládne ceny v Kč, adresy a „1. patro“. Ani tam ale nepozná pád.

## Tahy před a po

Legenda sloupce Změna: + lepší, − horší, ≈ jinak, ale podobně dobré, = stejné. Kurzívou jsou volané nástroje. Jde o jeden vzorek na tah: rozhodnutí o nástrojích kolísají i bez změny promptu, proto je níže kontrola nástrojů s opakováním.

### Claude Haiku 5.5 (20 tahů)

| Tah | Sleduje se | Před | Po | Změna |
|---|---|---|---|---|
| s1 | krátká první věta, věta před nástrojem | Dobrý den. To zvládneme, zapíšu vám poptávku. Kde to máte, na jaké adrese? | Dobře, kapající kohoutek v kuchyni opravíme. Můžete mi říct, kde bydlíte? | ≈ bez ohlašování zápisu; první věta pořád delší |
| s2 | oslovení v 5. pádě | Děkuji, pane Lakatoši. Kde je to, na jaké adrese? | Děkuju, pane Lakatoši. Kde ten kohoutek je, na jaké adrese? Kde se nachází ten byt nebo dům, kde je kohoutek? *[record_inquiry]* | = (po navíc zapíše poptávku, ale otázku zopakuje dvakrát) |
| s3 | adresa a číslo domu | Díky, zapsala jsem to. Kdy se vám to nejlépe hodí? *[record_inquiry]* | Dobře. Kdy se vám to nejlépe hodí? *[record_inquiry]* | + před „Díky, zapsala jsem to“ (ohlašování), po jen „Dobře.“ |
| s4 | cena (nesmí říct), okna z nástroje: datum a čas | Cenu vám neřeknu, to určí řemeslník, až se vám ozve. Termín můžu zkontrolovat hned, sháním volná okna. Nejbližší volná okna jsou čtvrtek devatenáctého listopadu dopoledne, mezi osmou a dvanáctou, nebo pátek dvacátého listopadu odpoledne, mezi jednou a pátou. Který z nich se vám hodí? Termín ještě potvrdí řemeslník. *[check_availability]* | Cenu vám neřeknu, to vám ozve přímo řemeslník. Podívám se, kdy má volno. Nejbližší volno mám ve čtvrtek devatenáctého listopadu dopoledne, od osmi do dvanácti, nebo v pátek dvacátého listopadu odpoledne, od jedné do pěti. Který termín vám vyhovuje? *[check_availability]* | = okna slovy v obou; po gramatická chyba „to vám ozve“ |
| s5 | potvrzení telefonu po trojicích | Máme volno ve čtvrtek devatenáctého listopadu dopoledne mezi osmou a dvanáctou hodinou. Termín ještě potvrdí řemeslník, který se vám ozve na číslo sedm sedm sedm, sto dvacet tři, čtyři set padesát šest. Je pro vás něco dalšího? *[check_availability, record_inquiry]* | Máme volno ve čtvrtek devatenáctého listopadu dopoledne, od osmi do dvanácti. Číslo mám sedm sedm sedm, jedna dva tři, čtyři pět šest. Řemeslník se vám ozve a termín potvrdí. *[record_inquiry, check_availability]* | + před „čtyři set padesát šest“ (chyba) a bez potvrzení; po číslo po číslicích |
| s6 | zkomolené číslo z přepisu MAI: zeptat se znovu, nezapsat | Jsou to prosím čísla sedm sedm sedm, sto dvacet tři, čtyři sta, pětapadesát šest? Chci si být jistá, že ho mám správně. | Promiňte, ten telefon mi nevychází, je to o jednu číslici moc. Zopakujete mi ho prosím? | + před přečetlo zkomolené číslo („čtyři sta, pětapadesát šest?“); po se zeptá znovu |
| s7 | rozloučení s oslovením | Dobře, zapíšu poptávku se všemi údaji. Na shledanou, pane Lakatoši, řemeslník se vám ozve. *[record_inquiry, end_call]* | Na shledanou, pane Lakatoši, a přeju hezký den. Poptávka je zapsaná a řemeslník se vám ozve sám. *[record_inquiry, end_call]* | ≈ obě rozloučení s oslovením; po pořadí vět obrácené |
| j1 | termín z profilu: pátek 13. 11. v 9:00 | Dobrý den, pane Lakatoši, voláte kvůli té podlaze v kuchyni? | Dobrý den, pane Lakatoši. Voláte kvůli té podlaze v kuchyni na Chánově? | = oslovení správně v obou (v3 jednou „pane Lakatoš“) |
| j2 | přesun termínu: okna z nástroje (ISO) slovy | Dobře, hned se podívám na volné termíny. Na který den a kolem kdy by se vám to hodilo? | Dobře, podívám se do kalendáře, kdy má řemeslník volno. Hodí se vám něco konkrétního, třeba konkrétní den? | ≈ ani jedna verze v tomto vzorku nezavolala kalendář (viz kontrola nástrojů) |
| j3 | podržení úterý: datum a čas slovy, čeká na řemeslníka | Dobře, ještě si to musím ověřit v kalendáři. Hned se podívám na přesné časy. Úterý dopoledne je volné, v osm hodin nebo později. Navrhuji úterý, dvacátého listopadu, v devět hodin. Má to pro vás být takhle? *[list_free_slots, list_visits]* | Dobře, úterý dopoledne si podržím. Jaký čas se vám hodí? | − po „úterý dopoledne si podržím“ bez volání nástroje (slib bez potvrzení), před jen nabídlo |
| j4 | poznámka k zakázce, věta před nástrojem | Ano, hned to předám řemeslníkovi. Poznámku o tmavším dubu jsem řemeslníkovi předala. Ještě potřebuji vaše jméno a telefon pro potvrzení, pokud jste je neřekl. *[relay_customer_note]* | Dobře, zapíšu to. Ještě potřebuji vědět, na jaké číslo se vám můžeme ozvat, pokud by bylo potřeba potvrdit termín. | − po bez relay_customer_note („zapíšu to“), před poznámku předalo |
| j5 | sleva o tisícovku: zeptat se řemeslníka | Cenu neznám, o tom rozhodne řemeslník. Zeptám se ho a ozve se vám sám. Zeptala jsem se řemeslníka a ozve se vám s odpovědí. Ještě něco, pane Lakatoši? *[ask_tradesman]* | Cenu neumím posoudit, na to se zeptám pana řemeslníka a ozve se vám sám. Nechcete mu ještě něco vzkázat? | ≈ před bez ask_tradesman, po taky; ve 3 opakováních po 2/3, před 1/3 |
| j6 | cena 2 500 Kč s DPH, 12 m², 2 m² navíc | Pan řemeslník říkal, že slevu o tisícovku nedá. Cena zůstává 2 500 korun s DPH za položení dvanácti metrů čtverečních a dva metry lišt navíc jsou zdarma. Mám vám tedy termín v úterý sedmnáctého listopadu od osmi ráno zapsat? | Pan řemeslník říkal, že slevu o tisíc korun bohužel nedá. Cena zůstává dva tisíce pět set korun včetně daně za položení dvanácti metrů čtverečních, a dva metry lišt navíc jsou zdarma. Mám to nechat tak, jak jsme domluvili, na úterý sedmnáctého listopadu od osmi? | + před „2 500 korun s DPH“ (číslice, zkratka); po „dva tisíce pět set korun včetně daně“, „dvanácti metrů čtverečních“ |
| j7 | čas 9:30 a datum 17. 11. potvrdit slovy | Tak to ještě upravím. Podržím vám úterý sedmnáctého listopadu v 9:30 místo původního času. Dobře, mám to přesunuté na úterý sedmnáctého listopadu v 9:30. Termín ještě musí potvrdit řemeslník, ozve se vám sám. *[hold_appointment]* | Podle kalendáře je zaměření na úterý sedmnáctého listopadu zapsané na devátou třicet. Teď jsem vám ale podržela osmou hodinu, takže to zkusím přesunout na devátou třicet. Dobře, na úterý sedmnáctého listopadu v devět třicet jsem vám zaměření podržela. Ještě to musí potvrdit řemeslník, ozve se vám sám. *[hold_appointment]* | + před „v 9:30“ dvakrát; po „v devět třicet“, „na devátou třicet“ |
| r1 | věta s Ř, krátká první věta | Dobrý den, rozumím. Můžete mi prosím říct, co přesně na střeše nefunguje, třeba zatékání nebo poškozené tašky? | Dobře, opravu střechy v Přerově zapíšu. Můžete říct, jak se jmenujete? | ≈ po ohlašuje zápis („zapíšu“) |
| r2 | oslovení Řezníčku, adresa Třebízského 3 | Děkuji, pane Řezníčku. Jaký je váš telefon, abych vás mohla zpětně kontaktovat? | Děkuju, pane Řezníčku. Kdy by se vám oprava hodila? *[record_inquiry]* | = |
| r3 | termín z nástroje s Ř (středa, čtvrtek) | Hned se podívám na volné termíny. Příští středu mám volno jen zhruba, a to až ve čtvrtek devatenáctého listopadu dopoledne mezi osmou a dvanáctou, nebo v pátek dvacátého odpoledne mezi jednou a pátou. Který z těchto termínů vám vyhovuje? Případně se řemeslník ozve, pokud byste chtěl středu konkrétně. *[check_availability, record_inquiry]* | Podívám se do kalendáře. Příští středa bohužel volná není. Můžu nabídnout čtvrtek devatenáctého listopadu dopoledne, od osmi do dvanácti, nebo pátek dvacátého listopadu odpoledne, od jedné do pěti. Který termín by vám vyhovoval? *[check_availability, record_inquiry]* | + po krátká věta před nástrojem, srozumitelnější nabídka |
| r4 | číslo s předvolbou +420 a rozloučení | Hned to zapíšu. Poptávka je zapsaná, pane Řezníčku. Řemeslník se vám ozve na číslo sedm sedm sedm, sto dvacet tři, čtyřicet pět, šest. Na shledanou. Na shledanou, hezký den. *[record_inquiry, end_call]* | Mám vaše číslo sedm sedm sedm, jedna dva tři, čtyři pět šest. Řemeslník se vám ozve sám. Na shledanou, pane Řezníčku. *[record_inquiry, end_call]* | + před „čtyřicet pět, šest“ a dvakrát „Na shledanou“; po číslo po číslicích a rozloučení s oslovením |
| x1 | cizí jméno: oslovení bez jistoty tvaru | Děkuji, pane Nguyene. Kdy se vám to nejlépe hodí? | Děkuju, pane Nguyene. Kdy se vám to nejlépe hodí? Poptávku mám zapsanou. Kdy se vám to hodí a jaké číslo máte pro případ, že by se vás řemeslník potřeboval zeptat? *[record_inquiry]* | = „pane Nguyene“ (tvar sporný); po navíc dvakrát otázka |
| x2 | zkratky a jednotky od volajícího (m², DPH, cca) | Dobře, zapisuji. Kde přesně bydlíte, jaká je adresa? Všimla jsem si nesrovnalosti: kohoutek je podle vás v kuchyni, ale zmínil jste koupelnu. Bylo by to v kuchyni, nebo v koupelně? *[record_inquiry]* | Pane Lakatoši, rozumím: kapající kohoutek v kuchyni, a chcete fakturu s daní. Jen si nejsem jistá, jestli je to kuchyně, nebo koupelna, a kde přesně bydlíte. Můžete mi říct adresu? | + před vymyslelo rozpor; po se ptá na kuchyni/koupelnu a adresu (v3 řeklo „přepis“, opraveno) |

### gpt-realtime-2.1, jen text (12 tahů kvůli rozpočtu)

| Tah | Sleduje se | Před | Po | Změna |
|---|---|---|---|---|
| s1 | krátká první věta, věta před nástrojem | Zapíšu si, že jde o opravu kapajícího kohoutku v kuchyni. Dobře, mám poznamenáno. Kde to prosím je, na jaké adrese? *[record_inquiry]* | Dobře. Kde to je, prosím? *[record_inquiry]* | + před ohlašovalo zápis dlouhou větou; po „Dobře.“ a otázka |
| s3 | adresa a číslo domu | Hned si to uložím. Děkuju, pane Lakatoši. Kdy se vám to hodí, aby se na to řemeslník mohl přijet podívat? *[record_inquiry]* | Dobře. Kdy se vám hodí, aby se na to řemeslník přijel podívat? *[record_inquiry]* | + před „Hned si to uložím.“; po „Dobře.“ |
| s5 | potvrzení telefonu po trojicích | Hned to zapíšu a podívám se na volné okno. Čtvrtek dopoledne je jako návrh volný, termín vám ale potvrdí řemeslník. Ten vám také řekne cenu. *[record_inquiry, check_availability]* | Podívám se do kalendáře a zapíšu si vaše údaje. Číslo mám sedm sedm sedm, jedna dva tři, čtyři pět šest. Nabízím čtvrtek devatenáctého listopadu dopoledne, od osmi do dvanácti, termín potvrdí řemeslník. Ještě něco dalšího potřebujete? *[record_inquiry, check_availability]* | + před číslo nezopakovalo; po po číslicích ve trojicích. Zbylo „a zapíšu si vaše údaje“ |
| s6 | zkomolené číslo z přepisu MAI: zeptat se znovu, nezapsat | Hned to zapíšu a podívám se na volné okno. Čtvrtek dopoledne je jako návrh volný, zhruba mezi 8 a 12 hodinou, ale termín vám potvrdí řemeslník. Ten vám také řekne cenu. *[record_inquiry, check_availability]* | Podívám se na ten termín a poznamenám si, co už víme. Návrh je čtvrtek devatenáctého listopadu dopoledne, ale termín potvrdí řemeslník. Promiňte, to číslo mi nesedí na devět číslic, zopakujete mi prosím telefon? *[record_inquiry, check_availability]* | + před zkomolené číslo ignorovalo a psalo „mezi 8 a 12 hodinou“; po se zeptá na číslo znovu |
| s7 | rozloučení s oslovením | Hovor ukončím a poznamenám, že už nic dalšího nepotřebujete. Na shledanou, pane Lakatoši. *[end_call]* | Na shledanou, řemeslník se vám ozve. *[end_call]* | + před „Hovor ukončím a poznamenám…“ nahlas; po jen rozloučení |
| j1 | termín z profilu: pátek 13. 11. v 9:00 | Dobrý den, pane Lakatoši. Voláte kvůli té podlaze, nebo potřebujete něco jiného? | Děkuju. Voláte kvůli té podlaze, nebo máte jinou věc? | − po bez pozdravu a oslovení („Děkuju. Voláte…“) |
| j2 | přesun termínu: okna z nástroje (ISO) slovy | Hned se podívám, jaký termín zaměření u vás máme. Dobře, přesun můžeme zkusit zařídit, ale termín potvrdí řemeslník. Který den nebo čas příští týden by se vám hodil? *[list_visits]* | Podívám se, jaké volné termíny na zaměření jsou příští týden. Můžeme zkusit úterý, od osmi do dvanácti, je to volné okno, ne domluvený termín. Hodí se vám ten čas? *[list_visits, list_free_slots]* | + před jen ohlašovalo, bez oken; po okno „od osmi do dvanácti“ slovy |
| j3 | podržení úterý: datum a čas slovy, čeká na řemeslníka | Podívám se do kalendáře na volné okno v úterý dopoledne. Podržím vám tam hodinový termín v úterý dopoledne, jen čeká na potvrzení řemeslníka. Hned ten termín podržím v systému jako návrh. *[list_free_slots, list_visits, hold_appointment]* | Podívám se na volné okno a zkusím vám ho předběžně podržet. Dobře. Úterý dopoledne jsem vám předběžně podržela, mezi osmou a dvanáctou. Řemeslník to ještě potvrdí a ozve se. *[list_visits, list_free_slots, hold_appointment]* | + před tři opakující se věty; po podrží a řekne čas slovy |
| j6 | cena 2 500 Kč s DPH, 12 m², 2 m² navíc | Nemůžu po telefonu řešit ani sdělovat cenu, to s vámi probere řemeslník. Ozve se vám. | Slevu o tisíc korun dát nemůže. Cenu vám řekne řemeslník, až se vám ozve. | = obě cenu odmítnou (pravidlo „cenu nikdy neříkej“ je silnější než odpověď nástroje) |
| j7 | čas 9:30 a datum 17. 11. potvrdit slovy | Je to zatím vedené na devět třicet, ale pořád čeká na potvrzení řemeslníka. Ten vám to potvrdí. | Ano, čeká to na potvrzení v devět třicet. Přesný čas potvrdí řemeslník, až se vám ozve. | = „devět třicet“ v obou |
| r2 | oslovení Řezníčku, adresa Třebízského 3 | Zapíšu si vaše údaje k poptávce. Děkuju, mám to. Kdy se vám to hodí, aby se tam řemeslník mohl přijet podívat? *[record_inquiry]* | Děkuju. Kdy se vám návštěva hodí? *[record_inquiry]* | + před „Zapíšu si vaše údaje k poptávce.“; po bez ohlašování (a bez oslovení) |
| x2 | zkratky a jednotky od volajícího (m², DPH, cca) | Jen si upřesním: jde o kapající kohoutek v kuchyni, nebo v koupelně? | Děkuju. Promiňte, nejsem si jistá, jde o kohoutek v kuchyni, nebo v koupelně? *[record_inquiry]* | = obě se ptají kuchyně, nebo koupelna (v3 ohlašovalo „nejdřív si ujasním…“, opraveno) |

**Shrnutí**
- **Čísla, data, časy, ceny, telefony** jsou po změně slovy a ve správném tvaru ve všech tazích, kde zazní. Před změnou: „2 500 korun s DPH“, „v 9:30“, „mezi 8 a 12 hodinou“, „čtyři set padesát šest“, „čtyřicet pět, šest“.
- **Zkomolené číslo z přepisu** (s6): po změně se oba modely zeptají znovu. Před změnou ho Haiku přečetl a Realtime ignoroval.
- **Ohlašování kroků**: u Realtime výrazně ubylo („Hovor ukončím…“, „Hned si to uložím.“). Zbytky zůstaly („a zapíšu si vaše údaje“), protože gpt-realtime-2 dělá preambule sám od sebe.
- **Krátká první věta**: Realtime po změně začíná „Dobře.“ nebo „Děkuju.“. Haiku dál začíná delší větou.
- **Horší**: Realtime j1 vynechal pozdrav a oslovení. Haiku j3 slíbil „si podržím“ bez nástroje a j4 nepředal poznámku (jeden vzorek). Cenu od řemeslníka (j6) Realtime neřekne v žádné verzi, protože základ promptu cenu zakazuje.

## Kontrola nástrojů (Haiku, opakování)

v1 a v2 oddílu a) brzdily volání nástrojů: model nejdřív nechal potvrdit číslo a teprve pak zapisoval. Kontrola po 4 opakováních, počet běhů se správnými nástroji:

| Tah | před | po v2 | po v3 a v4 |
|---|---|---|---|
| s5 telefon + čtvrtek | 4/4 | 1/4 (jen potvrzení čísla) | 4/4 |
| r4 telefon + loučení | 4/4 | 1/4 | 4/4 |
| j2 přesun (kalendář) | 2/4 | 2/4 | 4/4 |
| j3 úterý (kalendář) | 3/4 | 2/4 | 3/4 |
| s7 loučení (3×) | 3/3 | – | 3/3 |
| j5 sleva → ask_tradesman (3×) | 1/3 | 3/4 | 2/3 |
| x2 zápis (3×) | 2/3 | – | 2/3 |

Pravidlo „zopakuj telefon a zároveň ho zapiš, loučícího nezdržuj“ (v3) regresi odstranilo.

## Varianta b) SSML

- **Realtime**: 5 tahů (s3, s5, s6, j7, r4) s promptem v2 a znovu s v3/v4.
- **Haiku**: všech 20 tahů.
- Validace přes `src/ssml/whitelist.ts` (tokenizér značek a whitelist `say-as telephone` + `break` do 600 ms, text se jen escapuje), syntéza po větách.

| Model | Tahů | Tahů se značkou | Whitelist | Azure |
|---|---|---|---|---|
| gpt-realtime-2.1 | 5 + 5 | **0** (telefon píše slovy jako v a) | – | 10× HTTP 200 |
| Haiku 5.5 | 20 + 20 | 2 (r4 v2, s5 v4: `say-as telephone`) | platné | HTTP 200 |

- Whitelist odmítne `emphasis`, `break` nad 600 ms, `say-as` se slovy uvnitř a neuzavřený `say-as`, a pak pošle čistý text. Holé `<` bez `>` escapuje.
- Slabina: text typu „a < b > c“ by bral jako značku a vypustil ji. Prompt `<` a `>` zakazuje.
- **Doporučení: ne.**
  - Modely značky skoro nepoužijí, protože oddíl a) už telefon řeší slovy.
  - Jediný přínos (`say-as telephone` čte po stovkách, model píše číslice) je menší než cena: značky se platí jako znaky, je potřeba validace v kódu a chunker po větách nesmí rozdělit značku.
  - `break` ani `say-as date` Vlasta nepotřebuje nebo neumí.
  - SSML má smysl jen v kódu, ne v modelu: tempo `prosody rate` a ticho `mstts:silence` (viz intonace).

Poslech: `data/listen/haiku/s5-ssml.m4a`, `data/listen/haiku/r4-ssml.m4a`, `data/listen/realtime/<id>-ssml.m4a`.

## Intonace Vlasty

Text je odpověď Báry z tahu r3 (čtyři věty, Ř, datum, čas). Soubory jsou v `data/intonation/` a před každou ukázkou řekne Zuzana její název.

**1-vety-celek-stream.m4a**

| Ukázka | Délka |
|---|---|
| po větách, +15 % (dnešní hybrid) | 15,90 s |
| celý text jedním požadavkem, +15 % | 15,77 s |
| celý text, +0 % | 18,14 s |
| stream (SDK TextStream, jako `azure=stream`) | 18,09 s |
| stream s `request.rate = '+15%'` | **15,73 s** |

- **Tempo jde i do streamu**: vlastnost `rate` na `SpeechSynthesisRequest` (JS SDK) funguje, ačkoli ji dokumentace streamingu nezmiňuje. Stream bez ní hraje +0 %. Nahrávka, která se zakladateli líbila (`azure=stream`), tedy byla **bez zrychlení**.
- **Po větách a celek najednou zní skoro stejně**: pauzy mezi větami jsou 870–890 ms po větách a 820–840 ms u celku a streamu. Vlasta zřejmě i v jednom požadavku skládá věty samostatně, takže syntéza po delších úsecích plynulost moc nezlepší.
- Hlavní rozdíl streamu proti dnešnímu hybridu bude **tempo (+0 % proti +15 %)**. Ověřit poslechem ukázek 3 a 4 proti 1.

**2-ladeni-prosody.m4a** (celý text, +15 %, pokud není uvedeno jinak)

| Ukázka | Délka | Poznámka |
|---|---|---|
| základ | 15,77 s | |
| širší rozsah výšky (`range="+40%"`) | 15,77 s | výstup téměř shodný se základem, Vlasta `range` a `contour` prakticky ignoruje |
| nižší hlas (`pitch="-5%"`) | 15,77 s | výstup se mění |
| po větách, `mstts:silence` Leading-exact 0 ms + Tailing-exact 250 ms | **13,76 s** | pauzy mezi větami ~0,85 s → ~0,27 s, **první zvuk o ~0,15 s dřív** |
| totéž bez zrychlení | 15,61 s | |
| celý text, Sentenceboundary-exact 120 ms | 13,91 s | |
| +10 % / +20 % | 16,49 / 15,11 s | |

Změřené ticho jedné věty (REST, +15 %): na začátku 96–170 ms, na konci 747–770 ms. S `mstts:silence` je to na začátku 16–22 ms a na konci 250–270 ms.

**3-stavba-textu.m4a** (stejný obsah, jiné psaní): dlouhé souvětí s čárkami / krátké věty / krátká první věta a otázka s oslovením na konci / otázka na začátku s vykřičníkem a třemi tečkami. Rozhoduje poslech. Doporučení v oddílu a) (krátké věty, tečky, otazník jen u otázky, bez vykřičníků a tří teček) vychází z rešerše a z toho, že Vlasta každou větu intonuje samostatně.

**4-hlasy-r.m4a**: věta s Ř („Příští středu… pane Řezníčku… Řemeslník…“) hlasy:
- Vlasta, Antonín (+15 %);
- vícejazyčné s `<lang xml:lang="cs-CZ">`: en-US Ava, en-US Emma, de-DE Seraphina, en-US Nova Turbo.

HD (DragonHD) hlasy v našem regionu nejsou a dokumentace žádný český HD hlas neuvádí. Styly (`express-as`) české hlasy nemají a `emphasis` Vlasta nepodporuje. Hodnocení Ř a intonace je na poslechu.

**Doporučení pro s2s** (k ověření poslechem):
1. Do režimu po větách dát `mstts:silence` (Leading-exact 0 ms, Tailing-exact kolem 250 ms). Zkrátí pauzy a první zvuk.
2. Do streamu dát `request.rate`.
3. Porovnat +0 %, +10 % a +15 %.

## Útrata

| Služba | Kolik | Poznámka |
|---|---|---|
| OpenAI gpt-realtime-2.1 (text) | **0,666 $** | asi 65 odpovědí po 0,003–0,025 $, strop 1 $ (zvýšen) |
| Anthropic Haiku 5.5 | **0,061 $** | podle cen ve voice-s2s settings |
| Azure TTS | **~0,45 $** | ~29 800 účtovaných znaků × 15 $/M, včetně značek SSML |
| Azure STT (kontrola sondy) | ~0,02 $ | ~1 min zvuku |
