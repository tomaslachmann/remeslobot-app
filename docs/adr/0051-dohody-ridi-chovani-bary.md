---
status: accepted
---

# Dohody řídí chování Báry: aktivita, samostatnost a komunikace

Rozhodl zakladatel 27. 12. 2026 (epik #2533; scénáře v `docs/architektura/dohody-scenare.md`). Upřesňuje ADR 0044 v části o dohodách jako oprávněních. Popisuje cílový stav; zavádí se po etapách a do té doby platí dnešní kód.

## Kontext

Dohody jsou oprávnění (ADR 0044, dodatek 5. 12. 2026). Kód je ale čte na několika místech a každé po svém: brána přes `AreaPermissions`, fronta odchozích zpráv přes `CustomerStop`, karty přes `AnswerCardByAgreement`, oznámení řemeslníkovi skoro vůbec. Z toho plynou tři díry:

- Všechny vynucené druhy míří na zákazníka nebo na čas. „Tohle mi neříkej“ nebo „tohle vůbec nedělej“ skončí jako volná věta, kterou kód nečte. V úsporném režimu, kde se model nevolá, taková dohoda neplatí.
- Úroveň samostatnosti „sama“ (`alone`) míchala dvě otázky: jestli smí Bára jednat bez ptaní a jestli o tom má říct. Respektovala ji jen dvě oznámení.
- Co Bára dělá sama od sebe (měsíční balík pro účetní, týdenní shrnutí), nejde dohodou vypnout. Koncept nabídky balíku (#2503) to řešil skokem přes myšlení modelu.

Zásada zakladatele, doslova: „dohody jsou autorizace pro báru na všechny tooly atd“.

## Rozhodnutí

Odpovědi zakladatele 27. 12. 2026 doslova:

1. K samostatnosti a komunikaci: „Dvě úrovně + komunikace (Recommended)“.
2. K tomu, že chybějící dohoda o aktivitě znamená vypnuto, k výjimkám z „neruš“, k nejistému rozsahu a k oknu pro push až po pilotu: „Ano, dopsat a založit tikety (Recommended)“.
3. K otázce, co s konceptem #2503: „Nechat otevřený, přepracovat (Recommended)“.
4. Ke třetímu review (okna a schválená zpráva), pravidlo doslova: „Bára jedná samostatně → respektuje časová okna. Řemeslník výslovně schválí okamžité odeslání → odejde hned, pokud tomu nebrání nepřekročitelná hranice. Řemeslník schválí odložené odeslání → před odesláním nové vyhodnocení.“ Navazuje na rozhodnutí z 23. 12. 2026 „Odejde hned jako z rozhovoru (Doporučeno)“.
   Upřesněno modelem času odeslání (#2549, #2550, #2551). K otázce, jestli je noční zeď taková hranice, zakladatel nejdřív: „Hele tohle je takové matoucí pro uživatele i pro kód. Chce to ux research, jak to nejlepe pripravit“. Po rešerši k modelu „Tlačítko říká čas“ včetně toho, že výslovné „hned“ platí i v noci: „Ano, i noční „hned“ (Recommended)“. K cíli odkladu, když další den není v době zpráv: „Pondělí a napsat to (Recommended)“. K odložené zprávě, když zákazník mezitím napsal: „Zeptat se (Recommended)“. K Báře podle dohody mimo dobu zpráv: „Čeká vždy (Recommended)“.
5. Kde má Bára říct, že si dvě dohody odporují (#2470): „Zvlášť při vzniku dohody“. K neúspěchu měsíčního balíku při dohodě „nepřipomínej“ (#2538): „Ano, potichu; na přání vždy (Recommended)“.
6. Dříve k větě, kterou Bára nezatřídí do struktury: „Uložit a říct to (Recommended)“. K úrovni „sama“: „Nemá provést a oznámit co udělala?“

### Tři dimenze

Každá dohoda odpovídá na jednu ze tří nezávislých otázek. Každá dimenze má vlastní druh dohody ve stejném úložišti (`rules`, `rule_versions`).

| Dimenze | Otázka | Druh | Hodnoty | Bez dohody |
|---|---|---|---|---|
| Aktivita | Má se tím Bára vůbec zabývat? | `activity` (nový; `topic` je jméno činnosti) | zapnuto, vypnuto | vypnuto |
| Samostatnost | Smí to provést sama? | `autonomy`, `never_initiate`, `customer_replies` | `autonomy`: zeptat se (`ask`), sama (`act`) | zeptá se |
| Komunikace | Má kvůli tomu řemeslníka vyrušit? | `notify` (nový) | `alert`, `quiet`, `log` | `alert` |

- Samostatnost a komunikace jsou nezávislé. „Vyřizuj si to sama“ neznamená „neinformuj mě“: Bára jedná sama a řekne to. Ticho je jen výslovná dohoda o komunikaci.
- Úroveň `alone` zaniká. Dnešní `do_and_tell` je `act` a jeho věta je „jednej sama“; „a dej vědět“ z ní mizí, protože komunikaci řeší jiná dohoda. Převod existujících dohod `alone` popisuje oddíl Převod `alone`.
- `autonomy` jde nově dát i na zakázku.
- `alert` je karta nebo oznámení a push. `quiet` je vidět v aplikaci (čekající rozhodnutí, Šuplík), bez push a bez věty v rozhovoru. `log` je jen deník.
- Dohoda o komunikaci nikdy nezruší čekající rozhodnutí. Karta, bez které se úkon neprovede, vznikne vždy; smí být tichá.
- Deník se píše vždy.

### Identita dohody

Na jednom rozsahu smí platit jedna dohoda téhož druhu a téhož `params.topic`. Hlídá to `EXCLUDE` nad `rule_versions` a týmž výrazem (`rule_version_topic()`) kontrola při zápisu (`RuleConflicts`). Druh, který má na rozsahu víc dohod vedle sebe, proto ukládá svou identitu do `topic`: `autonomy` a `notify` oblast, `activity` jméno činnosti. Funkce ani jádro se nemění a podle druhu se nevětví.

### Převod `alone`

Dnes `alone` ztiší jen oznámení o zprávě zákazníkovi, kterou Bára zahájila sama (šablona, vlastní text Hlídače). Úkon z brány oznámí vždy („Provedeno bez ptaní, oblast je povolená: …“ nebo vlastní text nástroje), stejně tak neúspěch a karta.

Rozhodnutí zakladatele 27. 12. 2026 k otázce, jestli má tomu, kdo řekl `alone`, po převodu přestat chodit i oznámení o úkonech z brány, doslova: „Ne, úkony z brány oznamovat“.

`notify` smí nést zúžení `initiated_only`: platí jen pro oznámení o zprávě zákazníkovi, kterou Bára zahájila sama (úkon s `effect = outward` a `initiator = assistant`, šablona nebo vlastní text). Je to parametr druhu, úkon ta pole už nese; nic nového v kontraktu.

Pravidlo převodu: dohoda `alone` se změní na `act` a `notify` `log` se zúžením `initiated_only` na téže oblasti a rozsahu, s větou „O zprávách o …, které zákazníkům píšu sama, mi nedávej vědět.“ Ve firmě, která má aspoň jednu platnou dohodu `alone`, dostane každá jiná platná dohoda o samostatnosti výslovné `notify` `alert` s týmž zúžením na svém rozsahu a oblasti. Zúžená dohoda se úkonů z brány netýká, takže se oznamují dál jako dnes. `notify` se vybírá stejně jako samostatnost: konkrétnější rozsah, užší oblast; u oblastí, které se kříží, vyhrává hlasitější.

| Případ | Dnes | Po převodu | Hodnocení |
|---|---|---|---|
| Firma `alone`, zpráva zahájená Bárou | bez oznámení | bez oznámení | zachováno |
| Firma `alone`, jeden zákazník `do_and_tell` | u něj oznámení | u něj výslovné `notify` `alert`: oznámení | zachováno; bez výslovné dohody by to byla regrese |
| Firma `alone`, jeden zákazník `ask` | karta s push | karta s push | zachováno; bez výslovné dohody by karta ztichla |
| Firma `alone` ve všem, užší oblast `do_and_tell` | v oblasti oznámení | v oblasti oznámení | zachováno |
| Firma `alone`, úkon z brány (podržení termínu, fakta faktury) | oznámení i přes `alone` | oznámení: zúžená dohoda se ho netýká | zachováno |
| Firma `alone`, schválený úkon se nepovedl | oznámení | oznámení po vyčerpání pokusů | beze změny |

### Úkon a rozhodnutí

Jedno místo (`Authorization`) dostane popis úkonu a vrátí rozhodnutí. Model se při tom nevolá.

Úkon (`Act`) deklaruje typ akce, šablona, časovač, karta nebo telefon:

| Pole | Význam |
|---|---|
| `effect` | `internal` (činnost Báry), `outward` (zákazník, účetní), `inward` (člen firmy) |
| `areas` | oblast typu úkonu a všechna témata obsahu; téma, které u vlastního textu určil model, je označené jako nedůvěryhodné |
| `people` | všichni dotčení: příjemce, zákazník místnosti, kontaktní osoba, za koho píše |
| `jobId`, `scopeCertain` | zakázka ze záznamu, o kterém úkon je; nikdy z ohniska tahu ani z textu |
| `initiator` | Bára, člen firmy, zákazník, systém |
| `consent` | kdo souhlasil (člen, dohoda) a k čemu: otisk obsahu, příjemce, částka, revize, podpis, nebo jednorázová výjimka pro jednu zprávu |
| `executor`, `at` | kdo provádí a kdy |

Rozhodnutí (`Decision`) nese tři věci najednou, ne jeden verdikt:

- `execution`: `allow`, `require_approval`, nebo `deny` (s příznakem, jestli zákaz řemeslník smí jednou pustit, nebo jestli se Bára má zeptat na rozsah);
- `inform`: `alert`, `quiet`, `log`;
- `reasons`: dohody a výchozí stavy, které rozhodly, s větou pro řemeslníka; příznak střetu.

Čas zprávy zákazníkovi rozhodnutí nenese, počítá ho odchozí fronta (oddíl „Čas odeslání zprávy zákazníkovi“). Po jeho uplynutí se rozhoduje znovu, nikdy se nepovoluje předem.

### Invarianty

1. Oprávnění se počítá nad skutečným účinkem úkonu (komu co odejde, čeho se týká), ne nad kontextem přemýšlení.
2. Když rozsah nejde bezpečně určit, Bára nezíská vyšší samostatnost. Může-li u některé možné zakázky platit nepřekročitelný zákaz, platí zákaz. U vlastní zprávy Báry vznikne jedna karta, která řekne zakázku, dohodu a že není jisté, jestli se jí zpráva týká; schválení je jednorázová výjimka jen proti dohodám, které karta řekla, a dohodu nezmění (zakladatel 30. 12. 2026). Zákaz, který mezitím přibyl, karta řekne a zeptá se znovu. Úkon, který potřebuje konkrétní záznam (změna termínu), tím schválený není. Může-li platit „zeptej se“, vznikne karta. Povolení užšího rozsahu se nepoužije.
3. Téma vlastního textu od modelu není důvěryhodné: drží ho každý zákaz a povolení o tom tématu samo nestačí. Text pustí, jen když ho drží samá „zeptej se“ a řemeslník u jejich střetu s tímhle povolením řekl „jednej sama“ (zakladatel 30. 12. 2026 k termínům, které Bára píše vlastními slovy, doslova: „Ano, ať píše sama (Recommended)“, #2470). Stejně platí volba „u tohoto zákazníka se příště neptat“ na kartě, která kvůli střetu vznikla. Přijaté riziko: „zeptej se“ o jiném tématu drží zprávu jen podle označení od modelu, takže zprávu o penězích označenou za termín „u peněz se ptej“ nezachytí; zákaz ano.
4. Souhlas platí jen pro otisk, ke kterému vznikl. Jiný obsah, příjemce, částka nebo revize chce nový souhlas.
5. Čekající rozhodnutí nikdy nezmizí.
6. Konkrétnější rozsah vyhrává, užší oblast má přednost před širší, oblasti, které se kříží, dávají přísnější výsledek a na témž rozsahu platí poslední slovo. To se nemění (ADR 0044), s jednou výjimkou: širší zákaz mlčky nezruší užší povolení, které řemeslník na témž rozsahu řekl dřív, a parťák se na střet zeptá (zakladatel 30. 12. 2026 doslova: „Ano, zeptat se (Recommended)“, #2548).
7. To, že tah zahájil člen, samo nic nepovoluje. Vypnutou činnost jednou provede jen pokyn, který jmenuje právě tu činnost („Připrav mi balík za listopad.“ ano; „Kolik jsem měl v listopadu nákladů?“ ne, i kdyby se balík hodil); dohoda zůstává. Výslovný pokyn jde cestou nástroje, která se na dohodu o činnosti neptá; jestli si činnost řemeslník objednal, posuzuje model (ADR 0041) a hlídá eval. Ostatní oprávnění a zákazy platí dál.
8. Nová funkce nesmí existující firmě sama rozšířit oprávnění Báry vůči vnějšímu světu: směrem ven začíná na „zeptej se“. Migrace doplní výchozí dohodu jen tam, kde žádná její verze nikdy neexistovala; co si člověk vědomě vypnul, neobnoví.
9. Zpráva zákazníkovi má jen dva časy: hned, nebo nejbližší začátek doby, kdy firma zákazníkům píše. Bára sama (Hlídač i karta, kterou vyřídila dohoda) odesílá jen v té době. Odpověď zákazníkovi, který napsal nebo volal, odejde hned. Co řemeslník výslovně pošle „hned“, odejde hned i v noci; noc 22–06 je nepřekročitelná jen pro Báru samu, pro výslovné „hned“ jsou nepřekročitelné zákaz kontaktu, „mluvím jen já“ a ostatní zákazy. Co čeká, se před odesláním rozhodne znovu a nikdy nezmizí beze slova.
10. Zdroj pravdy pro „vynucuje kód“ je registr druhů (`RuleKind::enforced()`); nový sloupec nevzniká. Žádná výpust nejmenuje druh dohody, ptá se `Authorization`.

### Volitelná a systémová činnost

Činnost (`OptionalActivity`) je věc, kterou Bára dělá sama od sebe a kterou řemeslník umí pojmenovat a chtít změnit. Registr činností nekopíruje registr nástrojů: jedna činnost může používat deset nástrojů. Činnost je modul v registru se jménem, oblastí, větou a výchozím stavem.

Činnost je volitelná (jde vypnout dohodou), když její vypnutí neztratí data, neporuší slib zákazníkovi ani lhůtu, bezpečnost, právo nebo smlouvu s námi. Jinak je systémová a dohoda ji nevypíná.

| Volitelné | Systémové |
|---|---|
| měsíční balík pro účetní, týdenní shrnutí, ranní porada, hlídání faktur po splatnosti, uvolnění nepotvrzeného termínu, Bářiny vlastní návrhy dohod (naučení i vyšší samostatnost) | večerní porada (záchytná síť), lhůty termínů a srážky, fronta odchozích zpráv, karanténa, výmazy a úklid souborů, předplatné a úsporný režim, registr a kurz, potvrzení přijetí v úsporném režimu |

Dohodu o činnosti čte jen ten, kdo činnost spouští sám od sebe, dřív než cokoli začne. `Authorization` ji neposuzuje: novější „posílej sama“ tak vypnutí nepřebije. Každá dimenze má svou roli:

- Aktivita rozhoduje, zda Bára sama zahájí činnost.
- Samostatnost rozhoduje, zda ji smí provést bez schválení.
- Komunikace rozhoduje, jak o ní informuje.

Zakladatel 30. 12. 2026 doslova: „Souhlasím také s vyjmutím activity z Authorization.“ a „Výslovná jednorázová žádost řemeslníka může obejít vypnutou aktivitu. Ostatní oprávnění a zákazy samozřejmě zůstávají.“ (#2538).

Seznam potvrdil zakladatel 30. a 31. 12. 2026 (#2540). Mimo něj zůstaly:

- **Připomínání nabídek** už řídí samostatnost v oblasti `quote_follow_ups` („Nabídky zákazníkům sama nepřipomínej.“); druhá dohoda o témž nevznikne.
- **Připomenutí karty po dvou hodinách** nic neposílá, zapíše jen značku, kterou nikdo nečte. Nevypíná se, smaže ho #2595.
- **Další zastávka** se odkládá: server ji posílá, ale mobil ji zatím neumí zobrazit (#328, #495). Volitelnou se stane s ním.

Každý plánovaný příkaz a každá pravidelná činnost je volitelná, nebo má v testu `ScheduledWorkTest` napsaný důvod, proč ne.

Nová firma dostane za každou volitelnou činnost výchozí dohodu „zapnuto“, viditelnou v Šuplíku.

### Složená karta

Jedna věta řemeslníka smí jednou kartou a jedním potvrzením uložit víc dohod. „Balíky účetní posílej sama a vůbec mě s tím neotravuj.“ vede ke kartě s výsledným chováním („Každý měsíc připravím podklady pro účetní.“ „Balík jí pošlu bez tvého potvrzení.“ „Ozvu se ti jen tehdy, když balík nepůjde odeslat, nedorazí nebo v něm bude něco chybět.“; znění zakladatele 31. 12. 2026) a po potvrzení se v jedné transakci uloží aktivita zapnuto, samostatnost `act` a komunikace `log`.

- Text karty skládá kód z vět jednotlivých částí a ukazuje celé výsledné chování. Zapisují se jen části, které něco mění: aktivita, kterou už zapíná výchozí dohoda, se znovu neukládá a karta u ní řekne „už platí“. Větu o chování dává modul činnosti; kde ji nemá, je to kanonická věta dohody.
- „Upravit“ umí jednu část odmítnout a zbytek potvrdit. Větou nebo hlasem se potvrzuje celá karta; chce-li řemeslník něco jinak, Bára místo ní navrhne novou.
- Části jsou samostatné verze dohod se společným původem (karta), takže každou jde později změnit nebo zrušit zvlášť.
- Chce-li některá část podpis zařízením, chce ho celá karta.
- Jedna i víc dohod jdou stejnou cestou: karta vlastní pravidla nemá, ukazuje výsledný stav, který spočítá společné vyhodnocení (`AgreementPreview`), a po každém výběru ho spočítá znovu (zakladatel 31. 12. 2026: „Schvaluji návrh (Recommended)“).
- Na pořadí dohod ve větě nezáleží. Co je řečené najednou, se pozná podle společného původu zápisu: přednost má užší oblast, jinak si dohody odporují. Části karty se navzájem neruší ani nenahrazují („ve všem se ptej, termíny dál sama“: platí obojí). Dvě části, které o tomtéž na témž rozsahu říkají opak, kartu nezaloží a Bára se doptá.
- Odporuje-li dohoda platné nebo jiné z téže karty a nejde říct, která je přesnější, dostane otázku přímo na kartě, na každou takovou dvojici jednu. Odpověď je „Jednej sama“, nebo „Ptej se dál“; může jinou otázku zrušit i přivést, proto se stav po ní počítá znovu. Potvrdit jde, až mají odpověď všechny. Otázek může být kolikkoli, od tří Bára nabídne projít je jednu po druhé.
- Otázku skládá server z údajů obou dohod, každý druh dodá svůj kousek věty. Zásada zakladatele: „Bára mluví jako lidská asistentka. Řemeslník nepotřebuje znát pojmy jako střet, přepočet nebo vyhodnocení pravidel.“
- Dohodu stejného druhu a tématu na témž rozsahu nová část nahradí a karta to u ní řekne.
- Když vybraná část sama nic neudělá („posílej sama“ bez „chystej“), karta to řekne před potvrzením i po odškrtnutí. Text upozornění skládá server.
- Souhlas nese otisk toho, co karta ukázala. Pod zámkem dohod se karta spočítá znovu; vyjde-li jinak, neuloží se nic a Bára to řekne. Jinak se uloží všechny vybrané části, nebo žádná.

Vypnout dohodu jde i odškrtnutím v Šuplíku: Bára se zeptá stejnou větou jako na kartě zrušení a dohodu ukončí. Žádná záporná dohoda se kvůli tomu nezapisuje, chybějící dohoda o činnosti znamená vypnuto.

### Kdy Bára vyruší i přes „neruš“

Zakladatel 31. 12. 2026 doslova: „Pokud Bára převzala odpovědnost za samostatné dokončení úkolu a nedokáže ho dokončit, upozorní řemeslníka i přes dohodu o tichém režimu. Upozornění přijde až po vyčerpání automatických pokusů o nápravu.“ Nahrazuje to dřívější „Ano, potichu“ u měsíčního balíku; balík se podle toho změní v #2538.

Odděluje se „má vědět“ od „má zabzučet“. Přes `quiet` a `log` zabzučí jen:

- bezpečnost účtu;
- nepovedený schválený úkon nebo úkol, který Bára převzala, až když Bára vyčerpala pokusy, které bezpečně zopakuje sama, nebo když hrozí lhůta (dočasný výpadek e-mailu nikoho nebudí; platí i pro činnost, která vznikla sama a kterou řemeslník ztišil);
- zákazník čeká a lhůta vyprší dřív, než by se řemeslník jinak dozvěděl;
- poslední den lhůty ze smlouvy s námi.

Ostatní provozní věci jsou vidět v aplikaci potichu.

### Čas odeslání zprávy zákazníkovi

Model „Tlačítko říká čas“. Nepřidává žádnou abstrakci: okna zůstávají moduly `MessageWindows` a výpočet v `QuietHours`. Upřesnění (#2549): čas nenese rozhodnutí (`Decision` pole `notBefore` nemá), počítá ho jediné místo odchozích zpráv `SendTime` z toho, kdo zprávu začal a kdo ji pustil (`Consent`), a uloží ho ke zprávě (`held_until`).

| Kdo souhlasil | Čekání |
|---|---|
| zákazník začal (odpověď) | žádné |
| člen, výslovné „hned“ (i u zprávy, kterou zahájila Bára sama) | žádné |
| člen, odklad | začátek doby zpráv |
| dohoda, nebo nikdo (Bára sama) | začátek doby zpráv; v době zpráv žádné |

- Řemeslník vidí čas na tlačítku. Přes den je první „Poslat hned“; mimo dobu zpráv je vedle něj odklad s dnem a hodinou („Poslat zítra v 8:00“, „Poslat v pondělí v 8:00“). V noci 22–06 je první odklad („Poslat ráno v 8:00“) a „Poslat hned“ je druhá, výslovná volba, která opravdu odešle.
- Souhlas čas vždy nese (`send_at`: `now`, nebo okamžik z tlačítka). Odklad, který by v tom čase neodešel (změnila se doba zpráv), server odmítne celý: neproběhne ani úkon. Souhlas bez času neprojde, když je na výběr. „Jo, pošli“ větou i hlasem je první tlačítko, „pošli to hned“ je hned; vybírá model z nabídnutých odpovědí (#2550).
- Výslovné „hned“ vzniká jen z odpovědi člena na kartě. Dohoda čas nevolí, její zpráva mimo dobu zpráv čeká vždy.
- Když by zpráva na začátku doby zpráv už neplatila, odklad se nenabídne a karta řekne proč (Č17). Když Bára psát smí, ale řemeslník řekl „nikdy“, karta řekne tu dohodu.
- Odklad míří vždy na začátek doby zpráv a tlačítko ten den a hodinu říká; v pátek večer je to pondělí.
- Karta s úkonem a zprávou (faktura, termín) nese stejnou volbu; úkon proběhne hned, čeká jen zpráva.
- Kartu, jejíž zpráva by podle doby zpráv neodešla nikdy (řemeslník ji vypnul), nebo až po čase, o kterém mluví (zrušení středečních 7:00 by přišlo v 8:00), nebo po lhůtě na potvrzení nabídnutého času (pondělí nabídnuté v pátek večer má lhůtu v neděli 18:00), dohoda nevyřídí: nic neproběhne a karta čeká na řemeslníka (#2549).
- Doba zpráv je o psaní zákazníkům; e-mail účetní na ni nečeká.
- Po uplynutí času se rozhoduje znovu. Když zpráva neodejde, Bára řekne proč. Když zákazník mezitím napsal, odložená zpráva neodejde sama a Bára se zeptá „Poslat ji i tak?“.
- Čas je čas firmy; svátek doba zpráv vynechává.

Noční zeď je produktové rozhodnutí o slušnosti vůči zákazníkovi, ne doložená zákonná povinnost.

### Věta, kterou Bára nezatřídí

Uloží se jako volná dohoda a karta i Šuplík to řeknou: „Budu se tím řídit, ale zatím to nedokážu zaručit.“ V pilotu tak skončí i „o víkendech mi nepiš“, protože okno pro push s rozsahem člen přijde až po pilotu.

### Co do `Authorization` nepatří

Tarif a kanál, pevné hranice a vůle zákazníka (výpust je ověří dřív), třídy rizika (`RiskPolicy` zůstává a povolení si bere z `Authorization`), limity a stropy, plánování a fronta, opakování pokusů, životní cyklus karet, doručení a souhrn push, kontrola tvrzení, texty pro uživatele a zápis dohod.

## Etapy

| Etapa | Tiket | Co |
|---|---|---|
| 1 | #2536 | charakterizační testy dnešního rozhodování, bez produkční změny |
| 2 | #2537, čas odeslání #2549 | `Act`, `Decision` a `Authorization` nad existujícími druhy; dvě úrovně samostatnosti a druh `notify` pro oznámení po úkonu; nejistý rozsah; `autonomy` na zakázce; okna a schválená zpráva |
| 3 | #2538 | balík pro účetní celý: druh `activity`, registr činností, výchozí dohoda, složená karta, komunikace, úsporný režim (přepracování #2503) |
| 4 | #2539 | komunikace všude: jedna výpust směrem k řemeslníkovi, push čte `inform` |
| 5 | #2540 až #2543 | samostatné změny: ostatní volitelné činnosti; okno pro push (po pilotu); telefon; smazání starých cest |

## Considered Options

- **Čas odeslání: „Kdo ťukl, ten poslal“** (schválené odejde hned kdykoli, odklad jen na výslovnou volbu). Zamítnuto: noční zpráva omylem. **„V noci je zavřeno“** (22–06 neodejde nic, co nezačal zákazník). Zamítnuto: naléhavá zpráva („ráno nepřijedu“) by nešla poslat.

- **Jeden druh „nikdy mi neoznamuj“ jako zrcadlo `never_initiate`.** Zamítnuto: zákaz oznámení by zastavil i kartu, bez které se úkon neprovede, a neřeší „vůbec to nedělej“.
- **Tři úrovně samostatnosti (`alone` zůstane).** Zamítnuto zakladatelem: míchá samostatnost s komunikací a argument „dvě dohody jsou dvě karty“ je omezení implementace, které řeší složená karta.
- **Sloupec `enforced` v datech.** Zamítnuto: zdvojuje registr druhů, který už hlídá test schématu.
- **Sloučit #2503 a přepsat později.** Zamítnuto zakladatelem: nabídka přes myšlení modelu by se v etapě 3 mazala.
- **Okno pro push v pilotu.** Odloženo: s jedním uživatelem ve firmě většinu problému řeší `quiet` a `log`.

## Consequences

- Dohoda směrem k řemeslníkovi platí i v úsporném režimu, protože ji čte kód.
- Přibudou dva vynucené druhy a `EXCLUDE` nad `rule_versions` se o ně rozšíří.
- `propose_rule` přijme víc dohod najednou; karta dohody má složenou podobu.
- Úroveň `alone` zmizí z kódu, z výběru na kartě i z vět; existující dohody se převedou.
- Kteří členové smějí dohodu dát a komu chodí upozornění, řeší epik #2505 po pilotu; kontrakt s tím počítá (oprávnění při zápisu, `notify` na rozsahu člena).
- `Authorization` nesmí narůst v monolit: druhy dohod zůstávají moduly v registru, rozhodování se podle druhu nevětví a nic z oddílu „Co do `Authorization` nepatří“ se do něj nepřidává.
- Riziko: model zařadí zákaz jako volnou dohodu. Obrana je poctivý popisek na kartě a evaly klasifikace, ne další pole od téhož modelu.
