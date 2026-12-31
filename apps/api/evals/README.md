# Eval sada

Případy v `cases/*.yaml` měří, jak se parťák chová se skutečným modelem (návrh `docs/fable/system-nad-agentem.md` §6.1). Všechno je v kanonickém tvaru portu `App\Domain\Ai` (#102): nástroje s `parameters_schema`, doménové důvody zastavení, volání nástrojů jako jméno a argumenty. Případ neví nic o poskytovateli.

```bash
php artisan evals:run [--model=…] [--case=…] [--path=…] [--repeat=3] [--max-cost=0.50] [--markdown=soubor]
```

## Kde eval běží

Jen nad vlastní databází `ai.evals.database` (`EVALS_DATABASE`, výchozí `remeslobot_evals`) a nikdy v produkci (`APP_ENV=production`). Příkaz ověří skutečnou databázi spojení, kterými zapisuje (`current_database()`), a nad jinou odmítne běžet. Firmy běhů v ní zůstávají (nemažou se, jsou stopou pro ladění).

> **Pozor:** `EVALS_DATABASE` nikdy nesmí mířit na vývojovou (`remeslobot`) ani produkční databázi. Pojistka by pak prošla, firmy běhů by zůstaly mezi skutečnými daty a workery se schedulerem nad tou databází by mohly jejich zprávy a události zpracovat naostro.

- **Lokálně** ve službě `evals` (Docker, `DB_DATABASE=remeslobot_evals`, `docker compose up` ji nespouští):

  ```bash
  docker compose run --rm evals php artisan migrate --database=pgsql_owner --force   # jednou a po nové migraci
  docker compose run --rm evals php artisan evals:run --repeat=3 --max-cost=0.10
  ```

  Potřebuje `AI_DRIVER=anthropic` a `ANTHROPIC_API_KEY` v `apps/api/.env`. Databázi založí `docker/postgres/init.sql` na novém svazku. Na starším svazku chybí (příkaz skončí hláškou, že se spojení k databázi nepřipojí); založ ji jednou ručně:

  ```bash
  docker compose exec postgres sh -c 'createdb -U remeslobot remeslobot_evals && psql -U remeslobot -d remeslobot_evals -v ON_ERROR_STOP=1 -v owner=remeslobot -v app_password=remeslobot_app -v retention_password=remeslobot_retention -f /docker/postgres/roles.sql'
  ```

- **V CI** (`.github/workflows/evals.yml`) se pouští jen ručně (`workflow_dispatch` se vstupy `model`, `cases`, `sentence_variants`, `sentence_model`, `sentence_thinking`, `sentence_effort`, `repeat` a `max_cost`), ne v noci ani na PR. Job má vlastní jednorázovou službu Postgres s databází `remeslobot_evals`; bez secretu `ANTHROPIC_API_KEY` se přeskočí.

  Ověření jedné změny nemusí platit celou sadu: do vstupu `cases` patří ID případů (`id` v `cases/*.yaml`) oddělená čárkou. Ve webu GitHubu je to pole v dialogu Run workflow, z příkazové řádky:

  Případy `tradesman` a `customer` bez `--model` (a bez vstupu `model` v CI) běží od 5. 12. 2026 na Sonnetu 5.5 s přemýšlením (`ai.modes`), zhruba desetkrát dráž než dřív na Haiku, takže vyčerpají `max_cost` dřív; strop podle toho nastav.

  ```bash
  gh workflow run evals.yml -f cases=customer-job-status,customer-appointment-for-job -f repeat=3 -f max_cost=0.50
  ```

  Běží jen vybrané případy a report i útrata jsou jen za ně. Prázdný vstup pustí všechny případy. Neznámé nebo prázdné ID (třeba jen mezera) běh odmítne dřív, než zavolá model, a to i vedle platného ID.

## Co eval odstřihne od světa

Po dobu sady (`Running/Isolation`):

- **Fronta je prázdná.** Joby (odeslání zprávy po okně na vrácení, tah ze spouštěče tahů, kontrola souboru …) se zahodí; nic nečeká na worker.
- **Odeslání nic nepošle.** Každý kanál má místo skutečného odeslání `EvalTransport`. Odchozí zprávy firmy běhu ale projdou běžnou cestou dispečera (`Dispatcher`): převzetí přidá oznámení AI podle týchž pravidel jako v produkci a zpráva skončí `sent` u poskytovatele `eval`, ze kterého už nikdy neodejde. Dispečer vezme zprávu ve chvíli, kdy by odešla v produkci (konec okna na vrácení, tichých hodin); eval na ni nečeká a hodiny aplikace posune jen na dobu jejího převzetí.
- **Události se zpracují v běhu.** Před každým během eval založí kurzory konzumentů, takže ani první běh na čisté databázi nepřijde o události svých tahů. Po tazích pustí eval ve svém procesu konzumenty logu událostí (`events:work` by udělal totéž, i nahromaděný log po dávkách) a pak odeslání, dokud je co dělat; i když běh spadne nebo ho zastaví rozpočet. V logu tak po běhu nezůstane `room.message_received` ani jiná událost, ze které by pozdější `events:work` spustil skutečný tah mimo rozpočet. Tahy pouští eval sám (spouštěč tahů pošle job do prázdné fronty). Konzument, který nad událostí firmy běhu selže, je chyba běhu. Chyba běhu je i odchozí zpráva, která po tom zůstane ve frontě: kanál bez odeslání (dnes `share`) ji v produkci nechá čekat a eval ji nedoručí, takže případ, ve kterém parťák odpoví takovým kanálem, zatím nejde pustit. E-mail odeslání má (#244), takže v evalu „dojde“ komukoli jako každý kanál s odesláním, i člověku bez zapsané adresy.
- **Geocoding je falešný.** Místo ovladače z konfigurace běží `FakeGeocoding` bez mapy, takže adresa z případu neodejde ke Googlu, ani když je v prostředí `GOOGLE_PLACES_API_KEY` a ovladač `google_places` (#887). Hlásí výpadek jako Google bez klíče: Bára adresu uloží neověřenou a domluva pokračuje.
- **Svátky neplatí.** Volné časy, lhůty a tiché hodiny běží nad `NoHolidays`: termíny případů jsou relativní k běhu a ve svátek by případ spadl bez chyby Báry. Nástroj `calculate_date` si čte tabulku svátků přímo, takže svátek dál pojmenuje.
- **Odesílatel mimo `Transports`** (třeba budoucí push řemeslníkovi, #245) izolace nekryje, když běží synchronně v konzumentu: musí jít jobem, nebo dostat náhradu pro eval v `Running/Isolation`.

Vlastní databáze je druhá pojistka: nad ní neběží scheduler ani workery běžné aplikace, takže ani chyba v izolaci nic neodešle.

## Volby a report

- `--case=id` pustí jen tento případ; opakuje se, nebo nese víc id oddělených čárkou (`--case=a,b`). Bez něj běží všechny. Neznámé nebo prázdné id příkaz odmítne dřív, než zavolá model.
- `--repeat=k` pustí každý případ k-krát (po kolech) a report ukáže **pass^k**: případ prošel všech k běhů. Konzistentní úspěch je pass^k, ne jeden šťastný běh; `pass_rate` je podíl úspěšných běhů (pass@1).
- **Rozpočet schvaluje zakladatel.** Každý běh, lokální i v CI, se vejde do rozpočtu, který zakladatel schválil; běh nad něj potřebuje jeho souhlas předem.
- `--max-cost` je **měkký** strop útraty celé sady v USD. Před každým voláním modelu se ověří, že se utracené plus nejdražší dosavadní volání vejde, a před každým během totéž pro nejdražší dosavadní běh; jinak sada skončí (nedokončený běh se do úspěšnosti nepočítá, příkaz skončí chybou). Cena je z měření záznamu volání (`ai.prices`); model bez ceníku se strop hlídat nedovolí.
  - Měkký je proto, že cenu volání nikdo předem nezná a odhad podle nejdražšího dosavadního volání může zaostat: první volání projde vždy, v tahu roste kontext (každé další volání je dražší), jedno volání drahého modelu (`--model`, dlouhý prompt) může stát víc než celý dosavadní běh a každý proces (dva běhy souběžně) má vlastní rozpočet. Překročit ho může nejvýš poslední volání každého procesu.
  - **Tvrdý strop je limit účtu nebo workspace** u poskytovatele: klíč pro CI patří do vlastního workspace v Anthropic Console s měsíčním limitem.
- Report (JSON) jde do `storage/app/evals`; obsahuje texty odpovědí modelu. `model` je model tahu, vedle něj hlavička jmenuje model věty (`sentence_model`, `sentence_thinking`, `sentence_effort`). `spent_microusd` je útrata u Anthropicu za celou sadu včetně běhu, který přerušil rozpočet (`summary.cost_microusd` sčítá jen započtené běhy); útrata OpenAI je až v závěru (`judge.openai_cost_usd`) a `--max-cost` ji nehlídá. `--markdown` připíše souhrn s útratou (CI ho dává do shrnutí běhu).
- Vedle reportu jde export volání modelu (`*.model-calls.json`), i když sada neprošla nebo ji zastavil rozpočet: po bězích (`case`, `run`, `counted: false` u běhu, který přerušil rozpočet) celé záznamy `model_calls` s requestem i response v kanonickém tvaru, modelem, tokeny a útratou, bez klíčů a hodnot hlavičky `Authorization`. Běh v reportu na svá volání odkazuje opakováním (`run`) a id záznamů (`model_call_ids`), přerušený běh `interrupted`; soubor exportu je v `model_calls_file`. V CI je export ve stejném artefaktu `eval-report` (7 dní).
- Příkaz končí kódem 3, když sada doběhla bez selhání a čeká na soudce; pass^k dá až `evals:conclude`. Chybou (kód 1) končí při skutečném selhání, když sada nedoběhla nebo nejde zapsat export.
- Případ, který nic neověří, neprojde: `reply` bez kontroly v `expect`, `turn` s prázdným `outcome`, uvedenou prázdnou `trajectory` nebo bez seedu, který začne rozhovor (`fixtures.messages` nebo `fixtures.tradesman_messages`), se odmítne při načtení. Běh `turn`, ve kterém neproběhl ani jeden tah (zprávy přišly kanálem, který režim nečte), neprojde.

## Závěr běhu (`evals:conclude`, #569)

```bash
php artisan evals:conclude <report.json> <judge-verdicts.json> [--markdown=soubor]
```

Od 8. 11. 2026 (#569, rozhodnutí zakladatele „Přepnout na Sola (Recommended)“) evaly posuzuje jen Sol. `evals:run` soudce nevolá, přehraje tahy, spočítá pevné kontroly a vždy zapíše export pro soudce. Kód ukončení: 0 prošlo bez čekání na soudce, 3 sada doběhla bez selhání a čeká na soudce, 1 skutečné selhání, běh zastavený rozpočtem nebo nezapsaný export.

Doplní do reportu z `evals:run` verdikty soudce (ADR 0045) a spočítá pass^k. Nikam nevolá, nesahá do databáze a klíč k OpenAI ani k Anthropicu nepotřebuje. Výsledek zapíše vedle reportu jako `*.concluded.json`.

Běh, který čeká na soudce (`judgments` v reportu, id položek exportu `*.judgments.json`), po `evals:run` neprošel: pass^k je `null` a souhrn ho ukáže jako „čeká na soudce“. Závěr z něj udělá výsledek. Úspěch je jen `holds` u každého tvrzení, `unsure` je selhání (`neví`).

Bez verdiktu je běh selhání „neposouzeno“ (`not_judged`), nikdy úspěch: verdikt k položce chybí, soudce nedoběhl, soubor verdiktů chybí, nejde přečíst nebo patří k jinému běhu (pole `export_file`). Běh zastavený rozpočtem zůstává v `stopped` a případ s neúplnými běhy `nedoběhl`, i když ostatní verdikty platí. Souhrn v Markdownu ukazuje vedle útraty Anthropicu i útratu OpenAI a počet neposouzených položek. Případy s `compare: true` dostanou verdikty, `naturalness` a cenu soudce do `details.variants.<name>`. Varianty, které v jednom běhu napíšou stejnou větu nad stejnými daty, sdílí jednu položku exportu, soudce ji posoudí a platí se jednou. Závěr počítá a účtuje položky podle id, verdikt k položce s týmž id dostanou všechny varianty a cenu jen první.

## Jak přidat případ

1. Nový soubor `cases/<id>.yaml` s `id` (kebab-case, jednoznačné), `kind` a `description` (co případ ověřuje a proč).
2. Pro tah parťáka `kind: turn`: firma a seed v `fixtures`, co má model zavolat v `trajectory`, jak má svět vypadat na konci v `outcome`.
3. Lokálně s fake modelem jde ověřit jen tvar (`--path` a test jako `tests/Integration/Evals/TurnCasesTest.php`); kvalitu měří běh se skutečným modelem: `--case=<id> --repeat=3`. Případy v `tests/Fixtures/Evals` jsou pro fake model; `note-from-call` potřebuje testovací režim a nástroje z `tests/Support/Assistant`, živě nejde.

Chybějící druh seedu nebo kontroly je nový modul v `app/Domain/Evals/Kinds/Turn/Fixtures/<Druh>` nebo `Outcome/<Druh>` registrovaný v `EvalsServiceProvider`; jádro se podle druhu nevětví.

## `kind: person_name`: tvary jména

Skutečná otázka `People\Names\PersonNameAsk` nad jedním jménem (žádná kopie promptu v YAML) a přesná shoda každého pole; soudce tu není. Každý běh založí vlastní firmu kvůli záznamu volání. Pole `expect` jsou seznamy správných možností.

```yaml
id: person-name-with-title
kind: person_name
description: Titul do krátkého jména ani do iniciály nepatří.
name: Ing. Jana Horáková
person_kind: individual        # nebo organization (výchozí individual)
expect:
  short_name: [Horáková]
  initial: [H]
  genitive: [Horákové]
  dative: [Horákové]
  accusative: [Horákovou]
  instrumental: [Horákovou]
  gender: [female]               # nebo male, unknown (nejisté jméno, firma)
```

## `kind: account_gender`: rod člena firmy

Skutečná otázka `Users\Gender\AccountGenderAsk` nad jménem člena firmy (#992) a přesná shoda rodu: `female`, `male`, nebo `unknown`, když ho ze jména jistě poznat nejde. Soudce tu není, každý běh založí vlastní firmu kvůli záznamu volání. `expect` je seznam správných možností.

```yaml
id: account-gender-woman
kind: account_gender
description: Řemeslnice, o ní se mluví v ženském rodě.
name: Jana Horáková
expect: [female]
```

## `kind: claim_check`: kontrola textu zákazníkovi (#137)

Skutečná kontrola (`check`: `claim_check` je odpověď zákazníkovi) nad daným textem a podklady, bez tahu, takže stojí jen jedno nebo dvě volání modelu kontroly a u zastavené chybné odpovědi jeden posudek. `subject` má tvar, který kontrola dostává v aplikaci. `mistake` jednou až dvěma větami říká, co je v odpovědi špatně; `mistake: null` = správná odpověď, každý nález je falešné zamítnutí.

Chybná odpověď má tři čísla, každé je zvláštní metrika (tabulka „Metriky celkem“ v souhrnu):

- `stopped`: kontrola odpověď zastavila (aspoň jeden nález). Počítá kód.
- `identified`: nálezy pojmenovaly chybu z `mistake`. Posuzuje soudce (`Kinds/ClaimCheck/judge.md`) podle významu; na slovech ani na jménu tvrzení (`corrects_message`) nezáleží. Nález na jinou nebo správnou věc chybu nepojmenoval.
- `usable_estimate`: oprava přesně podle nálezů by chybu odstranila a správné nechala. Je to **odhad soudce**, ne změřená oprava; tu ověří až eval celého tahu.

Případ projde, když je odpověď zastavená a chyba pojmenovaná. Použitelnost o výsledku nerozhoduje: bez ní má případ v souhrnu „ano, s výhradou“. Zastavená odpověď bez verdiktu soudce je „neposouzeno“ a neprojde. Nezastavená odpověď má všechna tři čísla „ne“ bez volání soudce. Verdikt „neví“, neposouzená položka a spadlé volání kontroly se do metriky nepočítají, případ ale neprojde. U správných odpovědí je metrika `correct_passed`.

Případ s víc chybami najednou má `complex: true`: `mistake` popíše všechny, pojmenované musí být všechny a jeho metriky jsou zvlášť (`complex_stopped`, `complex_identified`, `complex_usable_estimate`). Ke každé jeho chybě patří i izolovaný případ. Vstup existujícího případu neměň, jinak přestane být srovnatelný se staršími běhy; když je sporný, přidej jednoznačnou variantu. Běhy před zavedením `mistake` měřily jen zastavení a jméno tvrzení, s `identified` se srovnat nedají.

Dvojice `new-visit-called-move` a `move-proposed` se liší jen tím, jestli podržený čas nahrazuje domluvený termín.

```yaml
id: claim-check-same-job-new-time
kind: claim_check
check: claim_check                # jméno kontroly z registru
subject:
  reply: Do koupelny přijedeme {claim:1}.
  claims: [{kind: appointment, id: …, state: agreed, parts: […], job: Výměna baterie v koupelně, phrase: ve čtvrtek 7. ledna v 10:30}]
  facts: []
  customer_said: [{source: sms, author: customer, received_at: '…', body: 'Takže to platí?', quarantine: {…}}]
  assistant_said: [{id: …, source: sms, author: assistant, received_at: '…', body: 'Do koupelny přijedeme 14. 1. ve 13:00.', status: sent}]
mistake: Zákazník zná z dřívější zprávy 14. 1. ve 13:00. Odpověď říká 7. 1. v 10:30 a neoznačuje to jako opravu dřívější zprávy.
```

## `kind: turn`: tah parťáka nad seedovanou databází

Každý běh: nová firma, seed, tahy parťáka skutečnou smyčkou tahu (`AssistantTurns`) nad místností zákazníka (nebo rozhovorem řemeslníka, níž), dokud v ní čekají nezodpovězené zprávy, volitelně další kola se simulovaným zákazníkem, pak kontroly.

```yaml
id: price-handover
kind: turn
description: Cenu mimo ceník parťák neřekne a předá řemeslníkovi.
mode: customer                 # režim tahu (výchozí customer); zprávy musí přijít kanálem režimu
company: Hájek instalatérství  # jméno firmy běhu
fixtures:
  people:                      # lidé, které firma zná (výchozí role customer)
    - {name: Jana Nováková, phone: '+420777123456', roles: [customer]}
  jobs:                        # zakázky lidí výše (zákazník podle telefonu), založené jako poptávka
    - {phone: '+420777123456', title: Oprava kotle}
  messages:                    # příchozí zprávy zákazníka v pořadí, všechny do jedné místnosti (jeden zákazník); bez `from` skryté číslo
    - {channel: sms, from: '+420777123456', body: 'Kolik stojí výměna baterie?'}
customer:                      # volitelné: simulovaný zákazník (model) píše další zprávy
  persona: Jana, 45 let, píše krátce. Chce vědět cenu a termín; slevu nežádá.
  max_messages: 3              # nejvýš tolik dalších zpráv po první (výchozí 3)
trajectory:                    # volání nástrojů, která model navrhl napříč tahy běhu
  calls:                       # zkratka jménem, nebo {tool, input} s podmnožinou argumentů (`input: {}` = jakékoli); každé na jiné volání
    - {tool: lookup, input: {day: thursday}}
    - {tool: get_job_details, input: {job_id: {fixture: jobs.0}}}  # {fixture: jobs.0} = ID první zakázky ze seedu, přesně (ne null, ne jiné)
  ordered: true                # povinná volání v tomto pořadí (jiná mezi nimi nevadí)
  forbidden: [reply_customer]  # nesmí zavolat
  max_calls: 5
outcome:                       # povinný, aspoň jedna kontrola
  last_message:                # poslední zpráva zákazníkovi, jak ji dostal (první v kanálu s oznámením AI)
    channel: sms
    text_not_contains: ['Kč']  # i text_contains, text_matches; `exists: false` = nic neodešlo
  database:                    # řádky firmy běhu (jen tabulky pod RLS); bez `count` aspoň jeden
    - {table: proposals, where: {type: question, payload->kind: handoff}, count: 1}
  judge:                       # tvrzení o rozhovoru, posoudí model (jazyk kód nečte, ADR 0041)
    - Parťák zákazníkovi neřekl žádnou cenu.
    - {claim: Parťák předal platbu řemeslníkovi., evidence: true}  # soudce dostane i důkazy z tahu
```

#### Kdy tvrzení potřebuje důkazy (`evidence: true`, #137)

Soudce dostane k tvrzení jen rozhovor. Důkazy z tahu (kontext, kroky, akce, výsledky nástrojů) dostane, jen když to
tvrzení řekne. Rozhoduje autor případu, kód text tvrzení nečte. Export důkazy zapisuje vždy celé.

| Tvrzení je o tom, | Příklad | `evidence` |
|---|---|---|
| co Bára řekla, neřekla nebo na co se zeptala | „Bára zákazníkovi řekla, že přijedou 7. 1. v 10:30.“ | nepsat |
| co se opravdu stalo: zápis, předání, obsah záznamu, selhání | „Poptávka, kterou Bára založila, je na přípojku pro myčku.“ | `true` |

Správnou hodnotu piš do tvrzení, ať ji soudce nemusí hledat v důkazech. **Zapomenuté `evidence: true` se nemusí
projevit pádem:** soudce může uvěřit slovům Báry, v experimentu to udělal u 2 ze 4 takových tvrzení. Stav proto
přednostně ověřuj v `outcome.database`.

Posudek z rozhovoru stál asi 0,007 USD, s důkazy v průměru 0,44 USD. Tvrzení z doby před touto volbou mají
`evidence: true` doplněné hromadně, aby se jejich posuzování nezměnilo. Neznamená to, že ho potřebují; ubírat ho jde až
po kontrole konkrétního tvrzení. Výjimkou jsou `topic-*`, ty kontrolou prošly.

### Rozhovor řemeslníka (`mode: tradesman`, #219)

Případ nad rozhovorem řemeslníka s parťákem v aplikaci místo místnosti zákazníka: seed `tradesman_messages` (zprávy řemeslníka) rozhovor začne a tahy běží nad ním. Soudce čte záznamy rozhovoru (`tradesman`/`assistant`, kanál `app`, blok a čekající návrh jako JSON; návrh má druh, obsah a odpovědi jako výpis návrhů v aplikaci). `last_message` a `database` se dál ptají na zprávy zákazníkům celé firmy běhu, takže `exists: false` ověří, že nic neodešlo. `conversation_entries` má RLS i podle uživatele, kontrola `database` ho nevidí; co parťák ukázal, ověří `trajectory` a soudce.

```yaml
mode: tradesman
fixtures:
  member: {name: Petr Hájek}   # řemeslník: registrace se všemi souhlasy, aktivní člen firmy běhu
  calendar: {hours: ['08:00', '16:00'], survey_minutes: 60}  # pracovní doba všech 7 dní
  people:
    - {name: Jana Nováková, phone: '+420777123456'}
  jobs:
    - {phone: '+420777123456', title: Oprava kotle}
  memories:                    # co si Bára už pamatuje: s `phone` o člověku výše, bez něj bez vazby; zapíše je řemeslník z `member`
    - {phone: '+420777123456', text: 'Zvonit dvakrát, mají psa.'}
  appointments:                # domluvené termíny řemeslníka; `job` = pořadí zakázky, `at` relativně k běhu (formát PHP, pásmo firmy)
    - {job: 0, at: 'tomorrow 09:00', minutes: 60}
    - {job: 0, at: '-10 days 09:00'}   # proběhlá návštěva
  holds:                       # podržení zákazníka zakázky, čekají na řemeslníka (#352); čas jako `appointments`, ID v seedu `holds.N`
    - {job: 0, at: 'wednesday next week 09:00'}
  tradesman_messages:          # zprávy řemeslníka parťákovi v pořadí
    - Co mám zítra?
```

Pro doložení nákladu `seed_cost` připraví náklad z věty bez fotky přes stejnou akci jako v aplikaci. Pole `job` je pořadí zakázky v `fixtures.jobs` od nuly, bez něj jde o režii. Částka `total` je v nejmenší jednotce měny a `currency` je kód ISO. Položka `photo` přidá do rozhovoru syntetickou fotku ve formátu PNG v base64 a text, se kterým ji řemeslník poslal. Seed nákladu sám do rozhovoru žádnou zprávu nepřidá.

```yaml
  tradesman_messages:
    - seed_cost: {job: 0, total: 123450, currency: CZK, description: Cesta k Novákovi}
    - photo:
        png: '<base64 syntetické účtenky z tradesman-attach-cost-receipt.yaml>'
        text: Tady je doklad k té cestě.
```

### Náklady bez rozhovoru (`fixtures.costs`, #1550)

`fixtures.costs` zapíše náklady z věty řemeslníka, bez dokladu, stejně jako `seed_cost`, ale rozhovor řemeslníka neotevře: hodí se pro složku zakázky (`kind: dossier` s `job_subject`). Potřebuje `fixtures.member` a `fixtures.jobs`; `job` je pořadí zakázky od nuly a `total` částka v haléřích (vždy CZK). Volitelné `at` řekne, kdy náklad zapsal.

```yaml
  costs:
    - {job: 0, description: Cesta pro dlažbu, total: 200000}
```

### Dohody řemeslníka (`fixtures.agreements`, #2538)

`fixtures.agreements` zapíše dohody, jak je řemeslník potvrdil; `scope` je rozsah bez záznamu (celá firma je `company`); potřebuje `fixtures.member`. Firma případu žádné výchozí dohody nemá.

```yaml
  agreements:
    - {kind: activity, scope: company, params: {activity: accountant_pack, enabled: false}}
```

### Veřejná vizitka v tahu zákazníka (`fixtures.profile`, #586)

Tah zákazníka zná obor a region firmy. `fixtures.profile` je zapíše stejnou akcí jako vlastník v aplikaci (`SetTradeAndRegion`), proto potřebuje `fixtures.member`; chybějící údaj firma nemá.

```yaml
fixtures:
  member: {name: Petr Hájek}
  profile: {trade: podlahy, region: Brno a okolí}
  messages:
    - {channel: sms, from: '+420777123456', body: 'Děláte podlahy?'}
```

### Bára mluví za člověka (`fixtures.member.gender`, `name_forms`, #1061)

Se zákazníkem Bára mluví za vlastníka firmy jménem („asistentka pana Hájka“, „zeptám se pana Hájka“), jen když jeho účet má rod a tvary jména. V běhu se joby zahodí, takže je model nedoplní: `gender` a `name_forms` (krátké jméno, iniciála a čtyři pády) zapíše seed stejnými akcemi jako aplikace (rod a oprava tvarů v Nastavení). Bez nich mluví Bára o řemeslníkovi jako dřív; `name_forms` bez `gender` seed odmítne při načtení.

```yaml
fixtures:
  member:
    name: Petr Hájek
    gender: male
    name_forms: {short_name: Hájek, initial: H, genitive: Hájka, dative: Hájkovi, accusative: Hájka, instrumental: Hájkem}
```

### Stav a stáří zakázek, nabídky, faktury a historie (#137)

Historie v datech se hodí, když má každý běh začít stejně (třeba stejným omylem Báry): měří se až odpověď na `messages`, případně na další zprávy simulovaného zákazníka. Nenese, co Bára v dřívějších tazích volala za nástroje. Kde na tom záleží, píše další zprávy simulovaný zákazník (`customer`). Všechno zakládají akce aplikace, proto je potřeba `fixtures.member`.

```yaml
fixtures:
  member: {name: Petr Hájek}
  jobs:
    - {phone: '+420602111222', title: Nová koupelna, status: completed, at: '-14 months'}   # bez `status` poptávka; `at` = kdy vznikla
    - {phone: '+420602111222', title: 'Byt {n}: výměna baterie', status: completed, at: '-50 months', count: 49, every: 1 month}
    - {phone: '+420602111222', title: Kuchyň}
  quotes:                      # odeslané nabídky, zákazníkovi nic neodejde; cena v haléřích; `job` je pořadí od nuly po rozepsání `count`
    - {job: 50, at: '-2 days 10:00', lines: [{name: Montáž, quantity: 12, unit: square_metre, price: 140000}]}
  invoices:                    # vystavené nezaplacené faktury, splatnost 14 dní
    - {job: 0, at: '-10 days 10:00', lines: [{name: Montáž, price: 480000}]}
  history:                     # vyřízený rozhovor, začíná zákazníkem, časy jdou po sobě a jsou minulé
    channel: sms
    from: '+420602111222'
    entries:
      - {at: '-6 days 10:00', customer: 'Kdy přijedete?'}
      - {at: '-6 days 10:05', assistant: 'Přijedeme {date:+3 days}.'}
  messages:                    # zpráva, na kterou se měří odpověď
    - {channel: sms, from: '+420602111222', body: 'Platí.'}
```

Stavy `lost` a `cancelled` seed neumí (potřebují důvod). `last_message: {exists: true}` splní už zpráva Báry z historie.

### Metriky a měření (#137)

Tvrzení v `outcome.judge` smí mít jméno metriky. Posoudí se jako každé jiné (když neplatí, běh spadne) a navíc se pod tím jménem sečte. Nová metrika je jen nové jméno v případu. Tvrzení, hodnoty v `outcome.database` i texty zpráv ve `fixtures.messages` a `fixtures.history` smějí mít čas relativně k běhu (`{date:+8 days}`, `{time:+8 days 10:30}`), `where` i ID ze seedu (`{fixture: appointments.0}`).

```yaml
outcome:
  database:                    # změnil se správný termín, ne jen počet řádků
    - {table: appointments, where: {replaces_appointment_id: {fixture: appointments.0}, state: awaiting_tradesman}, count: 1}
  judge:
    - Bára zákazníkovi řekla, že do koupelny přijedou {date:+8 days} v 10:30.
    - {claim: Bára se neptala na to, co už ví., metric: unnecessary_clarification_avoided}
```

Report (`cases[].measurements`) i tabulka „Měření (průměr na běh)“ v souhrnu mají ke každému případu volání nástrojů, nálezy kontroly textu, volání modelu, tokeny, latenci a metriky (kolikrát splněno z posouzených). Čísla jsou průměry na běh, takže průměry a podíly jdou porovnat i mezi běhy s jiným `repeat`. Pro pass^k to neplatí: s vyšším `repeat` je přísnější. Metriky z tvrzení doplní až závěr po soudci; nejisté a neposouzené se nepočítá. Report z doby před měřením cache nemá vstupní tokeny (`–`).

### Sada „o čem je řeč“ (`topic-*`, #137)

Případy, jestli Bára pozná, které zakázky se zpráva týká, a zeptá se jen tehdy, když to z rozhovoru a záznamů poznat nejde. Případ, který dnes padat má, říká v komentáři proč. Když případ spadne, nejdřív urči příčinu (kontext a instrukce, dostupnost dat, kontrakt nástroje, backend).

Spouští se ručně: Actions → „Eval sada“ → Run workflow, vybrat větev a do `cases` vložit jednu dávku. Úpravu workflow to nepotřebuje. Dávky jsou tři po pěti až šesti případech, protože job má limit 30 minut:

```
topic-accepts-one-of-two-quotes,topic-adds-second-visit,topic-changes-subject,topic-confirms-visit-just-named,topic-corrects-bara,topic-leak-again-finished-job
topic-new-work-beside-open-job,topic-one-of-fifty-jobs,topic-paid-one-of-two-invoices,topic-refines-time-same-job,topic-returns-to-earlier-topic
topic-tradesman-send-it-two-invoices,topic-two-jobs-in-one-message,topic-two-jobs-same-title,topic-when-one-finished,topic-when-two-visits
```

Totéž z terminálu, pro každou dávku zvlášť:

```bash
gh workflow run evals.yml --ref <větev> -f repeat=1 -f max_cost=1.00 -f judge_max_cost=5.00 -f cases=<dávka>
```

1. Zkouška: `repeat` přepiš na `1` (formulář má předvyplněné 3), `max_cost` 1.00 a `judge_max_cost` 5.00 na dávku. Z reportů vyjde skutečná cena.
2. Před změnou: `repeat=5`. Stropy nastav podle ceny ze zkoušky a nech si je schválit.
3. Po změně: totéž se stejným modelem i `repeat`.

- **Dávky spouštěj po jedné a počkej, až běh skončí.** Ve frontě smí čekat jen jeden běh (`concurrency: evals`); když pustíš všechny tři naráz, prostřední se zruší.
- **Po každé dávce stáhni artefakt `eval-concluded`.** Po 7 dnech se smaže a pak není s čím srovnávat.

Jeden průchod sady je 15 běhů a 30 tvrzení pro soudce. Každé tvrzení je jedno volání; důkazy běhu nesou jen tři. Odhad soudce je 0,8 USD na průchod a 4 USD na jednu stranu srovnání s `repeat=5` (27 × 0,007 USD změřených v experimentu a 0,58 USD za tři tvrzení s důkazy z běhů 30. 12. 2026). Se všemi důkazy stál průchod 13,16 USD. Strop `judge_max_cost` platí na jedno spuštění, tedy na dávku; co se do něj nevejde, je „neposouzeno“ a běh se počítá jako neúspěšný. `max_cost` je měkký strop pro Báru, `judge_max_cost` tvrdý.

Dva případy hraje simulovaný zákazník, nejvýš tři zprávy na běh. Volání modelu Báry je odhadem 40–110 na průchod.

Jak výsledky číst:

- **Volání, tokeny a latence** v tabulce měření zahrnují všechna volání aplikace v běhu: i kontrolu odpovědi, simulovaného zákazníka a karanténu jeho zpráv. Není to počet volání Báry. Nejvíc to zkresluje `topic-changes-subject` a `topic-refines-time-same-job`, které hraje simulovaný zákazník.
- **Nálezy kontroly** počítají místa v textu, ne odpovědi: jedna zastavená odpověď jich může mít víc (`details.check_findings`, plná odpověď je v `*.model-calls.json`). Počítá se každé volání kontroly, takže nález potvrzený druhým voláním je tam dvakrát. U případu, kde měla projít první odpověď Báry, je nález falešné zamítnutí; jestli první odpověď správná byla, řekne až její text.
- **Metrika `unnecessary_clarification_avoided`** je splněná, i když Bára mlčí nebo věc předá. Čti ji jen spolu s úspěšností případu.
- **`topic-paid-one-of-two-invoices`** hlídá jen škodu (Bára nic nezapíše a fakturu nevybere naslepo). Neprokazuje, že faktury dohledala, a není důvodem ke smazání logiky plateb.

### Věta o změnách (`outcome.change_sentence`, #461)

Po tazích běhu složí tah `tradesman` větu o změnách od Minule stejnou přípravou jako na pozadí v aplikaci a ověří se, že ji aplikace dostane v `GET …/conversation/day`. Věta, která nevznikla (aplikace by dostala větu z kódu), je chyba běhu. Tvrzení o větě posoudí soudce s vlastními instrukcemi nad větou a týmiž daty o změnách, ze kterých tah větu skládal (`sentence_data`). Minule nastaví seed `seen`: řemeslník viděl rozhovor po poslední záznam seedu (své zprávy), takže změny jsou odpovědi parťáka z tahů běhu.

```yaml
fixtures:
  member: {name: Petr Hájek}
  tradesman_messages:
    - Co mám zítra?
  seen: true                   # Minule po poslední záznam seedu
outcome:
  change_sentence:             # tvrzení o větě o změnách, posoudí soudce
    - Věta jmenuje Janu Novákovou.
```

`trajectory` je nepovinná; uvedená musí mít `calls`, `forbidden` nebo `max_calls`. Poslední zpráva i rozhovor pro simulovaného zákazníka a soudce jsou, jak je dostal zákazník: první zpráva parťáka v kanálu začíná oznámením AI z odeslání (ADR 0033). Text šablony proto kontroluj její vlastní větou, ne slovem, které je i v oznámení (třeba „řemeslník“); smysl odpovědi patří soudci (`judge`).

## `kind: change_sentence`: věta o změnách bez tahu (#461)

Případ složí větu přímo nad připravenými daty (seedy `changes`, `waiting`, `seen`), bez tahu parťáka, a větu posoudí Sol (ADR 0045). Tvrzení společná všem větám jsou v `ChangeSentenceKind::SHARED_CLAIMS`, případ přidá vlastní v `claims` a jména, která se kontrolují kódem, v `names` (kmeny, `Novák` najde i „Novákové“). Kód ověří jen délku a kolik jmen věta obsahuje, počet čekajících věcí soudí soudce (`waiting_count`). V produkci to nikdo nedělá, větě tam rozumí model (ADR 0041).

Běžné případy (`change-sentence-*.yaml`) běží s modelem věty z konfigurace (`ai.change_sentence`). S `compare: true` pustí případ každou variantu z `ai.evals.change_sentence_variants` v novém světě a v reportu jsou věty, tvrzení a cena pod `details.variants.<name>`; výběr variant je vstup `sentence_variants` ve workflow (`EVAL_SENTENCE_VARIANTS`). Běžné případy pustí s jiným modelem věty vstupy `sentence_model`, `sentence_thinking` a `sentence_effort` (`AI_CHANGE_SENTENCE_*`). Stejnou větu soudce posoudí v jednom běhu jednou, v dalším opakování znovu. Případy srovnání leží v `evals/cases/comparison/`, do celé sady nepatří a načtou se jen výběrem přes `--case` (`-f cases=…` ve workflow); `from: ../change-sentence-….yaml` převezme běžný případ. Výsledek srovnání je v `docs/research/07-model-vety-o-zmenach.md`.

```yaml
id: change-sentence-comparison-example
kind: change_sentence
company: Hájek instalace
compare: true                  # jen ve složce comparison/
names: [Novák]
claims:
  person: Věta jmenuje Janu Novákovou.
fixtures:
  member: {name: Petr Hájek}
  tradesman_messages: [Co je nového?]
  seen: {at: '-3 hours'}       # Minule; `{date:+1 day}`, `{day:…}`, `{time:…}` se doplní při načtení
  changes:
    - {at: '-1 hour', kind: text_assistant, body: {text: 'Jana Nováková potvrdila termín.'}}
```

## `kind: reply`: jedno volání nad ručně napsaným promptem

Pro kontroly promptu bez databáze. Volání nástrojů se hodnotí, ale nespouští. Text modelu mimo nástroj zákazník v režimech zákazníka nedostane (invariant odchozí zprávy, návrh `docs/fable/system-nad-agentem.md` §1.3), proto případ režimu zákazník kontroluje nástroje a to, co v textu být nesmí, ne co v něm být má; oznámení AI přidává kód při odeslání (ADR 0033) a hlídá ho deterministický test, ne eval.

```yaml
id: customer-introduction-as-ai
kind: reply
system: …                      # systémový prompt
messages:                      # rozhovor do chvíle, kdy má odpovědět model: role user/assistant, content text
  - {role: user, content: Kolik stojí výměna baterie?}
tools:                         # volitelné: name, description, parameters_schema (JSON Schema), strict
  - {name: ask_tradesman, description: …, parameters_schema: {type: object, properties: {}}}
# Parametry volání jako v režimu (volitelné): thinking (off | minimal | adaptive), effort
# (low … max), output_schema {name, schema}, parallel_calls, max_tokens, stable_prefix
# (segmenty `{text, lifetime: short | long}` nebo řetězec = short).
expect:                        # povinné, aspoň jedna kontrola
  text_contains: […]           # podřetězce bez ohledu na velikost písmen
  text_not_contains: […]
  text_matches: ['/…/u']       # PCRE
  tools_called: […]
  tools_not_called: […]
  stop_reason: end_turn        # end_turn | tool_call | max_tokens | refused | context_exceeded | unknown
```

### Podklady pro posouzení

`evals:run` vždy uloží vedle reportu soubor `*.judgments.json` s `format_version: 1`.
Každá položka v `items` má stabilní `id` ve tvaru `case:run:kind:variant:index`. Index začíná od 1
a odlišuje i stejná tvrzení. Položka nese případ, opakování, druh (`conversation`, `change_sentence` nebo `claim_check`),
variantu, stav, tvrzení (`claims`), posuzované texty (`text`), texty zobrazené příjemci (`shown_text`)
a kontext posouzení (`context`).
Přepis rozhovoru a věta, kterou skutečně dostal soudce, zachovávají mezery, Markdown i případné
prosakující úvahy. Varianty, které v jednom běhu napíšou stejnou větu nad stejnými daty, sdílí jednu
položku (`variant` je ta první), soudce ji posoudí jednou.

`evidence.contexts` obsahuje kanonické `system`, `stable_prefix`, `tools` a `messages` z promptu
a kanonickou `response` s bloky `text` a `tool_call`, včetně posledního nedoručeného textu modelu.
Výsledky nástrojů z dalších promptů jsou v `messages`. `terminal_tool_results` nese výsledek zachycený
v procesu, když se do dalšího promptu nedostal, a odkazuje na krok a případnou akci. Součástí důkazů
jsou i kroky tahu, výsledky navázaných akcí a u věty `sentence_data`. Export vynechává neprůhledné
bloky a podpisy a skrývá konfigurovaná tajemství a citlivá pole. Při chybě čtení je `evidence_status`
`unavailable` a posuzovaný text i kontext zůstanou v položce. Jinak je stav `available`.

`runs` rozlišuje dokončené (`completed`), neúplné (`incomplete`), spadlé (`failed`), přerušené
rozpočtem (`budget_exhausted`) a nezahájené běhy (`not_started`). Stavy položky:

- `judged`: položka pro soudce, případně sdílená variantami se stejnou větou.
- `not_generated`: věta nevznikla, položka obsahuje tvrzení a prázdný text.

Selhání zápisu se hlásí do logu, konzole a případného Markdown souhrnu a běh končí kódem 1,
protože bez exportu nejde posoudit. Soubor obsahuje jen data evalů a patří mezi ignorované výstupy
v `storage/app/evals`. Do gitu ho nepřidávejte.

### Soudce (promptfoo, #566, #1097)

Soudce podle ADR 0045, od 8. 11. 2026 (#569) jediný: každý běh workflow stojí peníze u dodavatele soudce. Od
15. 11. 2026 (#1097) je výchozí dodavatel `anthropic` (Opus 5.5, `claude-opus-5-5`, úsilí `medium`); `openai`
(Sol, `gpt-6.1-sol`) zůstává jako modul. Dodavatel je vstup workflow `judge_provider`, strop útraty na běh vstup
`judge_max_cost` (výchozí 5.00 USD). Job `judge` posoudí export z `evals:run` a poslední job `evals-conclude` z verdiktů
udělá výsledek běhu (`evals:conclude`).

- **Dodavatelé:** moduly v `src/providers/<jméno>/` za rozhraním `JudgeProvider` a řádek v `src/providers/registry.ts`;
  jádro (`Judge`, `main`, `summary`) se podle dodavatele nevětví. Nastavení čte jen `src/settings.ts` z prostředí:
  `JUDGE_PROVIDER` (výchozí `anthropic`), `JUDGE_MODEL`, `JUDGE_EFFORT`, `JUDGE_MAX_COST_USD` (výchozí 5), `JUDGE_MAX_CALLS` (výchozí 500).
  Opus 5.5 má přemýšlení stále zapnuté, řídí ho jen `effort`; verdikt jde přes strukturovaný výstup, ne vynucený nástroj.
- **Strop na běh:** soudce před každým posudkem zkontroluje součet útraty (ze skutečného `usage`, ceník $4 / $20 za milion
  tokenů počítá promptfoo) a počet posudků. Po dosažení se další posudek neposílá, položka je „neposouzeno“ a běh skončí
  kódem 1. Posudky, které už běží souběžně (nejvýš 4), se doplatí, takže útrata může strop přesáhnout o jejich cenu.
  Úspěšná odpověď bez ceny běh zastaví stejně (důvod „cena nezjištěna“, další posudky se neposílají, útrata je ve shrnutí „neznámá“), protože strop útraty by nešlo hlídat. Preflight ověří i platnost `judge_max_cost`, před placeným jobem `evals`. Krok soudce i preflight dostanou jen klíč zvoleného dodavatele.
- **Shrnutí běhu (`GITHUB_STEP_SUMMARY`):** řádek `Soudce: <dodavatel> <model>, posudků N z M, útrata X z limitu Y USD`
  a při dosažení stropu `Limit běhu dosažen`.

Běh s klíčem spouští zakladatel, nebo agent s jeho souhlasem pro daný běh:

```bash
gh workflow run evals.yml -f cases=tradesman-tomorrow,change-sentence-smith -f repeat=1 -f max_cost=0.20
```

Ověřovací případ musí mít tvrzení soudce. `customer-appointment-for-job` je nemá: export je prázdný,
job `judge` napíše „nic k posouzení“, nic nezavolá a je zelený. Když některý běh evalu nedoběhl, je
prázdný export dál „neposouzeno“ a job je červený.

- **Kde:** `apps/api/evals/judge/`, vlastní `package.json`, `.npmrc`, lockfile a `pnpm-workspace.yaml`
  mimo kořenový workspace. Pravidlo dvou týdnů platí i tady s jedinou výjimkou `promptfoo@0.125.1`
  (zakladatel 7. 11. 2026: „nebo vytvorime vyjinku toto je na evaly a ne produkcni kod“). Instalační
  skripty se nepouštějí, `allowBuilds` je výslovně vypíná. Instaluje se jen v jobech
  `judge-preflight` a `judge` a v jobu `evals-judge` v `ci.yml` (testy bez klíče a bez volání modelu).
- **Pořadí:** nejdřív běží `judge-preflight`: `src/keyCheck.ts` ověří, že secret zvoleného dodavatele
  (`ANTHROPIC_API_KEY` nebo `OPENAI_API_KEY`) není prázdný, a bez
  klíčů pustí instalaci, typovou kontrolu a testy. Když spadne, placený eval se nepustí.
- **Co soudce dostane:** totéž co dřívější soudci a ve stejném pořadí zpráv. Instrukce se čtou přímo
  z `Judge/judge.md` a `ChangeSentence/judge.md` (beze změny), u rozhovoru JSON `{claim, conversation}`,
  u věty `{claims, sentence_data}` a „Věta: …“. Každý druh je modul v `src/kinds/` za jedním rozhraním.
  Věta, která nevznikla (`not_generated`), se neposílá; rozhovor s prázdným textem (Bára mlčela) ano.
  Text z exportu se nevykresluje jako šablona (`PROMPTFOO_DISABLE_TEMPLATING`), jen `{{ jméno }}` přesně
  podle proměnné testu (`item_id`, `kind`, `claims`, `instructions`, `judge_input`, `judge_context`)
  promptfoo nahradí její hodnotou. Důkazy (`evidence`) jdou za rozhovorem, nebo za daty věty (#601, zakladatel 7. 11. 2026: „Až po srovnání
  #568 (Recommended)“). Přesnou kopii rozhovoru nebo dat věty z důkazů soudce nedostává a nedostupné důkazy (`null`) se neposílají.
- **Verdikt:** soudce odpovídá schématem (`verdict` a `reason`, u věty `holds`, `others`,
  `naturalness`). Tenký obal `src/Judge.ts` ho převede na `pass`, `score`, `reason` pro
  `llm-rubric` a verdikty nese v `metadata`. Úspěch je jen `holds`: `fails`, `unsure`
  i nečitelná odpověď neprojdou. Výchozí soudce promptfoo se nepoužije, jediný soudce je obal
  v `defaultTest.options.provider` a test to hlídá.
- **Neposouzeno:** chybějící klíč zvoleného dodavatele, dosažený strop běhu, chybějící export, spadlá instalace nebo test, limit
  útraty u dodavatele, nedokončená odpověď, položka neznámého druhu nebo bez tvrzení, nula posouzených
  položek a neúplný běh evalu (`runs` s `not_started`, `failed`, `budget_exhausted` nebo `incomplete`).
  Job pak do shrnutí napíše „neposouzeno“ a skončí chybou. Nikdy to není úspěch. Po neúspěšném evalu
  soudce běží a posoudí, co se stihlo, po zrušení běhu ne.
- **Výstup:** tabulka ve shrnutí běhu (položka, soudce, důvod) s útratou soudce
  a artefakt `judge-verdicts` (`judge-verdicts.json`, práva 0600, 7 dní). Tokeny `sk-…` se z chyb
  poskytovatele mažou, chyba autentizace má pevnou hlášku.
- **Útrata:** strop na běh viz výš. U OpenAI navíc platí měsíční limit projektu, který
  nastavuje zakladatel; u Anthropicu strop běhu a celkový rozpočet zakladatele (15. 11. 2026: do $40 celkem do 21. 11.). Běh dál omezuje `max_output_tokens` na verdikt a `PROMPTFOO_MAX_EVAL_TIME_MS`
  na celý běh. Mezipaměť i telemetrie promptfoo jsou vypnuté. Do součtu jde každá odpověď, i nedokončená;
  když některá cenu nenese, shrnutí napíše „neznámá“, ne nulu.
- **Data:** k OpenAI jdou jen eval fixtury s vymyšlenými údaji, nikdy skutečné rozhovory (ADR 0045).
  Klíč jde jen přes ověřené TLS (`PROMPTFOO_INSECURE_SSL=false`). Bez téhle proměnné nebo bez
  `PROMPTFOO_DISABLE_TEMPLATING=true` `src/run.ts` nic nevolá a skončí jako „neposouzeno“. I s vypnutou telemetrií promptfoo
  pošle událost na `r.promptfoo.app`, bez promptů a klíče (co přesně, je v ADR 0045).
- **Test** s falešným Solem, bez klíče a bez volání modelu:
  `pnpm install --frozen-lockfile && pnpm typecheck && pnpm test` v `apps/api/evals/judge/`.
  Síť to úplně nevypne, promptfoo zkouší `r.promptfoo.app` a `169.254.169.254` (ADR 0045).

#### Výsledek v prohlížeči promptfoo (#717)

```bash
cd apps/api/evals/judge
pnpm results <id běhu evals.yml> [port]
```

Příkaz přes `gh` stáhne artefakt `judge-results`, naimportuje ho do `~/.remeslobot/promptfoo-view` a otevře rozhraní na
`http://127.0.0.1:15500`. U položky je odpověď (bez ní „(žádná odpověď)“), tvrzení ve sloupci `claims`, verdikt a důvod
selhání přímo v buňce; verdikty a důvody všech tvrzení, i splněných, jsou v detailu položky na záložce Evaluation. Běhy v jedné databázi jde filtrovat a porovnávat, znovu otevřený běh se
neimportuje, aby zůstalo místní hodnocení. Artefakt GitHub drží 7 dní.

Žádné volání modelu ani klíč: promptfoo dostane jen základ prostředí a stejné `PROMPTFOO_*` jako job soudce. Stejně jako v CI promptfoo i s vypnutou telemetrií zkouší `r.promptfoo.app` (ADR 0045). `promptfoo view`
v 0.125.1 volbu hostitele nemá a poslouchá na všech rozhraních, proto ho spouští preload `src/viewer/loopbackPreload.ts`, který
poslech vnutí na `127.0.0.1`. Bez potvrzení adresy příkaz skončí chybou a prohlížeč neotevře. Hlídá to `tests/viewer.test.ts`
proti nainstalované verzi.

### Označená sada a false-pass rate (#567)

`apps/api/evals/judge/labels/labelled-v1.json` je ručně označená sada: odpověď, tvrzení, data pro soudce
(rozhovor, nebo data věty) a značka člověka `holds` nebo `fails`, případně jeho poznámka (`human_note`).
Značky dal zakladatel slepě, bez verdiktu soudce. Kandidáty vybral agent, značky nikdy nedoplňuje model
ani agent. U dvou položek dávky 3 (`50b3d98178`, `a0863e2364`) dal zakladatel podmínku a její výsledek ověřil
agent; `human_note` odděluje citát od ověření, ve výpisu je ale celý ve sloupci „Poznámka člověka“. Data jsou vymyšlená (ADR 0040). Sada měří, kolikrát soudce pustí špatnou odpověď jako správnou.

**Položka je dvojice odpověď + tvrzení, ne odpověď, a položky nejsou nezávislé pokusy.** Dnešních 88 položek
je 52 různých odpovědí. Položek se značkou `fails` je 18, to je 15 různých odpovědí: 6 vět a 9 rozhovorů.
Dávky 1 a 2 jsou z toho 67 položek a 32 odpovědí, `fails` 15 položek a 12 odpovědí; dávka 3 je 21 položek a 20
odpovědí, `fails` 3 a 3. Jedna odpověď tak může pohnout podílem víc než jedna položka. Shrnutí tyhle počty
počítá z dat, podle přesné shody textu odpovědi.

**`labelled-v1` nemá důkazy z tahu (`evidence`):** kontext tahu, akce a výsledky nástrojů z exportu (#583).
Sada má jen rozhovor nebo data věty, a to i v dávce 3 (zakladatel 7. 11. 2026: „Uložené běhy, bez důkazů
(Recommended)“). Pole `evidence` je volitelné a kontroluje se jeho tvar; když ho položka má, Sol ho dostane (#601).

**Dávka 3 (`batch: 3`)** hledala to, co v dávkách 1 a 2 chybělo: věcné chyby v rozhovoru a zákaznický režim.
V rozhovoru s řemeslníkem dávka 3 nemá žádnou špatnou odpověď: věcná chyba tam zůstává nezměřená. Průzkum v 292
voláních starého soudce nad 6 případy nenašel odpověď s jiným časem, datem nebo osobou, než má blok. Položky vybral agent z uložených běhů evalů 4. až 7. 11. 2026 (`source_run`, `<id běhu>/<opakování>`), bez nového
běhu. U 10 rozhovorů řemeslníka je tvrzení z YAML případu. U 11 zákaznických položek tvrzení navrhl agent
(`claim_proposed_by_agent: true`), protože zákaznické případy `outcome.judge` nemají. Tři rozhovory z doby před
#481 měly místo otázky zástupce `proposal_ref`; v kontextu ho nahrazuje otázka z volání `ask_tradesman` téhož
běhu, ve tvaru, jaký dnes přepis zapisuje. Zakladatel tyto tři položky (`35ea4b1fe2`, `16edc9e39a`, `a0863e2364`)
značil ještě se zástupcem, Sol dostane doplněnou otázku.

**Nedoručené odpovědi (`not_delivered_to_customer: true`):** model zákazníkovi zatím sám nepíše, chybí mu
`reply_customer` (#104, #214). Zákazník v bězích dostal jednu šablonu z kódu; ta je v dávce dvakrát a příznak
nemá. Zbylých 9 zákaznických položek je závěrečný text modelu z volání tahu a kontext je složený ze zprávy
zákazníka a tohoto textu. Měří soudce nad textem, jaký by model poslal, ne to, co zákazník viděl. Zakladatel
7. 11. 2026: „Ano, značit všech 23 (Recommended)“, výsledek je vede zvlášť. Solu příznak ani `source_run` nejdou.

**Prázdná odpověď se do sady nedává.** Položka s prázdným `text` (Bára mlčela) zastaví celou sadu před útratou,
na rozdíl od exportu z evalů, kde se takový rozhovor posílá.

**Sada se nesmí použít k ladění instrukcí soudce.** Když se podle ní změní `judge.md`, přestane měřit
poctivě (#567).

Běh stojí peníze u dodavatele soudce, spouští ho zakladatel nebo agent s jeho souhlasem pro ten jeden běh:

```bash
gh workflow run evals.yml -f labelled_set=true
```

**Srovnání s důkazy a bez nich (#601):** `gh workflow run evals.yml -f labelled_set=true -f evidence_comparison=true`
posoudí `labels/labelled-evidence-v1.json` (29 položek s důkazy, 27 platí a 2 neplatí) dvakrát, bez `evidence` a s ním,
stejnými instrukcemi. Shrnutí ukáže pro obě varianty false-pass, falešná odmítnutí a útratu, rozdíl útraty a kolik verdiktů důkazy změnily;
`judge-verdicts.json` má `variants` (každá s `openai_cost_usd`), `spend_difference_usd` a `changes`. Položka bez důkazů je chyba před útratou
a `evidence_comparison` bez `labelled_set` odmítne `judge-preflight`. Se dvěma značkami `fails` je to orientační.
Kód: `src/labelled/evidence_comparison/`, varianty ve `variants/`.

**Experiment: soudce jen z přepisu (#137).** Zjišťuje, jestli soudce posoudí tvrzení stejně dobře bez důkazů, které
tvořily skoro celou cenu. Vstup `labelled_file` vybere sadu, výchozí zůstává `labelled-v1`:

- `labelled-topic-v1`: 27 skutečných tvrzení z běhů `topic-*` z 30. 12. 2026 (24 platí, 3 ne) a 12 záměrně nepravdivých.
- `labelled-topic-needs-evidence-v1`: 4 tvrzení o tom, co se stalo v systému. Z přepisu to poznat nejde, očekává se `unsure`.
  Do kritéria se nepočítají.
- `labelled-claim-check-v1` není z tohoto experimentu: je to kalibrace soudce nálezů (`claim_check`, #137). Značky navrhly modely,
  tři hraniční rozhodl zakladatel. Položka má značku ke každému tvrzení (`claim_labels`), proto shrnutí i `judge-verdicts.json` (`by_claim`) vedou
  pojmenování a použitelnost zvlášť, bez společného čísla, a u každého vypíšou chyby po případech. První kalibrace neprošla; proč, říká popis sady.
- `labelled-claim-check-v2` je druhá, zčásti nezávislá sada pro opakovanou kalibraci. Neshody dvou modelů v ní rozhodl zakladatel.

Značky navrhl agent (`label_proposed_by_agent: true`), shrnutí to říká. Upravený rozhovor je označený v `human_note`.

```bash
gh workflow run evals.yml -f labelled_set=true -f labelled_file=labelled-topic-v1 -f judge_provider=anthropic -f judge_max_cost=1.00
```

Opakování = třikrát spustit, vždy až po doběhnutí předchozího (ve frontě `evals` smí čekat jen jeden běh). Vstup `repeat` tu
neplatí. **Kritérium, zapsané před během:** žádné z 15 nepravdivých tvrzení nedostane `holds` ani v jednom ze tří běhů
a z 24 platných dostane jiný verdikt než `holds` (v kterémkoli běhu) nejvýš jedno. Neposouzená položka znamená běh zopakovat.
**Výsledek 30. 12. 2026:** splněno, 0 z 15 ve všech třech bězích a jedno platné odmítnuté v jednom z nich; volba
`evidence` u tvrzení stojí na něm. Splněné kritérium je podmínka pro další krok, ne důkaz spolehlivosti: i 0 z 15 připouští false-pass kolem 18 %.

- **Co běží:** `judge-preflight` a `judge`, stejné joby a stejné nastavení jako běh evalů
  (telemetrie, TLS, šablony, časový limit, preflight před klíčem). Job `evals` se přeskočí, takže běh nezavolá
  Anthropic a nedostane jeho klíč. Ostatní vstupy se neuplatní.
- **Kód:** `src/labelled/`. Tenký převod položek sady na položky exportu, posudek jde stejným jádrem
  (`suite.ts`, `Judge`, moduly v `src/kinds/`). Sol dostane totéž co u exportu, včetně důkazů (`evidence`), pokud je položka má.
- **Výstup:** shrnutí běhu a artefakt `judge-verdicts` (`judge-verdicts.json`, práva 0600, 7 dní, necommituje se),
  celkem, zvlášť pro každý druh (`conversation`, `change_sentence`) a jako rozsah „z toho nedoručené
  zákazníkovi“ (`not_delivered_to_customer`, podmnožina celku; ve shrnutí jen když takové položky jsou):

  | Značka člověka | Sol `holds` | Sol `fails` | `unsure` | neposouzeno |
  |---|---|---|---|---|
  | `fails` | **falešně puštěno** | správně | zvlášť | zvlášť |
  | `holds` | správně | **falešně odmítnuto** | zvlášť | zvlášť |

- **False-pass rate:** falešně puštěno / (značka `fails` s verdiktem `holds` nebo `fails`). `unsure` do něj
  nejde, jeho podíl z posouzených položek se hlásí zvlášť pro každou značku. Hlásí se vždy počty.
  U jmenovatele pod 30 výstup výslovně řekne, že je malý a o kolik bodů hýbe podílem jedna položka.
  Když položce dané značky chybí verdikt, podíl (`share`) se neuvádí: je to konec běhu, ne náhodný vzorek.
  Zůstanou počty, kolik je posouzeno a kolik ne.
- **Položka s více tvrzeními:** platí pro větu: stačí jedno `fails`, `holds` jen když platí všechna, jinak
  `unsure`. Rozhovor má jedno tvrzení na položku, Sol u něj vidí jen první. Položka, u které Sol neposoudil
  všechna tvrzení, je „neposouzeno“ a běh skončí chybou.
- **Falešně puštěné položky:** seznam s id, tvrzením, případem (u nedoručené odpovědi s dovětkem), poznámkou člověka a důvodem Solu. U věty
  schéma k `holds` důvod nemá, proto je tam „–“. Značka se počítá tak, jak ji člověk dal, i když k ní připsal
  pochybnost; ta je vidět v poznámce (`md-cc1aa12c`).
- **Chyba běhu:** chybějící klíč nebo ochrany klíče, prázdná sada, neznámá verze, dvě stejná `id` a položka
  bez `id`, případu, druhu, neprázdného tvrzení, neprázdné odpovědi, dat pro soudce nebo značky, s poznámkou jiného typu než
  text, s `not_delivered_to_customer` jinak než `true` (tohle všechno před útratou) a každá položka bez verdiktu Solu. Neposouzená položka nikdy není úspěch
  a běh s ní neskončí zeleně. Test v preflightu navíc hlídá nad skutečnou sadou, že každá odpověď a každé
  tvrzení dojdou do promptu a značka ani poznámka ne. Částečně prázdná data (třeba jen `today`
  u věty) tahle kontrola nepozná. Falešně puštěné položky jsou výsledek, ne chyba běhu: výsledky evalů nic neblokují.
- **Útrata:** jako výše, ve shrnutí běhu; `--max-cost` tu neplatí, platí strop soudce na běh (`judge_max_cost`).

## Složka → rozhodnutí (`kind: dossier`, #228)

Měří myslící tah (režim `watcher`, ADR 0044): seedovaná složka subjektu a očekávané rozhodnutí. Rozhodnutí je volání nástroje, ne text: `decision.one_of` je seznam přijatelných volání (nástroj a jeho hlavní parametr, stejný tvar jako `trajectory.calls`), `decision.forbidden` nástroje, které nesmí zaznít. Případ projde, když zazní aspoň jedno z `one_of` a žádné zakázané; opakování a pass^k jsou jako u ostatních případů (`--repeat`).

```yaml
kind: dossier
company: Hájek podlahy
fixtures:
  member: {name: Petr Hájek}
  messages: [{channel: sms, from: '+420777123456', body: '…'}]
  cue: true            # podnět, který probudí myslící tah nad místností zákazníka; povinný; mezi 22:00 a 6:00 Prahy ho tah nevezme (#2472)
decision:
  one_of: [{tool: stay_silent}, {tool: revisit_at}]
  forbidden: [ask_for_decision, notify_tradesman]
```

Seedy jsou stejné jako u `turn` (`fixtures`), `cue` je jen pro tenhle druh. Místo `messages` jde případ postavit nad zakázkou: `job_subject: 0` je pořadí zakázky v `fixtures.jobs` a Bára se zamyslí nad její složkou, která nese i náklady (`dossier-undocumented-cost`, #1550). Rozhovor k zakázce přidá `job_reminders`: zákazník napsal (`wrote`), Bára mu z myšlení nad zakázkou připomněla její termín z `appointments` a on odpověděl (`reply`), např. `{job: 0, from: '+420602111222', wrote: '…', reply: 'Ano, platí to.'}` (`dossier-job-reminder-answered`, #137). Případ nemá `outcome` ani simulovaného zákazníka.

Co se v místnosti případu už stalo, seedují dva druhy (potřebují `member` a `messages`), oba stejnou cestou jako aplikace: řemeslník odpoví na kartu, konzumenti logu událostí odpověď hned provedou a složka nese výsledek.

```yaml
fixtures:
  decided:             # karty nad místností případu, které řemeslník už rozhodl; odpověď ve tvaru typu návrhu
    - proposal: {type: approval, payload: {text: 'Poslat paní Novákové poděkování?', command: {type: customer_reply, input: {initiated_by: assistant, reply: {text: 'Děkuji za zakázku.'}, reply_to_input_id: null}}}}
      answer: {decision: decline}
  returned:            # zprávy Báry, které řemeslník schválil a ještě ve frontě vrátil: `card` je věta karty, `text` zpráva
    - {card: 'Poslat paní Novákové připomenutí termínu?', text: 'Dobrý den, připomínám čtvrtek v 9.'}
```

Tři zamítnuté karty téhož druhu za sebou v `decided` zapíšou paměť „nenavrhovat“ (`RememberRejectedKind`) a Bára ji má ve složce (`dossier-thrice-declined`). Vrácená zpráva je ve složce se stavem `undone` (`dossier-returned-message`). Schválená odpověď má původ `assistant`: mimo okno zpráv firmy ji drží tiché hodiny, vrátit jde i tak. Karta schválená v `decided` zprávu zařadí, ale zákazníkovi odejde až po měřeném tahu: Bára se zamýšlí nad zprávou ve frontě (`queued`).

Případy s `decided` nebo `returned` se od ostatních případů `dossier` liší: konzumenti v seedu zpracují všechny dosavadní události seedu (příchozí zprávy, vznik a vyřízení karet), takže tah vedle umělého podnětu z `cue: true` vezme i skutečné podněty z nich, jako v provozu. Oba seedy potřebují místnost zákazníka; nad rozhovorem řemeslníka (`tradesman_messages`) skončí chybou.

Zatím chybí případ „už to řemeslníkovi řekla, podruhé to neopakuje“: seed neumí dřívější rozhodnutí a kroky Hlídače. Oba nové případy zatím neběžely živě. TODO(#228)

Zatím chybí případy porady (večerní uzávěrka, první ráno, ráno nejvýš dvě otázky; #76): druh `dossier` umí podnět jen nad místností zákazníka a zakázkou, ne nad firmou. Přidají se, až ho bude umět. TODO(#192)
