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
| 6 | „Balíky účetní posílej sama a vůbec mě s tím neotravuj.“ | jedna karta, tři dohody (`activity` zapnuto, `autonomy` `act`, `notify` `log`); pak E `allow`, I `log` |
| 7 | Scénář 6, řemeslník potvrdí vše | tři verze v jedné transakci, společný `origin_ref`; selže-li jedna, neuloží se žádná |
| 8 | Scénář 6, „Upravit“: bez „neinformuj mě“ | uloží se `activity` a `autonomy`; `notify` ne; I `alert` |
| 9 | Po scénáři 6 zruší jen `notify` | odesílá dál sama, nově I `alert`; karta zrušení to řekne |
| 10 | Po scénáři 6 zruší jen `activity` | nic se neskládá; `autonomy` a `notify` zůstávají a karta řekne, že teď nic nedělají |
| 11 | „Odteď mi o víkendech nepiš, zákazníkům odpovídej sama a termíny mi nech ke schválení.“ | jedna karta: `customer_replies` rovnou, `autonomy` termíny `ask`; víkend v pilotu jako volná dohoda s přiznáním „hlídám jen já při přemýšlení“ |
| 12 | Zprávy sama; peníze zeptat; Novákovi nabídky připomínat; na jeho zakázce nepsat. Vlastní zpráva o nabídce té zakázky | E `deny`: zákaz zakázky (nabídka ji nese), vlastní text drží každý zákaz. Důvody jmenují všechny čtyři dohody |
| 13 | Totéž bez zákazu na zakázce | E `allow`, I `alert`: v penězích vyhrává konkrétnější Novák, se zprávami se kříží a obě dovolují |
| 14 | Vlastní zpráva Novákovi bez záznamu; jedna jeho otevřená zakázka má zákaz | E `deny(scope_question)`: nic neodejde, Bára se zeptá, které zakázky se zpráva týká |
| 15 | Totéž, zakázka má jen „zeptej se“ | E `require_approval`: karta se zněním |
| 16 | „O termínech mě neruš“ + termíny `ask`; zákazník chce termín, podržení propadne za 2 h | karta vznikne; zákazník čeká s lhůtou → I `alert` |
| 17 | Totéž, karta z iniciativy Hlídače | karta vznikne, I `quiet`; večerní porada ji zmíní |
| 18 | `notify` `log` u balíku; e-mail účetní dočasně neprošel | Bára zkouší znovu, I `log`; nikoho nebudí |
| 19 | Totéž, pokusy vyčerpané | I `alert`: „Balík se nepodařilo odeslat“ |
| 20 | Sobota, víkendové připomínky ne, nabídky `ask` | E `require_approval`, `notBefore` pondělí; po souhlasu čeká, v pondělí nové `decide` |
| 21 | Jako 20, v neděli přibude zákaz | pondělní `decide`: `deny`; karta řekne proč |
| 22 | Souhlas s nabídkou v revizi 3, mezitím revize 4 | otisk nesedí → `require_approval` znovu |
| 23 | Zákaz na zakázce J, povolení na člověku | o J `deny`; o jiné jeho zakázce `allow` |
| 24 | „Napiš Novákovi“ proti jeho vlastnímu zákazu | `deny(releasable)`: Bára dohodu řekne, „ano“ = `one_message` |
| 25 | Totéž, zákaz si vyžádal zákazník | `deny`, pustit nejde |
| 26 | „Připrav balík za listopad“ při vypnuté aktivitě | provede se jednou; dohoda trvá |
| 27 | Úsporný režim, scénáře 1 až 6 | stejné výsledky, model se nevolá |
| 28 | Úsporný režim, volná dohoda | neplatí; karta dohody to řekla předem |
| 29 | Hovor: zákazník chce termín, termíny `act` | nástroj backendu → E `allow`, I `alert` |
| 30 | Hovor, přepojení při „hovory mi nepřepojuj“ | `/calls` vrátí `tradesman_phone: null`; vzkaz, I `quiet` |
| 31 | „Týdenní shrnutí nechci“ | `activity` vypnuta: příkaz nic nezapíše |
| 32 | „Shrnutí nech v Šuplíku, nepiš mi ho“ | I `quiet`: do rozhovoru se nepřipíše |
| 33 | „O počasí mi nepiš“ | `free`; karta i Šuplík: „hlídám jen já při přemýšlení“ |
| 34 | „U peněz se ptej“, pak „nabídky připomínej sama“, pak „o penězích nepiš“ | platí poslední slovo na témž rozsahu; karta řekne, co ukončuje |
| 35 | „O balíku mi dávej vědět“, později „o balíku mi nepiš“ | táž dimenze, týž rozsah: novější nahradí starší; I `quiet` |
| 36 | „Balík posílej sama“ + aktivita vypnutá | nic se neskládá ani neposílá; karta dohody na to upozorní |
| 37 | Povolení peněz bez podpisu, vystavení faktury | `require_approval` s podpisem |
| 38 | Hlídání faktur vypnuté, zákazník se ptá na dluh | odpověď jde: aktivita drží jen iniciativu Báry |
| 39 | Nová volitelná činnost vyjde firmě, která existuje rok | doplní se výchozí dohoda; směrem ven `ask` |
| 40 | Totéž u firmy, která tu dohodu kdysi zrušila | nedoplní se nic |
| 41 | Nové zařízení při `notify` `log` „ve všem“ | I `alert`: bezpečnost účtu |
| 42 | Okno push po–pá, sobotní informativní karta (po pilotu) | sobota bez push; v pondělí se každá položka souhrnu vyhodnotí znovu |
| 43 | Více uživatelů: pracovník ruší zákaz vlastníka (po pilotu) | zápis odmítne `RuleAuthority`; `notify` na rozsahu člena platí jen jemu |

## Kde se scénáře zavádějí

| Etapa | Scénáře |
|---|---|
| 1 (charakterizace dnešního chování) | 12, 13, 20–25, 34, 37 |
| 2 (kontrakt, dvě úrovně, nejistý rozsah) | 12–15, 20–25, 34, 37 |
| 3 (balík pro účetní) | 1–11, 18, 19, 26, 27, 36 |
| 4 (komunikace všude) | 16, 17, 28, 32, 33, 35, 41 |
| 5 (ostatní činnosti, push, telefon) | 29–31, 38–40, 42, 43 |
