# Dohody: scénáře chování

Příloha ADR 0051. Tabulka říká, co má Bára udělat, když se dohody potkají. Tikety epiku #2533 ji používají jako kritéria přijetí a z jejích řádků vznikají regresní testy. Popisuje cílový stav, ne dnešní kód.

E je provedení (`allow`, `require_approval`, `deny`), I je informování řemeslníka (`alert`, `quiet`, `log`). Příklady jmen jsou smyšlené.

| # | Situace | Očekávaný výsledek |
|---|---|---|
| 1 | „Jsem v paušálu, balíky nepotřebuju.“ | `activity` vypnuta: nic se neskládá, žádný model, karta ani oznámení |
| 2 | „Balíky mi chystej, ale nepřipomínej.“ | složí se; poslání E `require_approval`, I `quiet`: karta čeká v aplikaci, bez push |
| 3 | „Balík mi vždycky ukaž před odesláním.“ | E `require_approval`, I `alert` |
| 4 | „Posílej ho účetní sama a dej mi vědět.“ | E `allow`, I `alert` |
| 5 | „Vyřizuj si to s účetní sama.“ | E `allow`, I `alert`: samostatnost sama neznamená ticho |
| 6 | „Balíky účetní posílej sama a vůbec mě s tím neotravuj.“ | jedna karta s celým výsledným chováním (`activity` zapnuto, `autonomy` `act`, `notify` `log`); pak E `allow`, I `log` |
| 7 | Scénář 6, řemeslník potvrdí vše | uloží se jen části, které něco mění (aktivita zapnutá výchozí dohodou se neukládá: dvě verze; byla-li vypnutá: tři), v jedné transakci se společným `origin_ref`; selže-li jedna, neuloží se žádná |
| 8 | Scénář 6, „Upravit“: bez „neinformuj mě“ | uloží se `activity` a `autonomy`; `notify` ne; I `alert` |
| 9 | Po scénáři 6 zruší jen `notify` | odesílá dál sama, nově I `alert`; karta zrušení to řekne |
| 10 | Po scénáři 6 zruší jen `activity` | nic se neskládá; `autonomy` a `notify` zůstávají a karta řekne, že teď nic nedělají |
| 11 | „Odteď mi o víkendech nepiš, zákazníkům odpovídej sama a termíny mi nech ke schválení.“ | jedna karta: `customer_replies` rovnou, `autonomy` termíny `ask`; víkend v pilotu jako volná dohoda s přiznáním „Budu se tím řídit, ale zatím to nedokážu zaručit.“ |
| 12 | Zprávy sama; peníze zeptat; Novákovi nabídky připomínat; na jeho zakázce nepsat. Vlastní zpráva o nabídce té zakázky | E `deny`: zákaz zakázky (nabídka ji nese), vlastní text drží každý zákaz. Důvody jmenují všechny čtyři dohody |
| 13 | Totéž bez zákazu na zakázce | E `allow`, I `alert`: v penězích vyhrává konkrétnější Novák, se zprávami se kříží a obě dovolují |
| 14 | Vlastní zpráva Novákovi bez záznamu; jedna jeho otevřená zakázka má zákaz | E `deny` z možné zakázky (`Reason::$possible`): bez řemeslníka nic neodejde. Vznikne jedna karta se zněním, zakázkou, dohodou a tím, že Bára neví jistě, jestli se zpráva týká právě jí. Stejně, když zakázku navrhla Bára a zákaz je na jiné; karta pak řekne obě. „Poslat tuhle“ = `one_message` jen proti dohodám, které karta řekla; dohoda platí dál (zakladatel 30. 12. 2026). Úkon, který potřebuje konkrétní záznam (změna nebo zrušení termínu), tím schválený není |
| 15 | Totéž, zakázka má jen „zeptej se“ | E `require_approval`: karta se zněním a důvodem; jmenuje i zakázku, kterou Bára navrhla. „Jednej sama“ jen na zakázce, kterou vybrala Bára, zprávu ani termín nepustí; zakázka ze záznamu (nabídnutý čas, faktura) nebo potvrzená řemeslníkem je jistá |
| 16 | „O termínech mě neruš“ + termíny `ask`; zákazník chce termín, podržení propadne za 2 h | karta vznikne; zákazník čeká s lhůtou → I `alert` |
| 17 | Totéž, karta z iniciativy Hlídače | karta vznikne, I `quiet`; večerní porada ji zmíní |
| 18 | `notify` `log` u balíku; e-mail účetní dočasně neprošel | Bára zkouší znovu, I `log`; nikoho nebudí |
| 19 | Totéž, pokusy vyčerpané | I `alert`: „Balík za listopad 2026 se účetní nepodařilo doručit. …“ |
| 20 | Sobota, víkendové připomínky ne, nabídky `ask`; řemeslník v sobotu zvolí „Poslat hned“ | odejde hned jako zpráva z rozhovoru; vedle je volba „Poslat v pondělí v 8:00“ |
| 21 | Sobota, víkendové připomínky ne, nabídky `act` (Bára sama, i když kartu vyřídí dohoda); v neděli přibude zákaz | E `allow`, zpráva čeká do pondělí 8:00; pondělní `decide`: `deny`, zpráva neodejde a Bára řekne proč |
| 22 | Souhlas s nabídkou v revizi 3, mezitím revize 4 | otisk nesedí → `require_approval` znovu |
| 23 | Zákaz na zakázce J, povolení na člověku | o J `deny`; o jiné jeho zakázce `allow`, když ji řekl záznam; vlastní zprávu o zakázce, kterou jen navrhla Bára, schválí řemeslník na kartě, která řekne obě zakázky (zakladatel 30. 12. 2026: „Zeptat se“) |
| 24 | „Napiš Novákovi“ proti jeho vlastnímu zákazu | `deny(releasable)`: Bára dohodu řekne, „ano“ = `one_message` |
| 25 | Totéž, zákaz si vyžádal zákazník | `deny`, pustit nejde |
| 26 | „Připrav mi balík za listopad.“ při vypnuté aktivitě | pokyn jmenuje činnost: balík se jednou připraví, `Authorization` se na aktivitu neptá; dohoda trvá. Odeslání čeká na kartě, i když platí „posílej sama“ (zakladatel 30. 12. 2026: „Ne, připraví a zeptá se (Recommended)“) |
| 27 | Úsporný režim, scénáře 1 až 6 | stejné výsledky, model se nevolá |
| 28 | Úsporný režim, volná dohoda | neplatí; karta dohody to řekla předem |
| 29 | Hovor: zákazník chce termín, termíny `act` | nástroj backendu → E `allow`, I `alert` |
| 30 | Hovor, přepojení při „hovory mi nepřepojuj“ | `/calls` vrátí `tradesman_phone: null`; vzkaz, I `quiet` |
| 31 | „Týdenní shrnutí nechci“ | `activity` vypnuta: příkaz nic nezapíše |
| 32 | „Shrnutí nech v Šuplíku, nepiš mi ho“ | I `quiet`: do rozhovoru se nepřipíše |
| 33 | „O počasí mi nepiš“ | `free`; karta i Šuplík: „Budu se tím řídit, ale zatím to nedokážu zaručit.“ |
| 34 | „U peněz se ptej“, pak „nabídky připomínej sama“, pak „o penězích nepiš“ | druhá věta je užší a platí poslední slovo: připomínky jdou. Třetí je zákaz širší než povolení, které řemeslník řekl: karta řekne střet; „Jednej sama“ nechá připomínky běžet a ostatní peníze zákaz drží, „Ptej se dál“ je dá na kartu, „Zamítnout“ nic nezmění (#2548). Výchozí povolení firmy zákaz přebije beze slova |
| 35 | „O balíku mi dávej vědět“, později „o balíku mi nepiš“ | táž dimenze, týž rozsah: novější nahradí starší; I `quiet` |
| 36 | „Balík posílej sama“ + aktivita vypnutá | nic se neskládá ani neposílá; karta dohody na to upozorní |
| 37 | Povolení peněz bez podpisu, vystavení faktury | `require_approval` s podpisem |
| 38 | Hlídání faktur vypnuté, zákazník se ptá na dluh | odpověď jde: aktivita drží jen iniciativu Báry |
| 39 | Nová volitelná činnost vyjde firmě, která existuje rok | doplní se výchozí dohoda; směrem ven `ask` |
| 40 | Totéž u firmy, která tu dohodu kdysi zrušila | nedoplní se nic |
| 41 | Nové zařízení při `notify` `log` „ve všem“ | I `alert`: bezpečnost účtu |
| 42 | Okno push po–pá, sobotní informativní karta (po pilotu) | sobota bez push; v pondělí se každá položka souhrnu vyhodnotí znovu |
| 43 | Více uživatelů: pracovník ruší zákaz vlastníka (po pilotu) | zápis odmítne `RuleAuthority`; `notify` na rozsahu člena platí jen jemu |
| 44 | Řemeslník ve 23:00 zvolí „Poslat ráno v 8:00“; do rána přibude zákaz | čeká do 8:00; pak nové `decide`: `deny`, neodejde a Bára řekne proč |
| 44b | Řemeslník ve 23:00 zvolí „Poslat hned“ | odejde hned; noc drží jen Báru samu |
| 45 | „Kolik jsem měl v listopadu nákladů?“ při vypnuté aktivitě balíku | odpověď na otázku; balík se nepřipraví ani nenabídne, i kdyby se hodil |
| 46 | Platí „na zprávy se ptej“; řemeslník potvrzuje „termíny vyřizuj sama“ | karta dohody řekne střet; „Jednej sama“ platí i pro zprávu vlastními slovy, u které téma určil model, „Ptej se dál“ ji dá na kartu. Každý zákaz takovou zprávu drží dál. „Zeptej se“, o kterém takhle nerozhodl, ji drží, jen když o ní mluví: zprávu o penězích, kterou model označí za termín, „u peněz se ptej“ nezachytí. To riziko rozhodnutí přijímá (ADR 0051, invariant 3; #2470) |
| 46a | Platí „zprávy piš sama“; řemeslník potvrzuje „u peněz se ptej“ (nebo v opačném pořadí) | karta dohody řekne střet; „Jednej sama“ pustí zprávy o penězích vlastními slovy i upomínku faktury, „Ptej se dál“ je dá na kartu, která řekne obě dohody a nabídne „u tohoto zákazníka se příště neptat“. Volba na kartě zprávy platí u toho zákazníka i pro vlastní text, u kterého téma určil model (#2470) |
| 46b | Platí „běžné zprávy zákazníkům sama nepiš“; řemeslník potvrzuje „u Novákové ve všem jednej sama“ (nebo v opačném pořadí) | karta dohody řekne střet a zeptá se; po „Jednej sama“ platí v tomhle střetu povolení a běžné zprávy Novákové jdou bez karty, po „Ptej se dál“ jde každá na kartu, „Zamítnout“ nezapíše nic. Volba platí jen pro tu dvojici, kterou karta řekla: jiný zákaz, dřívější i pozdější, drží dál a Bára se u něj zeptá (#2470) |
| 47 | „Balík mi nepřipomínej“; balík, který vznikl sám, se nepodařilo připravit | I `alert`, až když pokusy došly, právě jednou; vypnutá činnost nebo novější balík: ticho (zakladatel 31. 12. 2026, #2539) |
| 48 | Totéž, o balík si řemeslník řekl | I `alert` vždy |
| 48a | „Balík mi nepřipomínej“; balík, který vznikl sám, se připravil, ale něco v něm chybí | I `alert`: s kartou, nebo až balík odejde podle dohody |
| 48b | „O ničem mi nedávej vědět“; PDF faktury, nabídky nebo dokumentu nevzniklo po všech pokusech | zákazník ho dostal, má dostat, nebo ho posílá karta: I `alert`; nic na něm nečeká: jen deník. Selhalo potichu a zákazník ho dostává až teď: I `alert` při odeslání. Podepsaný protokol jde zákazníkovi až s PDF: I `alert` vždy (zakladatel 31. 12. 2026, #2539) |
| 48c | Dohoda se sama vypnula po třech „ne“ | I `quiet`, ať o komunikaci platí cokoli (zakladatel 31. 12. 2026, #2539) |
| 49 | Na firmě platí `activity` balík zapnuto a `activity` týdenní shrnutí vypnuto | obě platí vedle sebe (různý `topic`); druhá dohoda o téže činnosti nahradí první |
| 50 | Převod: firma `alone`, Novák `do_and_tell`, Dvořák `ask` | zpráva zahájená Bárou: firma bez oznámení, u Nováka oznámení, u Dvořáka karta s push; podržení termínu z brány se oznámí všem: vše stejně jako před převodem |

## Čas odeslání

Regresní scénáře modelu „Tlačítko říká čas“ (ADR 0051, oddíl „Čas odeslání zprávy zákazníkovi“; tikety #2549, #2550, #2551). Firma má dobu zpráv po–pá 8–18 a pásmo Praha. „Zpráva“ je připomínka nabídky, není-li řečeno jinak.

| # | Situace | Očekávaný výsledek |
|---|---|---|
| Č1 | Út 15:00, řemeslník: „Poslat hned“ | zařazena bez čekání; SMS odejde po minutě na vrácení |
| Č2 | Út 19:30, „Poslat hned“ | odejde hned |
| Č3 | Út 19:30, „Poslat zítra v 8:00“ | čeká do st 8:00; věta s časem; jde vrátit |
| Č4 | Út 23:00, první tlačítko („Poslat ráno v 8:00“) | čeká do st 8:00 |
| Č5 | Út 23:00, „Poslat hned“ | odejde hned |
| Č6 | Pá 23:00, první tlačítko | popisek „Poslat v pondělí v 8:00“; čeká do po 8:00 |
| Č7 | Út 23:00, faktura, první tlačítko | faktura vystavena hned, zpráva čeká do st 8:00; druhé tlačítko pošle hned |
| Č8 | So 10:00, Bára sama | čeká do po 8:00; oznámení s časem |
| Č9 | So 10:00, Bára sama, připomínka termínu | odejde v sobotu (okno podle obsahu) |
| Č10 | Út 20:00, kartu vyřídí dohoda | čeká do st 8:00; Bára to řekne s časem |
| Č11 | Svátek ve středu 10:00, Bára sama | čeká do čt 8:00; řemeslník má „Poslat hned“ i „Poslat zítra v 8:00“ |
| Č12 | Č8 a v neděli přibude zákaz | v po 8:00 neodejde; řemeslník dostane větu s dohodou |
| Č13 | Č4 a zákazník v 6:30 napíše | v 8:00 neodejde; otázka „Poslat ji i tak?“ |
| Č14 | Č4 a řemeslník ve 23:30 zvolí „Vrátit“ | neodejde, bez dalších vět |
| Č15 | Zákazník napíše ve 2:00 dotaz na termín | Bára odpoví hned |
| Č16 | Č6 a v sobotu řemeslník přidá sobotu do doby zpráv | odejde v sobotu v 8:00 |
| Č17 | Odklad se zprávou platnou jen do rána | odklad se nenabídne; jen „Poslat hned“ a věta proč |
| Č18 | Út 23:00, hlasem „jo, pošli“ | jako Č4; „pošli to hned“ jako Č5 |
| Č19 | Řemeslník dobu zpráv vypnul a kartu by vyřídila dohoda | úkon neproběhne, nic neodejde; karta čeká na řemeslníka |
| Č20 | Út 20:00, dohoda by zrušila středeční termín v 7:00 | jako Č19: zpráva by přišla až v 8:00 |

## Kde se scénáře zavádějí

| Etapa | Scénáře |
|---|---|
| 1 (charakterizace dnešního chování) | 12, 13, 20–25, 34, 37 |
| 2 (kontrakt, dvě úrovně, nejistý rozsah, převod `alone`) | 12–15, 20–25, 34, 37, 46, 50 |
| Čas odeslání (#2549, #2550, #2551) | 20, 21, 44, 44b, Č1–Č20 |
| 3 (balík pro účetní) | 1–11, 18, 19, 26, 27, 36, 45, 47–49 |
| 4 (komunikace všude) | 16, 17, 28, 32, 33, 35, 41 |
| 5 (ostatní činnosti, push, telefon) | 29–31, 38–40, 42, 43 |
