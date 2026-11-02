# Systém nad agentem: návrh architektury parťáka

> Návrh Fable, 1. 11. 2026, sedmá revize 2. 11. 2026 po sedmi kolech review PR #101; rozhodnutí zakladatele K1–K11 ze 2. 11. 2026 v oddílu 11.1. Vychází z rozhodnutí zakladatele z 1. 11. (online aplikace, agent jako jádro, žádný ručně psaný parser češtiny, deterministický kód jen tam, kde agent rozhodovat nesmí) a z rešerše `docs/fable/system-nad-agentem-reserse.md`. Dopad na tickety je v `docs/fable/system-nad-agentem-tickety.md`. Nic z toho zatím neplatí: issues, ADR, vize ani `CONTEXT.md` se mění až po schválení.
>
> Co je v návrhu označené **(ověřit)**, nejde rozhodnout od stolu a rozhodne spike nebo eval. Fakta o kódu a issues jsou ověřená čtením k 2. 11. 2026: main `a5f928c` (PR #91 a #92 jsou v mainu, #14 a #15 zavřené; port `Model`, `Prompt`, `Reply`, `Tool`; `CompanyContext::actingFor` vedle `run`, čtení i zápis jen v `run`; `RecordingModel` jen měří a `ModelCall::record` zapisuje; `Result.replayed` existuje), PR #93 `12ff123` (zavřený), **87 otevřených issues**. Limity strict schémat Anthropic ověřené v dokumentaci 2. 11. 2026 (`platform.claude.com/docs/en/build-with-claude/structured-outputs`).

---

## 0. Shrnutí v jedné stránce

1. **Jeden parťák, jedno jádro.** Tah parťáka je jedna smyčka v Laravelu (`App\Domain\Assistant`) nad portem `App\Domain\Ai\Model` z PR #92. Kanál (rozhovor s řemeslníkem, výloha, mail, SMS, telefon, Hlídač) je jen **režim**: jiný seznam povolených nástrojů, jiný rozpočet latence, jiný krátký blok instrukcí za sdíleným cachovaným prefixem. Prompt se nepíše pětkrát.
2. **Agent chce, kód rozhodne.** Model volá nástroje („odpověz zákazníkovi“, „podrž termín“, „vystav fakturu“). O tom, jestli se nástroj provede hned, stane se návrhem ke schválení, nebo se odmítne, rozhoduje deterministická **brána nástrojů** podle režimu, scénáře, samostatnosti a pevných hranic. K zákazníkovi vede v každém režimu, kde text odchází zákazníkovi (`customer`, `phone` i `watcher`), **jen nástroj `reply_customer`** se **strukturovanými tvrzeními** (šablona, položky ceníku, časy, faktura s částkou a VS, diktát řemeslníka), nebo **čistá šablona z kódu** bez modelu; text modelu mimo nástroj se k zákazníkovi nedostane a každý tah, jehož adresátem je zákazník, předá modulu odchozích zpráv (#36) **právě jednu zprávu; ve `watcher` nejvýš jednu** (záloha otázkou řemeslníkovi žádnou zprávu nepředá). Kód ověří tvrzení proti scénáři a částky a časy do textu doplní sám. Shodu volného textu s tvrzeními posoudí kontrolní volání modelu, ne kód, a **zpráva jde dál až po kontrole**: výloha nestreamuje tokeny zákazníkovi (ukazuje „píše…“), telefon dostane celé `reply_customer` po kontrole a mezitím přemosťovací frázi z kódu. Zbytkové riziko (kontrolní model může tvrzení přehlédnout) přiznává ADR 0041. Peněžní a nevratné akce jdou vždy přes návrh s podpisem zařízení (`RequiresSignature`), tak jak to `Actions::run` umí.
3. **Návrh je odložený příkaz, ne zastavený agent.** Nástroj `propose_*` uloží návrh a vrátí „návrh čeká“; agent pokračuje. Schválení je samostatná událost, kterou provede kód a vloží do rozhovoru. Agent nikdy nečeká na člověka v otevřeném tahu. Odpověď modelu se uloží do kroků tahu **dřív**, než se provedou nástroje, takže opakovaný job pokračuje z uložených kroků a model znovu nevolá; klíč idempotence nástroje je odvozený `turn_id:krok:index` a `Actions::run` při stejném klíči vrátí uložený výsledek.
4. **Krystalizace bez parseru.** Přepis streamuje server (Deepgram Nova-3 EU, záloha Soniox EU). Na pauze (nejvýš každé 3 s, nejvýš 40 oken a 3 minuty na diktát) dostane model dosavadní finální segmenty a předchozí blok a vrátí seznam změn slotů ve strict schématu podle druhu věty. **Stabilizátor slotů je deterministický kód v PHP**: slot s hodnotou ztuhne, když beze změny přežije další okno; prázdný slot neztuhne nikdy; ztuhlý slot se mění jen opravou, kterou model vrátí jako odkaz na segment a rozsah znaků, a kód ověří, že segment přišel až po ztuhnutí; nejasnost je otázka. Řádky mají stabilní `row_id`. Ceny model nevyrábí: vrací `polozka_id` a množství, částky počítá `DocumentTotals`. Balíček `packages/krystalizace` v TypeScriptu padá, ADR 0037 se nahrazuje.
5. **Paměť v Postgresu bez embeddingů.** Tabulka `memories`, vybavování deterministicky podle subjektu a režimu (zákazník nikdy nevidí paměť o řemeslníkovi), `unaccent` + `pg_trgm` pro „zeptej se paměti“. Zařazení paměť vs. pravidlo dělá model přes schéma, kód směruje jen podle polí; sporné = návrh pravidla. Embeddings až fáze 2.
6. **Bezpečnost v kódu.** Obsah zákazníků vstupuje do modelu jen jako `tool_result` v JSON obalu se zdrojem. U mailu, SMS a sdílení projde **karanténní extrakcí** (N3) do strict schématu s `injection_suspected`; u výlohy a telefonu karanténa sériově neběží (latence), stačí allowlist bez peněžních nástrojů a kontrola tvrzení. Příjemci, částky a identifikátory se berou z databáze, nikdy z textu.
7. **Modely pro pilot:** Claude Haiku 5.5 přes Bedrock EU (`eu.` profil ze zdroje `eu-central-1`) pro všechny tahy s `effort: low` a vypnutým přemýšlením (u řemeslníka v rozhovoru totéž, latenci změří spike); Sonnet 5.5 pro pravidlo z věty, ceník z fotky, denní zametač a karanténu mailů. Port je univerzální (K1, 1.7): doména a `model_calls` mají vlastní kanonický formát, tvar API skládají jen překladače Anthropic Messages, OpenAI Responses a Chat Completions z N0a, které používá eval; produkční záložní provider (GPT-6 Luna na Azure Data Zone EU) až podle potřeby (K8). **Rozhodnutí o modelu až po českém evalu na 200 vstupech** (K1).
8. **Eval sada je součást produktu.** Deterministické invarianty (100 %), outcome sada nad seedovanou databází (pass^3), rubriky LLM-soudce jako trend, red-team injekcí v CI. Věty a tabulka peněz z PR #93 jsou první případy krystalizace.
9. **Online aplikace.** Offline fronta padá z definice hotovo, ADR 0038, navrženého ADR 0025 i z #32, #83. Bez signálu mobil ukáže poslední data a „nejsi online“. Odpověď z oznámení bez signálu je přiznaná výjimka: krátké lokální opakování v nativním handleru, pak selhání s oznámením. Telefon jako kanál funguje bez signálu řemeslníka dál.
10. **Dopad na tickety:** 87 otevřených: 41 beze změny, 4 jen Blokováno, 37 přepsat (z toho 3 rozdělit), 5 zavřít; 18 nových (N0a a N0b port modelu, #29 se stává N1, N12 zrušeno, N16 stropy, N17a a N17b provoz). Vlny a kritické cesty počítá skript `docs/fable/system-nad-agentem-vlny.mjs` z tabulky `system-nad-agentem-blokovano.tsv`; výstup s datem je jen v příloze, část 4. N15 (dokumenty) a N17a (worker a scheduler) jdou první.

---

## 1. Agentní jádro: tah parťáka

### 1.1 Pojmy

- **Tah** (`AssistantTurn`): jedna reakce parťáka na podnět (zpráva zákazníka, diktát, otázka řemeslníka, událost Hlídače). Tah má **kroky tahu** (`AssistantTurnStep`: volání modelu, rozhodnutí brány, volání nástroje, návrh, událost). Tah a kroky jsou tabulky `assistant_turns` a `assistant_turn_steps`; z nich jde tah přehrát při ladění, obnovit po pádu a exportovat do eval sady. Nejsou to kroky deníku: **deník** (`assistant_steps`, CONTEXT: Krok) zapisuje jen to, co parťák udělal, navrhl nebo zahodil směrem ven; čtení a vnitřní rozhodnutí do deníku nejdou.
- **Režim** (`AssistantMode`): v jakém kanálu a za koho tah běží. Pět režimů: `tradesman` (rozhovor s řemeslníkem v aplikaci), `customer` (výloha, mail, SMS, sdílená zpráva), `phone` (hovor), `watcher` (Hlídač a zametač na pozadí), `dictation` (živá krystalizace). Režim určuje seznam nástrojů, model a rozpočet, ne osobnost.
- **Brána nástrojů** (`ToolGate`): deterministický kód, který každé volání nástroje převede na jedno z: proveď hned, udělej z toho návrh (oznámení, otázka, schválení), odmítni. Model dostane výsledek vždy jako běžný `tool_result`.
- **Tvrzení** (`Claim`): strukturovaná část odpovědi zákazníkovi, kterou kód umí ověřit proti scénáři (cena z položky, čas ze slotu, šablona, předání), nebo proti diktátu řemeslníka (`tradesman_said`, jen v režimu `tradesman` a vždy ke schválení). Volný text bez tvrzení nesmí obsahovat cenu, termín ani slib.
- **Blok** (`Block`): strukturovaný výsledek krystalizace se sloty (3).

Pojmy Návrh, Krok, Deník, Scénář, Pravidlo, Samostatnost, Pevná hranice, Paměť a Diktát zůstávají z `CONTEXT.md` beze změny.

### 1.2 Jak vzniká kontext

Kontext skládá deterministická funkce `TurnContext::build(Actor, AssistantMode, Subject)`. Model nedostává databázi, dostává vrstvy v pevném pořadí. Doména jen označí, které vrstvy jsou **stabilní prefix** (pro všechny firmy, nebo pro jednu firmu); jak se prefix cachuje (breakpointy, TTL 5 min nebo 1 h) je věc překladače (1.7), protože to umí každý provider jinak (rešerše, část 1, C.1).

| Vrstva | Obsah | Stabilní pro | Kdo ji dělá |
|---|---|---|---|
| 1 Nástroje | definice nástrojů režimu, stabilní pořadí, verzované spolu s promptem jako `agent_version` | všechny firmy | katalog nástrojů (2) |
| 2 Sdílený systém | ústava parťáka („jsem AI“, nikdy nevymýšlí ceny ani termíny, ptá se řemeslníka, ne zákazníka), politika nedůvěryhodného obsahu, formát odpovědí a tvrzení | všechny firmy | soubor v repu, verzovaný |
| 3 Režim | 10–30 řádků: co v tomto kanálu dělat a nedělat, rozpočet (stručnost, jeden nástroj na tah u zákazníka) | všechny firmy | soubor v repu |
| 4 Firma | jméno parťáka, tykání/vykání, oslovení; profil (obor, plátce DPH, pracovní doba); **scénář** jako data (`Script::for(firma, člověk, kanál, teď)` z #28: potvrzené položky ceníku s `id`, volné časy zaměření s `id`, otázky oboru, šablony s `id`); kanonické věty aktivních pravidel a souhrn samostatnosti (jen v `tradesman` a `watcher`) | jedna firma | moduly Scénář, Ceník, Kalendář, Hlídač |
| 5 Subjekt | člověk a jeho role, zakázka a stav, paměť k subjektu podle režimu (4.2), poslední zprávy místnosti jako JSON se zdrojem | ne | `MemoryRecall`, Místnost |
| 6 Vstup | aktuální zpráva, diktát, událost; vždy v `tool_result`-stylu obalu `{source, received_at, body}`, pokud nejde od řemeslníka | ne | adaptér kanálu |

Vrstvy 1–3 jsou identické napříč firmami, vrstva 4 napříč tahy jedné firmy. Identita parťáka (jméno, tykání) je v tomto návrhu ve vrstvě 4, protože se liší po firmách.

### 1.3 Smyčka

```mermaid
flowchart TD
  A[Podnět: zpráva, diktát, událost] --> B[Adaptér kanálu: normalizace, režim, subjekt]
  B --> Q{Mail, SMS, sdílení?}
  Q -- ano --> K[Karanténní extrakce N3: strict JSON, injection_suspected]
  Q -- ne --> C
  K --> C[TurnContext::build]
  C --> R[(assistant_turns: nový tah, vezme všechny nezodpovězené zprávy subjektu)]
  R --> M[Model::reply; text_delta jen řemeslníkovi v aplikaci]
  M --> W[(assistant_turn_steps: odpověď modelu a id záznamu volání uložené před provedením nástrojů)]
  W --> T{tool_call?}
  T -- ne --> F[Bez reply_customer? jedno volání s Prompt.outputSchema = schéma reply_customer]
  F --> O[Invariant u adresáta zákazník: v customer/phone právě jedna zpráva předaná #36, ve watcher nejvýš jedna, reply_customer nebo šablona z kódu; krok do deníku; přišla další zpráva? nový tah]
  T -- ano --> G[ToolGate::decide, rozhodnutí do kroku]
  G -- proveď --> X[Actions::run jako Assistant, klíč = turn_id:krok:index, nebo čtecí dotaz]
  G -- navrhni --> P[Proposals::raise: oznámení / otázka / schválení]
  G -- odmítni --> D[tool_result is_error s důvodem]
  X --> L{Limit kroků režimu?}
  P --> L
  D --> L
  L -- ne --> M
  L -- ano --> O
```

Vlastnosti smyčky:

- **Vlastní tenká smyčka v PHP**, ne framework. Důvody v rešerši (část 1, A.3): stav musí být v našich tabulkách pod RLS, schválení řešíme vlastním agregátem návrhu, `laravel/ai` 1.x je mladé a jeho konverzační tabulky bychom museli dovybavit `company_id`, RLS a výmazem. Port z PR #92 je správný základ; rozšíří se v N0a a N0b (1.7).
- **Obnova po pádu (H3).** Každá odpověď modelu se zapíše jako krok tahu `model_reply` s odkazem na záznam volání (`model_call_id`, port ho vrací, 1.7) a s `tool_call_id` každého volání ještě před tím, než se provede první nástroj. Když se záznam volání zapsat nepovede, volání selže: nástroje se neprovedou, tah selže a job se opakuje; naslepo se neobnovuje. Job, který se po pádu spustí znovu, načte tah, najde poslední uložený krok `model_reply` a pokračuje od něj: nástroje, které už mají krok `tool_result`, přeskočí; nástroje bez výsledku provede a chybějící krok `tool_result` doplní. Model se v obnoveném jobu nevolá, dokud nejsou všechny nástroje poslední odpovědi hotové. **Klíč idempotence nástroje je odvozený `turn_id:krok:index`** (číslo kroku `model_reply` a pořadí volání v odpovědi; po uložení odpovědi je stabilní a nezávisí na providerovi); `tool_call_id` jen páruje výsledek s voláním (1.7). Doménová akce dostane klíč jako `idempotencyKey` a **`Actions::run` při stejném klíči vrátí uložený výsledek** (`Result.replayed`), tak jak to `InvocationLog` už dnes dělá. **Obsah `tool_result` se do kroku neukládá (S-D):** obnovený job nepřestavuje prompt znovu z databáze, ale **složí konverzaci z posledního `model_calls.request` a `response`** (uložený request posledního kroku `model_reply`, kodekem z kanonického tvaru, 1.7), doplní výsledky nástrojů, které už mají krok, a znovu spustí jen nástroje bez výsledku: čtecí nástroje se spustí znovu (jsou deterministické nad aktuálním stavem), u zápisových nástrojů kód text pro model vygeneruje deterministicky z `Result` (replayed nebo ne); rozhodnutí brány se při obnově bere z uloženého kroku `gate_decision`, nerozhoduje se znovu. Text převedený na `reply_customer` bez volání nástroje (invariant) dostane syntetický klíč `turn:{turn_id}:final`. Fronta má `retry_after` delší než timeout tahu (N17a), jinak by Laravel spustil druhý job vedle prvního.
- **Souběh (H4).** Tah běží jako job `RunAssistantTurn` s `WithoutOverlapping("{company}:{subject}")->releaseAfter(…)->expireAfter(…)`, kde `expireAfter` je delší než timeout tahu (zámek nezůstane viset po pádu), a s `retryUntil()` místo pevného počtu pokusů. Druhý podnět pro tentýž subjekt se neztratí, jen počká. Tah na začátku vezme **všechny** nezodpovězené zprávy subjektu a na konci zkontroluje, jestli během tahu nepřišla další; pokud ano, založí nový tah. Telefon a živá krystalizace běží synchronně (hlasová platforma nebo gateway drží spojení), protože latence rozhoduje; souběh tam drží spojení samo. U telefonu je klíč tahu odvozený z `call_id` a pořadí promluvy, aby opakovaný požadavek platformy nevytvořil druhý tah, a **preemptive generation platformy je vypnuté** (tah by jinak běžel na nedokončenou promluvu a jeho nástroje by se nedaly idempotentně zopakovat).
- **Invariant odchozí zprávy (S-A, zúžený):** platí pro tahy, **jejichž adresátem je zákazník**: `customer`, `phone` a `watcher` spuštěný pravidlem s akcí „napiš zákazníkovi“. Takový tah končí **právě jednou zprávou předanou modulu odchozích zpráv (#36); ve `watcher` nejvýš jednou**, ne nutně odeslanou (tiché hodiny, strop zahajovaných zpráv a režim „mluvím jen já“ ji mohou zadržet): buď `reply_customer`, které prošlo kontrolou tvrzení a bránou, nebo šablonou z kódu. Když model skončí bez `reply_customer` (i po čtecím nástroji), kód udělá jedno volání s `Prompt.outputSchema` = schéma `reply_customer` (na modelech 5.5 nejde strukturu vynutit volbou nástroje, výstupním schématem ano); když ani to neprojde kontrolou, je záloha v `customer` a `phone` šablona předání („Tohle vám řekne pan Hájek sám, napíšu mu to.“) a ve `watcher` **šablona pravidla** (`MessageTemplates`), nebo otázka řemeslníkovi, která **žádnou zprávu nepředá** (proto „nejvýš jedna“); nikdy šablona předání. V `tradesman` a v podrežimu `watcher:background` (zametač N9, konsolidace N13) adresát zákazník není, invariant se nevztahuje a záloha je jen otázka řemeslníkovi, nikdy zpráva. Test v N2: žádný tah s adresátem zákazník v `customer`/`phone` bez zprávy předané #36, žádný tah se dvěma, ve `watcher` nejvýš jedna, v `tradesman` a `background` žádná.
- **Strop volání podle režimu:** zákazník a telefon 5 volání nástrojů (dvě čtení + `hold_survey` + `reply_customer` + jedno opakování po kontrole), řemeslník 8, Hlídač 3, `watcher:background` vlastní strop z N9 (zametač čte víc, navrhuje jen), krystalizace 1. Po stropu se tah ukončí zálohou podle režimu (viz invariant): `customer`/`phone` šablona předání a otázka řemeslníkovi, `watcher` šablona pravidla nebo otázka, `tradesman` a `background` bez zprávy, jen otázka. Nikdy nekonečná smyčka.
- **Jeden nástroj na odpověď modelu** v režimech zákazníka (`Prompt.parallelToolCalls = false`, 1.7): jednodušší audit, žádné dvě zprávy z jedné odpovědi.
- **Výsledek nástroje je vždy instruktivní text**, i při odmítnutí: „Tahle částka je mimo ceník, vznikla otázka řemeslníkovi #123. Zákazníkovi řekni, že přesnou cenu potvrdí pan Hájek.“ Model se nemusí učit hranice, dozví se je.
- **Latence (H7, V1):** v `customer` (výloha) a `phone` sériová karanténa neběží; stačí allowlist bez peněžních nástrojů (1.4) a kontrola tvrzení (2.2). Karanténa běží sériově u mailu, SMS a sdílené zprávy (není spěch) a volitelně souběžně u výlohy jako signál do kroku tahu, ne jako brána. **Zákazníkovi se nestreamují tokeny**: ve výloze gateway ukáže „píše…“ a celou zprávu doručí až po kontrole tvrzení; stream `text_delta` existuje jen pro řemeslníka v aplikaci a pro diktát. Cíl pro výlohu je proto celá zpráva do 3 s (tah + kontrolní volání), změří #18 a N8 **(ověřit)**. V `tradesman` se přemýšlení vypne a `effort: low` stejně jako u telefonu; jestli to stačí na kvalitu odpovědí řemeslníkovi, změří tytéž spiky **(ověřit)**.
- **Text mimo nástroj (V1):** v `customer`, `phone` a `watcher` vede k zákazníkovi jen `reply_customer` nebo šablona z kódu. Text, který model vrátí mimo nástroj, kód zahodí a zapíše do kroku tahu; na konci tahu bez `reply_customer` platí invariant výše (jedno volání s výstupním schématem, pak záloha podle režimu).

### 1.4 Kdy jedná sám, kdy navrhne, kdy se zeptá

O tom rozhoduje brána, ne model. Vstupy brány: nástroj a jeho třída rizika (2.1), režim, aktér, výsledek scénáře (`Script`), samostatnost pro druh práce a rozsah (`autonomy_settings`), pevné hranice (`HardLimit` v `Actions::run`).

| Třída nástroje | Příklady | `tradesman` | `customer`, `phone` | `watcher` |
|---|---|---|---|---|
| čtení | hledej člověka, volné časy, stav zakázky, paměť, ceník | hned | hned (jen subjekt) | hned |
| zápis bez dopadu ven | zapamatuj, přidej do zápisníku, založ člověka, poznámka k zakázce | hned, krok do deníku | jen poznámka k subjektu a návrh paměti „od zákazníka“ (4.1) | hned |
| ven k zákazníkovi, ve scénáři | `reply_customer` s tvrzeními ověřenými scénářem, podrž zaměření, potvrzení termínu, urgence podle šablony | `reply_customer` s tvrzením `tradesman_said` = **vždy schválení** (#43: zákazník dostane jen schválenou zprávu); přímé „píšu sám“ agenta obchází | **podle samostatnosti**: `ask` → schválení, `do_and_tell` → odesláno + oznámení (okno na vrácení jen u mailu a SMS; živý chat a hovor ho nemají), `alone` → odesláno | **Hlídač (V-A):** buď čistá šablona z kódu bez modelu (`MessageTemplates::render(template_id, claims)`; upomínky #53, potvrzení termínu #56, nabídka termínů #41 ve výchozím stavu), nebo `reply_customer` s tvrzeními pod bránou **podle samostatnosti pro druh práce a rozsah (#58)**, když pravidlo chce text od modelu („učesaná“ urgence); v obou případech nejvýš jedna zpráva na spuštění pravidla |
| ven k zákazníkovi, mimo scénář | sleva, reklamace, termín práce, slib, tvrzení bez opory (tvrzení `handoff` v `reply_customer`; samostatný nástroj předání není) | otázka řemeslníkovi s volbami | **vždy** „předám řemeslníkovi“ + otázka | otázka |
| peníze a nevratné | vystav doklad, dobropis, cena mimo ceník, změna ceníku, smazání, storno, eskalace dluhu | schválení s podpisem | odmítnuto (nástroj v režimu není) | schválení s podpisem |
| otázka řemeslníkovi | `ask_tradesman(question, options)` | otázka v rozhovoru | otázka (zákazník dostane „ozvu se“) | otázka |

Dvě pojistky navíc: tiché hodiny a režim „mluvím jen já“ kontroluje modul odchozích zpráv před odesláním (#36), ne brána; pevné hranice v `Actions::run` platí i pro akci, kterou brána pustila. **Strop zpráv zákazníkovi** (#36: „čtvrtá zpráva parťáka témuž zákazníkovi za den → odmítnuto“) nesmí ukončit živý chat ve výloze nebo hovor po třech odpovědích: v návrhu se strop počítá jen na zprávy, které **parťák zahajuje** (Hlídač, urgence, připomínky), ne na odpovědi v otevřeném rozhovoru; zprávy na pokyn řemeslníka („napiš mu…“, #43) se do stropu nepočítají. Rozliší je původ zprávy v #36 (`initiated_by: assistant | tradesman | reply`; vyplní ho N2, `tradesman` #43) a strop počítá jen `assistant`. Strop 3 témuž zákazníkovi za den a denní strop 40 tahů na zákazníka (1.6) potvrdil zakladatel (K10).

### 1.5 Jeden agent, pět režimů

| Režim | Vstup | Karanténa | Výstup | Nástroje navíc | Model a rozpočet |
|---|---|---|---|---|---|
| `tradesman` | text nebo přepis diktátu v rozhovoru, odpověď na návrh | ne (řemeslník je důvěryhodný) | text (stream do aplikace), bloky (den, nabídka, faktura, výměra), návrhy | všechny čtecí, zápisník, paměť (`remember`, `propose_rule`, `search_memory`), návrhy, `ask_tradesman`, **`reply_customer` s tvrzením `tradesman_said`** (vždy schválení) | Haiku 5.5, `effort: low`, `thinking: off` **(ověřit kvalitu)**; cíl 2 s do první věty |
| `customer` | zpráva z výlohy (bez karantény), mailu, SMS, sdílení (po karanténě) | mail, SMS, sdílení sériově; výloha volitelně souběžně jako signál | zpráva do místnosti (přes #36) jen přes `reply_customer` (předání je tvrzení `handoff`), návrhy řemeslníkovi | `reply_customer`, `hold_survey`, `note_from_customer`, čtení subjektu | Haiku 5.5, `effort: low`, `thinking: off`; výloha dostane celou zprávu po kontrole, mezitím „píše…“; cíl 3 s |
| `phone` | dokončená promluva z hlasové platformy (ADR 0036; preemptive generation vypnuté) | ne | **celé `reply_customer` najednou** (telefonní varianta schématu s polem `control`: `transfer_to_tradesman`, `take_message`, `hang_up`, nebo `null`), kontrola tvrzení před vyslovením, mezitím přemosťovací fráze z kódu | jako `customer` (bez dalších nástrojů; řízení hovoru je pole `control`, ne nástroj) | Haiku 5.5, `effort: low`, `thinking: off`, `max_tokens` malý; věty s cenou nebo časem z kódu, čísla v telefonní podobě |
| `watcher` | událost nebo čas + pravidlo (ADR 0032) | ne | akce „napiš zákazníkovi“: šablona z kódu, nebo `reply_customer` pod bránou podle samostatnosti pro druh práce (#58); podrežim `background` (zametač, konsolidace): jen návrhy, žádná zpráva | `reply_customer`, `propose_*` a čtení | Haiku 5.5 pro texty; Sonnet 5.5 pro zametač a konsolidaci paměti jednou denně (Batch API na Bedrocku není, běží v noci z fronty) |
| `dictation` | okno finálních segmentů + předchozí blok | ne | seznam změn slotů (strict JSON podle druhu věty) | žádné | Haiku 5.5, `effort: low`, `thinking: off`; finální průchod `effort: medium` |

Hlídač zůstává deterministický (ADR 0032): pravidla vyhodnocuje čistá funkce, model jen píše text zprávy a zametač navrhuje.

### 1.6 Volba modelů, latence a cena

Z rešerše (část 2): žádný provider nepublikuje kvalitu češtiny, TTFT Haiku 5.5 bez přemýšlení není publikované, Anthropic přímo nemá EU rezidenci (jen Bedrock geo profil nebo Google Cloud `eu`). Proto:

- **Pilot:** Claude Haiku 5.5 na Bedrocku, geo profil `eu.anthropic.claude-haiku-5-5` ze zdroje `eu-central-1` (z Londýna nebo Curychu by profil zahrnul UK a CH). Sonnet 5.5 pro čtyři úlohy: pravidlo z věty (#57), ceník z fotky (#63), zametač, karanténa mailů. Opus ne (nejde vypnout přemýšlení, dvojnásobná cena Sonnetu).
- **Záloha:** GPT-6 Luna na Azure Data Zone EU (`swedencentral` nebo `germanywestcentral`). Překladač a produkční nasazení v 1.7 (K8).
- **Latence:** telefon: přemosťovací fráze z kódu do 0,5 s od konce promluvy, celé `reply_customer` po kontrole do 1,5 s (medián); mechanismus fráze určí #18. Výloha celá zpráva do 3 s (tah + kontrolní volání, bez streamu zákazníkovi), aplikace 2 s do první věty. Krystalizace: přepis živě, změny slotů do 1 s po okně. Všechno **(ověřit)** ve spiku #18 z EU VM.
- **Velikost vrstvy 4:** u pilotní firmy z #99 (206 lidí, 309 položek ceníku) by celý ceník a lidé v promptu měli přes 10 000 tokenů, ne 2 500. Proto vrstva 4 nese ceník a lidi jen do **2 500 tokenů** (typická pilotní firma se vejde); nad limit jdou do promptu jen položky a lidé relevantní k subjektu (scénář je vybere podle místnosti a zakázky) a zbytek je dostupný nástroji `search_price_items` a `find_person` (trigram). Cache čtení 10 000 tokenů by stálo 0,11 USD na tisíc tahů, zápis 1h cache 0,0022 USD na hodinu aktivity; není to drahé, ale prompt s 300 položkami je horší pro model i pro kontrolu tvrzení.
- **Cena na firmu a měsíc** (Haiku 5.5 + Sonnet 5.5 na Bedrocku EU s přirážkou 10 %, ceny ověřené 2. 11. 2026: Haiku 0,10 / 0,50 USD, cache čtení 0,01, Sonnet 2 / 10 USD, cache čtení 0,10; kurz ČNB 30. 10. 2026 **21,8 Kč/USD**; rešerše, část 2, počítala konzervativně s 23,5):

  | Položka | Předpoklad | USD | Kč |
  |---|---|---|---|
  | Rozhovory se zákazníky, řemeslníkem a texty Hlídače | 1 400 tahů, 0,92 M necachovaných + 3,08 M cachovaných vstupních tokenů, 0,29 M výstupních, 5 % eskalací na Sonnet (rešerše část 2, §10 A) | 0,93 | 20 |
  | Kontrolní volání tvrzení | ≈ 390 odpovědí zákazníkům (90 výloha, mail, SMS + 300 telefon) × (1 500 necachovaných + 2 500 cachovaných vstupních, 20 výstupních) | 0,08 | 2 |
  | Karanténa mailu, SMS a sdílení | 20 zpráv × Sonnet (2 000 vstup, 150 výstup) | 0,12 | 3 |
  | Živá krystalizace | 100 diktátů po 30 s: ≈ 8 oken × 0,00015 USD (2 500 cachovaných + ≈ 700 necachovaných vstupních, ≈ 80 výstupních, bez přemýšlení) + finální průchod 0,0004 USD | 0,16 | 3 |
  | Zametač | 22 dní × Sonnet (4 000 vstup, 300 výstup), z fronty v noci | 0,27 | 6 |
  | Noční konsolidace paměti | 22 dní × Sonnet (6 000 vstup, 400 výstup) | 0,39 | 9 |
  | Zápis 1h cache vrstvy 4 | 8 obnovení denně × 22 dní × 2 500 tokenů × 0,22 USD/M | 0,10 | 2 |
  | **Celkem typická firma** | | **≈ 2,05** | **≈ 45 Kč** |

  Firma s vrstvou 4 na limitu a dvojnásobným provozem zůstává pod 100 Kč. **Extrémní diktování** 60 min denně s vlastními stropy (diktát nejvýš 3 min a 40 oken, tedy 20 diktátů denně, 440 měsíčně): 440 × (40 × 0,00018 + 0,0008) ≈ 3,5 USD ≈ **77 Kč** LLM; k tomu přepis 1 320 min × 0,009 USD ≈ 12 USD ≈ 260 Kč, který převažuje a do stropu LLM nepatří (je v ceně minut, K6). S Lunou nebo Mistralem je celek o 20–40 % nižší (rešerše část 2).
- **Telefon bez LLM:** LiveKit Cloud **plán Ship 50 USD/měs.** (ověřeno 2. 11. 2026 na livekit.com/pricing): „agent session minutes“ (5 000, pak 0,01 USD/min) platí jen pro agenta hostovaného v LiveKit Cloud; **náš worker na VPS platí WebRTC minuty** (150 000 v ceně, pak 0,0005 USD/min) a **SIP minuty** (5 000, pak 0,004 USD/min); self-hosted agenti navíc platí za požadavek **turn detection (EOT) 0,50 USD/1 000** a **adaptive interruption 1,20 USD/1 000** po vývojářském přídělu (pro cloud-hosted zdarma). Při 10 pilotních firmách je paušál ≈ 110 Kč na firmu a měsíc, minuty pilotu se vejdou a turn detection při ~20 požadavcích na hovor a 200 hovorech měsíčně je ≈ 2 USD; přesně změří #18. K tomu Telnyx + Deepgram + Azure TTS ≈ 0,5–0,8 Kč/min. Plán Scale s pinningem médií 500 USD/měs. ≈ 1 100 Kč na firmu. Hostované US platformy ≈ 2 Kč/min bez paušálu. Varianty v K3. LLM není položka, která rozhoduje; rozhoduje čeština a latence.
- **Stropy a degradace (K6, vlastník N16):** měkký limit **100 Kč** LLM na firmu a kalendářní měsíc, tvrdý **300 Kč**; denní strop tahů na zákazníka **40** (K10): telefonní hovor se počítá jako jeden tah (tahy uvnitř hovoru ne) a po dosažení stropu dostane zákazník šablonu předání bez volání modelu, takže invariant „právě jedna zpráva“ platí dál. Útrata se nepočítá z `model_calls` (mají retenci 30 dní a výmaz), ale z vlastního **agregátu útraty firmy po dnech** (`company_spend_days`), který zapisuje `ModelCall::record` v téže transakci; agregát nepodléhá retenci ani výmazu z #73 (obsahuje jen čísla). Volání bez ceny (model mimo ceník) se započte konzervativním odhadem (cena Sonnetu) a vyvolá alarm provozovateli. Nad měkkým stropem kód automaticky degraduje v pořadí: živá krystalizace → jen finální průchod po domluvení; zametač a konsolidace paměti vypnuty; nad tvrdým stropem **úsporný režim** (`companies.mode = reduced` s důvodem `hard_cap`, stejný přepínač jako po konci zkušebního období s důvodem `trial_end`; vlastní ho N16, #82 ho jen nastavuje a zobrazuje). Oznámení: firmě v rozhovoru jednou větou při 80 % a při každém stropu, provozovateli (zakladateli) alarmem při tvrdém stropu a při volání bez ceny.

### 1.7 Port neutrální vůči providerovi

`App\Domain\Ai` zůstává jediné místo, kde se mluví s modelem. Pilot běží na Haiku 5.5 přes Bedrock, ale systém nesmí držet tvar odpovědi Anthropic, aby přechod na OpenAI nepřepsal obnovu tahů, historii ani eval (K1).

**Dnešní stav (PR #92).** Neutrální jsou jen názvy typů. `toArray()` u `Text`, `ToolCall`, `ToolResult`, `Tool`, `Message`, `Prompt`, `Reply` a `OpaqueBlock` a `jsonSerialize()` u `Tool`, `ToolCall` a `OpaqueBlock` skládají tvar Messages API (`tool_use`, `tool_result` s `tool_use_id`, `input_schema`) a `BedrockModel` je přes `jsonSerialize` posílá do SDK. `StopReason` má hodnoty Anthropic (`tool_use`, `stop_sequence`, `pause_turn`, `refusal`, `model_context_window_exceeded`). `effort` jde z konfigurace do konstruktoru `BedrockModel` (`AiServiceProvider`), mimo `Prompt`. `model_calls.request` a `response` ukládají `Prompt::toArray()` a `Reply::toArray()`, tedy tvar Messages API. `RecordingModel` id záznamu nevrací a `ModelCall::record` je best-effort na samostatném spojení. Eval YAML a `EvalCase` čtou `input_schema` a důvody zastavení Anthropic. Adaptér leží přímo v `Ai\Internal`.

**Cíl N0a (formát, kodek, překladače, záznam):**

- **Doména = typy, `model_calls` = jejich kanonická serializace**, žádná paralelní reprezentace. Jeden kodek v `Ai` (`toCanonical`/`fromCanonical`) slouží záznamu, obnově tahu (1.3) i exportu do eval sady. Bloky `kind: text | tool_call | tool_result | image | opaque`, nástroj s `parameters_schema`, doménový `StopReason`; kanonický request nese všechna pole `Promptu` (N0b níže). Kodek drží surový JSON (`inputJson` volání, schéma, `OpaqueBlock`), aby `{}` zůstalo objektem; test tam a zpět to ověří. Verze je klíč `format_version` v JSON `request` i `response`; obnova, admin pohled a eval export řádek s jinou verzí přeskočí se zápisem varování, nespadnou. Staré řádky se nemigrují (retence 30 dní, v produkci nic).
- **Doménové třídy nemají tvar providera:** `toArray`/`jsonSerialize` ve tvaru Messages API mizí. Adaptér se dělí na **překladač** (čistý: `Prompt` → request API, odpověď a stream → `Reply` a události; surový `inputJson` zachová) a **transport** (HTTP nebo SDK, autentizace). Překladače leží v `Ai\Internal\<Formát>\`: Anthropic Messages (dnešní `BedrockModel` a `BedrockStream` se přesunou do `Ai\Internal\Bedrock\`), OpenAI **Responses API** (Azure; Responses kvůli zpětnému posílání reasoning položek) a Chat Completions (Mistral). Používá je eval N8; **produkční záložní provider** (konfigurace, failover, nasazení v Azure) až podle potřeby (K8).
- **Tvar rozhovoru je doménový invariant**, ověřený při sestavení `Promptu`: zpráva výsledků obsahuje právě výsledky všech volání předchozí odpovědi, v jejich pořadí, bez textu.
- **`tool_call_id`** vydává provider a slouží jen k párování výsledku s voláním; překladač ho smí přemapovat (Mistral chce 9 znaků). Klíčem idempotence není (1.3).
- **`StopReason`** je doménový: `end_turn`, `tool_call`, `max_tokens`, `refused`, `context_exceeded`, `unknown`. Překladač mapuje hodnoty providera: `stop_sequence` → `end_turn`, `pause_turn` → `unknown` (serverové nástroje nepoužíváme), neznámé → `unknown`.
- **`OpaqueBlock`** nese formát API (`anthropic-messages`, `openai-responses`) a model; překladač ho do requestu vrátí jen při shodě formátu i modelu, jinak ho vynechá (i při failoveru Sonnet → Haiku). Jeho obsah je jediná část `model_calls` ve tvaru providera.
- **`image`:** typ média a odkaz do úložiště; obrázek načte až překladač, do `model_calls` jde jen odkaz a hash, ne base64 (retence, výmaz #73, velikost).
- **`Usage`** zůstává čtyřmi čísly (cache mimo vstupní tokeny); překladač převede sémantiku providera (OpenAI počítá cache čtení do vstupních tokenů a reasoning tokeny do výstupních).
- **Záznam volání vrací id**, krok `model_reply` na něj odkazuje (1.3). Pro účel `tah` je selhání zápisu záznamu selháním volání (tah selže před provedením nástrojů a opakuje se); pro ostatní účely zůstává zápis best-effort.
- **Kontraktový test:** skutečné překladače Anthropic Messages a OpenAI Responses nad nahranými daty z API (SSE a JSON fixtures jako v `BedrockAdapterTest`), podvržený je jen transport. Sada: text, volání nástroje s `{}` ve vstupu, výsledek, chyba nástroje, neprůhledný blok, obrázek, stream; kanonický výsledek je pro oba formáty shodný (kromě obsahu `OpaqueBlock`) a projde kodekem tam a zpět.
- **Architektonický test:** klíče providera (`tool_use`, `tool_use_id`, `input_schema`, `cache_control`, `output_config`, `disable_parallel_tool_use`, `input_json_delta`, `tool_calls`, `function_call`) se v `app/` vyskytují jen v `Ai\Internal\<Formát>\`. Eval YAML a `EvalCase` přejdou na `parameters_schema` a doménové důvody zastavení; #30 a N5 píšou případy v kanonickém tvaru.

**Cíl N0b (pole `Promptu`, stream, rozpočet schémat):**

- `Tool.strict`, `Prompt.outputSchema`, `Prompt.effort` (z konfigurace do `Promptu`), `Prompt.thinking` (`off | minimal | adaptive`; `minimal` = nejméně, co model dovolí; překladač mapuje podle modelu: Haiku 5.5 přemýšlení vypne, Sonnet 5.5 přemýšlí jen mezi voláními nástrojů a `off` neumí, Opus 5.5 umí jen `adaptive`; kombinaci mimo možnosti modelu odmítne při startu, ne za běhu), `Prompt.parallelToolCalls` (v režimech zákazníka `false`, 1.3) a označení **stabilního prefixu** (které segmenty systému a nástrojů jsou neměnné napříč tahy; TTL ani breakpointy doména nezná). Překladač Anthropic je převede na `strict`, `output_config`, `thinking`, `cache_control` a `disable_parallel_tool_use`, překladač OpenAI Responses na `strict`, `text.format`, `reasoning` a `parallel_tool_calls`. **Strict u OpenAI vyžaduje vypnutá paralelní volání:** překladač je vypne, kdykoli je v requestu strict nástroj.
- **Stream jako události:** `Model::reply(Prompt, ?Closure $onText)` se mění na `reply(Prompt, ?Closure $onEvent)`, kde příjemce dostává `text_delta`; `tool_call_start` (`tool_call_id`, `index`, `name`); `tool_call_delta` (`index`, kousek JSON vstupu); `tool_call_end` (`index`); `done`; `error`. Překladač skládá kousky podle `index`, protože OpenAI posílá ID a jméno jen v prvním kousku. Tah přidává `block`, `proposal`, `message` a `typing`; je to jeden slovník s gateway (#24). `text_delta` dostává jen aplikace řemeslníka (hlasová platforma jen v záložní streamované variantě z #18); výloha dostává `typing` a pak celou `message` po kontrole tvrzení.
- **Rozpočet schémat na request (H5)** platí v průniku providerů. Anthropic limituje 20 strict nástrojů, 24 volitelných parametrů a 16 parametrů s union typem (`anyOf`, `["string","null"]`) dohromady napříč strict schématy requestu (ověřeno 2. 11. 2026); OpenAI strict chce všechny vlastnosti v `required` a volitelnost jen jako union s `null`. V průniku tedy **žádný volitelný parametr** a každé nullable pole je union. Strict jsou jen nástroje, kde na vstupu závisí peníze nebo odeslání (`reply_customer`, `hold_survey`, `propose_*`), a výstupní schémata; ostatní nástroje nejsou strict a vstup se validuje lokálně. Rozpočet na request: nejvýš 12 strict nástrojů, 0 volitelných a 10 union parametrů. Test spočítá rozpočet pro každý režim z katalogu a pro každé schéma bloku (nullable pole jako union, volitelný parametr je chyba) a selže při překročení; konkrétní režimy spočítá N2 (`reply_customer` sám má 7–8 unionů).
- Schémata se píší v **průniku omezení** Anthropic a OpenAI: `additionalProperties: false`, bez rekurze, bez `minimum/maximum/minLength`; číselné a délkové kontroly dělá PHP po parsování. Odpověď se vždy validuje lokálně, i když provider slibuje strict.
- Prompty jsou čistý text bez provider-specifického značkování; rozdíly v chování se řeší evalem.
- Failover: nejdřív degradace modelu v téže platformě (Sonnet → Haiku), teprve pak jiná platforma (cache se ztratí; až s produkčním záložním providerem, K8). Na 429 se spend limitem se neretryuje, alarmuje se.

---

## 2. Nástroje

### 2.1 Co je nástroj

Nástroj je jedna ze dvou věcí: **čtecí dotaz** (modul vystaví funkci, která vrátí jen to, co by uživatel viděl; v režimu zákazníka jen data subjektu) nebo **doménová akce přes `Actions::run` s aktérem `Actor::assistant(companyId)`**. Nic jiného. Žádný nástroj nemá vlastní přístup k databázi; architektonický test to hlídá stejně jako dnes zápis mimo akce.

Katalog nástrojů (`App\Domain\Assistant\Tools`) je PHP třída na nástroj: `name`, `description` (s příklady a hranicemi), `inputSchema`, `strict`, `modes`, `handle(args, TurnContext): ToolOutcome`. **Třída rizika se neuvádí ručně, odvozuje se z typu akce (M9):** akce implementující `RequiresSignature` → `money_or_irreversible`; akce označená **statickým markerem `ForbiddenForAssistant`** (nebo vrácená z `HardLimit::forbids(): list<class-string>`; S-E, protože `HardLimit::check` je jen runtime a architektonický test potřebuje seznam dopředu) → není v režimech zákazníka vůbec; akce odesílající zprávu ven → `outbound` (ve scénáři nebo mimo podle tvrzení); akce bez vedlejšího účinku ven → `write_internal`; dotaz → `read`. Test ověří, že odvozená třída odpovídá tabulce brány, že každý nástroj v `customer` a `phone` má třídu `read` nebo `outbound`, s výslovným allowlistem pro `write_internal` (`note_from_customer`; vzkaz z telefonu zapisuje kód po hodnotě `control = take_message`, ne nástroj), a že statická deklarace souhlasí s runtime `HardLimit::check` (každá akce z `forbids()` je za aktéra Assistant odmítnuta). Pevné hranice dnes v kódu neexistují (`Actions` má jen rozhraní `HardLimit`); N2 je přidá: parťák nevystaví doklad, nepotvrdí termín za řemeslníka, nepotvrdí platbu, nedá slevu, nezmění ceník, pravidlo, samostatnost ani přístupy, nesmaže; zákazník přes odkaz nezmění pravidla, ceník ani data jiného člověka.

Verzování: sada nástrojů a prompt jsou jeden `agent_version` (git hash + číslo); mění se spolu, stabilní pořadí; breaking změna schématu = nový název s přechodným obdobím; návrh uložený v databázi nese `agent_version`. MCP se interně nepoužívá; navržené ADR 0028 se označí jako **nepřijaté** (vystavení nástrojů cizím klientům je po pilotu nové rozhodnutí).

### 2.2 Odpověď zákazníkovi je tvrzení, ne text (H1)

Nástroj `reply_customer` nenese jen volný text. Nese:

```
reply_customer {
  template_id: string | null        // šablona potvrzení, urgence, předání ze scénáře
  claims: [ { kind: 'price', price_item_id, quantity: number | null }
          | { kind: 'slot', slot_id }
          | { kind: 'appointment', appointment_id }
          | { kind: 'handoff', topic_kind: 'discount' | 'complaint' | 'work_date' | 'other',
              requested_discount_bp: number | null, quote_id: string | null }
          | { kind: 'info', topic_id }                      // odpověď z otázek oboru nebo profilu
          | { kind: 'invoice', invoice_id }                 // kód doplní částku, splatnost a VS z vystaveného dokladu
          | { kind: 'quote', quote_id }                     // kód doplní částku a platnost nabídky
          | { kind: 'tradesman_said', conversation_entry_id | segment_id } ]  // jen tradesman (#43)
  corrects_message_id: string | null  // oprava dřívější zprávy (#84), vždy schválení
  text: string                        // volný text s místy {claim:1}, {claim:2}
  control: 'transfer_to_tradesman' | 'take_message' | 'hang_up' | null   // jen telefonní varianta schématu
}
```

Telefonní varianta schématu má navíc pole `control` (enum s `null`, tedy jeden union parametr navíc; rozpočet schémat 1.7 ho počítá). Řízení hovoru tak není nástroj: worker po `wait_for_playout()` provede jen řízení hovoru (přepojení odchozím SIP legem s `destination_country`, zavěšení); vzkaz u `take_message` zapíše Laravel v tomtéž tahu (viz Telefon níže).

Oslovení zákazníka ve **vokativu** je uložené pole u člověka (`persons.vocative`): navrhne ho agent při prvním kontaktu, řemeslník potvrdí; bez potvrzeného pole používají šablony neutrální pozdrav („Dobrý den“). Tón šablon firmy (tykání, „připomínka“ místo „upomínka“, vize 4.3) převádí model **jednorázově** při vzniku šablony a řemeslník výsledek schválí (#56); za běhu už model do šablony nezasahuje.

Kontrakt zástupných míst: každé `{claim:n}` má tvrzení a každé tvrzení je v textu použité, jinak nástroj vrátí `is_error`; kód doplní frázi **i s předložkou** („od 350 Kč za m²“, „ve čtvrtek 14:00“), takže model nepíše kolem čísla gramatiku, kterou by rozbil. Kód ověří každé tvrzení proti `Script`: položka je potvrzená, slot je volný a druhu zaměření, šablona existuje, téma je ve scénáři; u `info` dostane kontrolní volání rozepsaný obsah tématu, ne jen `topic_id`. Částky a časy **do textu doplní kód** (orientační rozpětí z potvrzených položek, slovo „orientačně“, čas slotu ve formátu firmy); model je nevypisuje. Tvrzení `handoff` (sleva, reklamace, termín práce) brána převede na otázku řemeslníkovi s volbami, které skládá kód (#64: částky po slevě 10 % a 5 % a „bez slevy“ z `requested_discount_bp` a `quote_id`).

**Diktát řemeslníka (V2):** když řemeslník v místnosti diktuje („řekni jí, že přijedu v úterý v devět a bude to tak pět tisíc“), model v režimu `tradesman` zavolá `reply_customer` s tvrzením `tradesman_said`, které odkazuje na záznam rozhovoru nebo segment diktátu. Kontrolní volání porovnává text zprávy **s diktátem**, ne se scénářem (ptá se, jestli zpráva říká něco, co řemeslník neřekl), a zpráva jde **vždy ke schválení** (#43). Oprava dřívější zprávy (`corrects_message_id`, #84) jde vždy ke schválení také.

**Hlídač (V-A):** urgence, upomínky a potvrzení termínů jdou k zákazníkovi stejnou cestou. Výchozí je **šablona z kódu** bez modelu: `MessageTemplates::render(template_id, claims)` doplní částku, splatnost a VS z tvrzení `invoice`, čas z `appointment` nebo `slot`; šablony jsou data firmy (#56, tón je pravidlo řemeslníka, vize 4.3) a nepotřebují kontrolu, protože v nich model nic nenapsal. Když pravidlo chce text od modelu (osobnější urgence), Hlídač zavolá tah v režimu `watcher` a ten použije `reply_customer` s tvrzeními pod bránou **podle samostatnosti pro druh práce** (#58, `ask` / `do_and_tell` / `alone`, s rozsahem), s kontrolou jako v každém jiném režimu. Důvod: jedna cesta ven znamená jeden audit a jeden eval; šablona bez modelu je zároveň nejlevnější a pro upomínky (#53: „nikoho neobviňuje, počítá s tím, že už je zaplaceno“) nejbezpečnější.

Volný text ověřit kódem nejde (to by byl parser). Proto po sestavení zprávy proběhne **kontrolní volání modelu** (Haiku, strict výstup `{unsupported_claims: bool, found: [...]}`) s otázkou, jestli text obsahuje cenu, termín, slevu, slib nebo tvrzení o dostupnosti, které není v seznamu tvrzení. Při nálezu se zpráva nepředá dál, model dostane `tool_result` s důvodem a smí to zkusit jednou znovu; pak záloha podle režimu (viz invariant v 1.3): `customer`/`phone` šablona předání, `watcher` šablona pravidla nebo otázka, `tradesman` a `background` bez zprávy, jen otázka. **Zpráva jde dál (předání modulu #36) až po kontrole** (V1): ve výloze gateway mezitím ukazuje „píše…“.

**Telefon (V-B):** v `phone` nejsou tahy bez nástroje (každý končí `reply_customer`), takže se nestreamuje volný text. Rozhodnutí: **celé `reply_customer` najednou, kontrola tvrzení před vyslovením, mezitím přemosťovací fráze z kódu** („Moment, podívám se.“); mechanismus fráze určí #18 (kandidáti: první `yield` z vlastního `llm_node`, `session.say` v `on_user_turn_completed`, `BackgroundAudioPlayer`), měřicí bod je pořadí fráze a odpovědi. Žádná dodatečná kontrola a žádná opravná věta pak nejsou potřeba; #18 změří, jestli se tah + kontrolní volání vejde do rozpočtu (cíl medián 1,5 s od konce promluvy do prvního slova odpovědi, fráze do 0,5 s). **Záloha**, pokud se nevejde: streamovat argument `text` uvnitř `reply_customer` (ve schématu musí `claims` předcházet `text`; vstup nástroje přichází jako `tool_call_delta` po klíčích v pořadí schématu, u Anthropic podle rešerše i přes Bedrock, část 1, C.1 a část 4, oddíl 6 **(ověřit na Bedrocku ve spiku #18 a u kandidátů v N8)**), kontrola běží souběžně nad tvrzeními a text se vyslovuje po větách; opravná věta („Omlouvám se, tohle vám potvrdí pan Hájek.“) zazní jen v této záloze, a to hned po větě, ve které kontrola našla tvrzení bez opory, se zápisem kroku. Věty s cenou a časem renderuje kód z tvrzení v **telefonní podobě** (částky a časy slovy nebo v 1. pádě, případně SSML `<say-as>`) jako text v téže odpovědi, model je nevyslovuje. Řízení hovoru je pole `control` v telefonní variantě schématu (výše); worker příkaz provede po `wait_for_playout()`; platforma sama nástroje nevolá (ADR 0036). **`control = take_message`:** vzkaz zapíše Laravel **v tomtéž tahu** přes `Actions::run` (zpráva do místnosti s kanálem `phone`, autor zákazník; obsah = `request_summary` z promluv hovoru + telefonní číslo + čas, nikdy volný text modelu) s klíčem tahu, worker jen řídí hovor (vysloví text a zavěsí). Když `reply_customer` neprojde kontrolou, **`control` se zahodí spolu s ním** a platí záloha režimu: šablona předání se vysloví a hovor pokračuje; teprve `reply_customer`, které kontrolou projde, nebo šablona předání po vyčerpání pokusů, smí nést `hang_up` nebo `transfer_to_tradesman`. Přepojení je odchozí SIP leg s `destination_country` `fr` nebo `de`; při výpadku regionu může hovor vzniknout mimo EU, což je riziko varianty K3 (a) i (b) a #18 ho měří.

**Zbytkové riziko** (do ADR 0041): kontrolní model může tvrzení přehlédnout; v telefonní záloze se streamovaným textem je kontrola až po vyslovení věty. Mírní ho: eval sada tvrzení a red-team (6), stopa v deníku, okno na vrácení u mailu a SMS (ADR 0038; živý chat a hovor ho nemají), a to, že závazek (doklad, schválená nabídka, potvrzený termín) vzniká jen akcí řemeslníka. Co zákazník od parťáka slyší bez opory, je omyl, který jde opravit kompenzační zprávou (#84), ne závazek.

### 2.3 Jak brána a pevné hranice zastaví nástroj

1. **Brána** (`ToolGate::decide`): nástroj není v režimu → `is_error`; třída `money_or_irreversible` → vždy návrh typu schválení s `requires_signature = true`; `outbound` → tvrzení ověřená scénářem (2.2), pak samostatnost rozhodne hned/oznámení/schválení; tvrzení mimo scénář → návrh typu otázka a zákazníkovi věta o předání; `ask` → návrh typu otázka. Rozhodnutí brány je krok tahu.
2. **`Actions::run`**: i když brána řekla „proveď“, akce projde `HardLimit::check(Actor, Action)`, kontrolou podpisu u `RequiresSignature`, idempotencí (klíč `turn_id:krok:index`, 1.3; stejný klíč vrátí uložený výsledek) a RLS s příznakem akce. Odmítnutí se zapíše do `action_invocations` jako `rejected_hard_limit`, což je v deníku „zahodil“.
3. **Odchozí zpráva** (#36): tiché hodiny, strop zahajovaných zpráv, režim „mluvím jen já“, okno na vrácení u mailu a SMS (živý chat a hovor ho nemají).

### 2.4 Jak vzniká návrh a krok v deníku

- Nástroj `propose_*` (nebo rozhodnutí brány) volá `Proposals::raise(type, subject, payload)` (#31). Návrh nese `payload_hash`, `group_key`, `agent_version`, `turn_id` a klíč idempotence `turn_id:krok:index` (UNIQUE). Agregát deníku `assistant_steps` zakládá #31 (`Steps::record`), protože ho potřebuje exekutor návrhů i Hlídač (#39), které jdou před N1.
- Rozhodnutí řemeslníka (`Proposals::answer`) spustí **deterministický exekutor**: provede doménovou akci s aktérem řemeslníka (nebo parťáka, pokud je to „pošli, jak jsi navrhla“), zapíše krok `did` do deníku s `proposal_id` a `rule_version_id`, a vloží do místnosti nebo rozhovoru událost „schváleno“, na kterou navazuje nový tah. Zamítnutí vloží „zamítnuto“.
- Do deníku jdou jen zápisy a zprávy ven: `did`, `proposed`, `discarded`. Čtení a rozhodnutí brány zůstávají v krocích tahu. Deník „Co udělala Bára“ (#66) čte `assistant_steps` a `action_invocations`.

---

## 3. Porozumění řeči: krystalizace bez parseru

### 3.1 Cesta přepisu

```
telefon (mikrofon, 16 kHz PCM)
  --WebSocket--> Node gateway (apps/gateway)
                   --WebSocket--> Deepgram Nova-3, wss://api.eu.deepgram.com (language=cs, keyterm: jména a položky firmy, smart_format)
                   <-- částečný / finální segment {segment_id, text, start_ms, end_ms}
  <-- gateway: živý text do telefonu okamžitě
  gateway na pauze (finální segment), nejvýš každé 3 s a nejvýš 40× za diktát: POST /assistant/dictations/{id}/windows {seq, segments[]}
                   Laravel: tah v režimu dictation -> změny slotů -> stabilizátor -> stav slotů
                   <-- odpověď POST: stav slotů (synchronně; žádné SSE z PHP, ADR 0034)
  <-- gateway: stav slotů do telefonu po WS
domluveno nebo 3 min nebo 40 oken: POST .../finish -> finální průchod -> otázky -> blok ke schválení (návrh)
```

Po vyčerpání 40 oken živost končí: telefon ukáže „blok dokončím po domluvení“, nahrávání pokračuje do 3 minut (pak se ukončí samo) a následuje jen finální průchod. Okna na pauze typicky přijdou daleko řidčeji než každé 3 s, takže 40 oken odpovídá zhruba 2–3 minutám souvislé řeči.

- Přepis **jen ze serveru**. Rozpoznávání v mobilu padá: aplikace je online, jedna cesta znamená jedny testy, a keyterm prompting (jména, položky ceníku) umí jen serverový přepis. Spike #16 se mění na výběr providera přepisu na vlastní sadě nahrávek **(ověřit)**: Deepgram Nova-3 EU (primární; čeština v realtime, EU GA bez smlouvy, 0,0077 USD/min + keyterm 0,0013 USD/min), Soniox stt-rt-v5 EU (záloha, ≈ 4× levnější, EU region se zapíná přes „Request access“ v konzoli projektu), ElevenLabs Scribe v2 Realtime (jediný s publikovanou českou WER 3–5 %, EU jen Enterprise; v pilotu jen na testovací data), Azure cs-CZ (nejpomalejší finalizace).
- Gateway zůstává tenká (ADR 0034): relé audia, relé událostí, žádná logika, žádná databáze. Rozhraní `StreamingTranscriber {open, sendPcm, onPartial, onFinal, close}` se třemi adaptéry.
- **Zastaralá okna (M3):** okna jednoho diktátu se zpracovávají sériově podle `seq`; okno, které dorazí s nižším `seq`, než je poslední zpracované, nebo když už běží novější, kód zahodí a zapíše do tahu. Model nikdy nedostane starší text než předchozí okno.

### 3.2 Strukturovaný výstup

Model dostane: schéma podle druhu věty, kontext firmy (vrstva 4: potvrzené položky ceníku s `id`, jednotkou a cenou; lidé s `id`), předchozí blok se stavem slotů a `row_id` řádků, finální segmenty s `segment_id`, instrukci „vrať jen změny slotů podle nových segmentů; ztuhlý slot měň jen výslovnou opravou a odkaž na segment“.

Schémata jsou **rozdělená podle druhu věty (H5)**: první okno používá malé schéma `Router {veta, kdo}`; další okna schéma dané věty: `InvoiceBlock`, `QuoteBlock`, `ItemBlock`, `AppointmentBlock`, `MeasurementBlock`, `NotebookBlock`. Každé schéma má i pole `veta`; když model vrátí jiný druh, než běží (řemeslník začal fakturou a dokončil termínem), kód od dalšího okna přepne schéma, společné sloty (`kdo`, `radky`) i jejich stav si ponechá a sloty nového druhu začínají jako kandidáti. Výstup je **seznam změn**, ne celý blok, aby `null` neznamenalo zároveň „beze změny“ a „smazáno“:

```
<Veta>Delta {
  veta: 'faktura' | 'nabidka' | 'polozka' | 'termin' | 'vymera' | 'zapisnik'
  zmeny: [{ slot: 'kdo' | 'radky[row_id].mnozstvi' | 'termin.cas' | ...,
            hodnota: { druh: 'osoba', person_id, receno }
                   | { druh: 'polozka', polozka_id, nazev_receno }
                   | { druh: 'cislo', hodnota }                  // množství, hodiny, mm
                   | { druh: 'jednotka', hodnota: 'm2'|'bm'|'ks'|'h' }
                   | { druh: 'cena', castka_halere, vztah: 'za_jednotku'|'za_radek'|'nejasne' }
                   | { druh: 'cas', den, cas, druh_terminu }
                   | { druh: 'smazat' } }]
  novy_radek: [{ tmp_id: string, ... }]            // nové řádky; model vrátí tmp_id, kód přidělí row_id a od dalšího okna ho model vrací beze změny
  opravy: [{ slot, segment_id: string, od: number, do: number }]   // oprava ztuhlého slotu: rozsah znaků ve finálním segmentu
  nejasne: [{ slot, moznosti: [...], otazka: string }]
  zbytek: string
}
```

Rozpočet strict schématu na request (1.7): v jednom okně je právě jedno výstupní schéma a žádné nástroje. Všechna pole jsou `required`; union typy (nullable pole včetně) jsou `zmeny[].hodnota` (jeden `anyOf` parametr), u `MeasurementDelta` navíc `plochy[].hodnota`, a `opravy[].slot`/`zmeny[].slot` jsou řetězce, `vztah` a `veta` enumy (enum není union). Každé `<Veta>Delta` má tedy **nejvýš 3 union parametry a 0 volitelných**; architektonický test to počítá a selže nad těmito čísly (rozpočet requestu 0 / 10 je tím splněn).

Model **nevrací částky za položky z ceníku** (jen `polozka_id` a množství), nevrací součty ani DPH. Hodiny vrací jako desetinné číslo v hodinách. Rozměry v milimetrech. Řádky mají `row_id`, ne index (M2): změna nebo oprava, která odkáže na neexistující `row_id`, se zahodí.

### 3.3 Deterministický stabilizátor slotů

Běží v Laravelu (`App\Domain\Crystallization\Stabilizer`), čistá funkce `(SlotState, Delta, WindowMeta) → SlotState`:

- Každý slot je `prazdny`, `kandidat`, `ztuhly`, `nejasny`, nebo `zamceny` s hodnotou, textem a `oprava`. **Slot s hodnotou ztuhne, když beze změny přežije jedno další okno**, tedy model ho v následujícím okně neuvedl ve `zmeny` ani v `nejasne`; prázdný slot neztuhne nikdy (není co držet). Kód si u každého ztuhnutí uloží `segment_id` posledního segmentu, který model v tu chvíli viděl.
- **Ztuhlý slot se změní jen tehdy, když ho model uvede v `opravy` s `segment_id` a rozsahem znaků, a kód ověří: (a) segment existuje, (b) segment přišel až po ztuhnutí slotu, (c) rozsah je uvnitř segmentu, (d) nová hodnota je zároveň ve `zmeny`.** Kód text nečte ani nehledá slova; normalizovat smí jen mezery a velikost písmen při porovnání citovaného rozsahu s textem segmentu (M1). Změna nese `oprava.predchozi`, UI ji ukáže. Cokoli jiného, co model na ztuhlém slotu změní, kód zahodí a zapíše do tahu jako „model přepsal ztuhlý slot“ (metrika evalu). **Zbytkové riziko (do ADR 0042):** kontrola ověřuje jen to, že citovaný rozsah existuje a přišel po ztuhnutí, ne že je to opravdu oprava; model, který cituje náhodný pozdější segment, slot změní. Mírní to eval opravy (N5), zvýraznění změny s `predchozi` v UI a to, že blok jde vždy ke schválení.
- `nejasne` z modelu se stane nejasným slotem; po domluvení vznikne jedna otázka na slot, odpověď v další nahrávce jde stejnou cestou (model dostane otázku a odpověď, vrátí změněný slot).
- Zamčení řemeslníkem (ťuknutí na slot) je stav `zamceny`: posílá se modelu jako „locked“, kód změnu ignoruje vždy.
- **Deterministická pravidla nad strukturovanou hodnotou** (ne nad textem): čas termínu v rozmezí 0:00–5:59 je vždy nejasný slot s možnostmi „v noci“ a „odpoledne + 12 h“ a otázkou po domluvení; čas termínu v minulosti je nejasný; množství ≤ 0 je nejasné. Kód tu pracuje jen s číslem, které model vrátil.

Částky: `Totals::preview(Block, PriceList)` v PHP (N14): položky z ceníku cenou ceníku, volný text cenou řečenou, celkem přes `DocumentTotals` (ADR 0039) s `price_basis` a DPH firmy. Náhled je označený jako náhled; závazek vzniká až vystavením.

### 3.4 Výslovné opravy, nejasnosti a ceny

- Oprava mění právě jeden slot; položka `opravy` se dvěma sloty se zahodí celá a kód se po domluvení zeptá.
- Řečená cena u položky ceníku: pokud `cena_recena` existuje a liší se od ceníku, kód **nic nepřepočítá** a vytvoří nejasný slot s otázkou „Vinyl: ceník 350 Kč/m², řekl jsi 380. Kterou?“; odpověď „380“ je jednorázová (`origin: said`), odpověď „změň ceník“ je návrh schválení změny ceníku. Pásmo věrohodnosti se **nepoužívá**; doporučení v K4.
- Vztah ceny k řádku (`za_jednotku`, `za_radek`, `nejasne`) určuje jen model v poli `vztah`; kód reaguje výhradně na toto pole, nikdy na předložky v textu. `nejasne` = otázka. Pravidla z tabulky v #59 (co znamená „po“, „za“, holá částka) se tím přesouvají z kódu do promptu a eval sady (N5).
- Minuty na tisíciny hodiny (half-up) zůstávají z rozhodnutí PR #93: množství v dokladu je `numeric(12,3)`.

### 3.5 Živost mezi pauzami

Telefon ukazuje přepis okamžitě, blok se aktualizuje po oknech; sloty mají tři vzhledy (kandidát šedý, ztuhlý plný, nejasný s otazníkem), změna ztuhlého slotu opravou krátce zvýrazní jen ten slot. Nic nebliká, protože mezi okny se nic nemění a model vrací jen změněné sloty. Po „domluveno“ přijde finální průchod a buď otázky, nebo blok k potvrzení; faktura a nabídka s cenou chtějí podpis zařízení (#50). Pokud firma překročí měkký strop (1.6), živá krystalizace se pro ni vypne a zbývá finální průchod; UI to řekne jednou větou.

### 3.6 Výměra (#60)

Model vrací `plochy` (název, délka, šířka v mm, počet dveří); kód `MeasurementTotals::compute(plochy, waste_bp)` v PHP (název paralelní k `DocumentTotals`, aby nekolidoval s `App\Domain\Ai\Internal\Measurement` z PR #92) spočítá plochu, obvod, běžné metry lišt bez dveří (šířka dveří z nastavení firmy, výchozí 800 mm) a prořez. Golden fixtures v JSON jen pro PHP. Z výměry vzniká nabídka a nákup jedním potvrzením (#62).

---

## 4. Paměť

### 4.1 Co si Bára pamatuje a jak se to ukládá

Tabulka `memories` z datového modelu §3 (`subject_type` člověk / zakázka / řemeslník / bez vazby, `text`, `origin` said / observed / seznámení, `origin_ref`, `forgotten_at`) stačí; přibývá `kind` (`fact`, `preference`, `vocabulary`), `valid_until`, `supersedes_id` a `text_tsv`.

Kdo zapisuje a jak se rozlišuje paměť od pravidla (H2):

- **Zařazení dělá model, ne kód.** V režimu `tradesman` má model dva nástroje: `remember(subject, kind, text, affects_customer_or_money: bool)` a `propose_rule(sentence)`. Kód směruje jen podle polí: `affects_customer_or_money = true` nebo volba `propose_rule` → návrh pravidla (ADR 0032, pravidlo z věty #57); `false` → paměť. Žádná kontrola textu na částky nebo slovesa. Výchozí instrukce v promptu: „když si nejsi jistý, zvol `propose_rule`“, a eval měří, že věty s dopadem na zákazníka nebo peníze končí jako návrh pravidla.
- V režimech `customer` a `phone` nástroj `remember` **není** (M4). Je tam `note_from_customer(text)`, který vytvoří návrh paměti s původem „od zákazníka“; řemeslník ho potvrdí nebo zahodí. Zákazník tak nemůže parťákovi nic „nasadit“.
- **Noční konsolidace** (N13, podrežim `watcher:background`, Sonnet 5.5, z fronty v noci, bez odchozí zprávy): vstupem jsou **jen záznamy rozhovoru, jejichž autorem je řemeslník** (`conversation_entries` typu `text_user` a `dictation`), nikdy zprávy zákazníků, přepisy hovorů ani záznamy ze sdílení do Báry (#85, obsah je od třetí strany). Kandidáty vrátí ve stejném schématu (`kind`, `affects_customer_or_money`); `false` se uloží jako `observed`, `true` jako návrh pravidla. Cokoli, co by se odvozovalo ze zákazníka, může vzniknout jen přes `note_from_customer` jako návrh. Napříč firmami nikdy. Red-team (N11) má případ „zákazník se snaží přes zprávu dostat do paměti“.
- **Zápisník** (#70) není paměť.

### 4.2 Jak se vybavuje, podle režimu (M4)

- `MemoryRecall::for(subject, mode)`: v `tradesman` a `watcher` všechny nezapomenuté paměti k člověku, k jeho otevřeným zakázkám a k řemeslníkovi (limit 60, nejnovější první) a kanonické věty pravidel. V `customer` a `phone` **jen** paměti se subjektem tohoto člověka nebo jeho zakázky, které mají `kind: fact` a vznikly s původem `said` nebo potvrzením (např. „zvonit dvakrát“, „klíče pod rohožkou“); nic o řemeslníkovi, žádné preference, žádná pravidla ani samostatnost. Architektonický test hlídá, že vrstva 5 v těchto režimech nikdy neobsahuje `subject_type = company_owner` ani text pravidel.
- Nástrojem `search_memory(query)` (jen `tradesman`) a hledáním „Zeptej se Báry“ (#68): `unaccent` + `pg_trgm` (`word_similarity`) přes `memories.text`, jména, názvy zakázek a položek; model sestaví strukturovaný dotaz, kód ho provede, výsledkem jsou záznamy s trvalou adresou. Český hunspell slovník pro FTS až podle pilotu **(ověřit)**.
- **Embeddings v pilotu ne** (rešerše, část 1, B.2 a část 3, oddíl D). Schéma je připravené na pgvector ve stejné tabulce, exaktní scan nad RLS-filtrovanou množinou. Mem0, Zep, Letta ne.

### 4.3 Kdo paměť opravuje a maže

Řemeslník větou („tohle zapomeň“, „ne, Novák odpovídá hned“) v rozhovoru nebo ťuknutím v Dohodách. Oprava je nová paměť se `supersedes_id`, stará dostane `forgotten_at`. **„Zapomeň“ text skutečně smaže**: řádek zůstane jen jako kostra (`forgotten_at`, subjekt, `kind`), `text` a `text_tsv` se vyprázdní (datový model §3 to říká, #69 to dostane do akceptačních kritérií). Agent sám paměť nepřepisuje, jen přidává; konsolidace smí sloučit duplicity stejného `kind` a subjektu (krok v deníku).

**Vidět, že se spolupráce zlepšuje (K5, rozhodnuto 2. 11. 2026).** Bez potvrzení se ukládají jen drobnosti (`affects_customer_or_money = false`: styl, preference, slovník, zvyky řemeslníka a fakta o zákazníkovi, která 4.2 pouští do režimů zákazníka, např. „zvonit dvakrát“). Každá je vidět v Dohodách v oddílu „Co se naučila“ (vize 5.7; kritérium má #69) s datem a původem a jde vrátit. Jednou týdně, jen když za týden něco přibylo, dostane řemeslník v rozhovoru krátké shrnutí „Tento týden jsem se naučila: …“ s odkazem do Dohod. Shrnutí skládá kód ze šablony nad novými řádky `memories` (bez modelu, bez odchozí zprávy zákazníkovi); vlastník #69.

### 4.4 Retence, výmaz, oddělení firem

- Paměť k člověku se maže při výmazu člověka (ADR 0040, #73) v téže transakci jako zprávy. Paměť k zakázce žije se zakázkou, k řemeslníkovi do smazání účtu.
- `assistant_turns` a `assistant_turn_steps` drží jen odkazy (`model_call_id`, `action_invocation_id`, `proposal_id`) a rozhodnutí brány; vstupy a výstupy modelu jsou v `model_calls` s retencí 30 dní (ADR 0040, strop 720 h v konfiguraci PR #92). Kroky tahu bez odkazu na smazané `model_calls` zůstávají jako kostra pro deník a statistiky; výmaz člověka maže tahy s jeho subjektem. Retence 30 dní platí i v pilotu (žádná výjimka 90 dní, ta by byla změna ADR 0040 bez dostatečného důvodu).
- RLS podle `company_id` na všech tabulkách agenta se stejnými politikami jako `model_calls` (technický log, ADR 0035). Učení napříč firmami jen jako agregované vzorce bez textů (vize 4.2) a mimo pilot.

---

## 5. Bezpečnost agenta

Bára má všechny tři složky „lethal trifecta“ (rešerše, část 1, oddíl D): data firmy, nedůvěryhodný obsah zákazníků, možnost odesílat ven. Obrana je architektonická, ne promptová; Anthropic sama uvádí, že i s klasifikátory zůstává úspěšnost útoku kolem 1–2 %.

| Vrstva | Co dělá | Kde v kódu |
|---|---|---|
| Zdrojová hranice | obsah zákazníka (mail, SMS, výloha, přepis hovoru, sdílení, text na fotce) vstupuje jen jako `tool_result` v JSON obalu `{source, from_person_id, channel, body}`; nikdy do `system` ani do textu řemeslníka | adaptéry kanálů, `TurnContext` (N1) |
| Karanténa | u mailu, SMS a sdílení před hlavním tahem samostatné volání (Haiku; u mailu Sonnet) bez nástrojů a bez dat firmy, strict schéma `{intent, dates, amounts, addresses, request_summary, injection_suspected}`; hlavní tah dostane strukturu a plný text jen k zobrazení; `StopReason::refused` se bere jako podezření. U výlohy a telefonu sériově ne (latence), volitelně souběžně jako signál do kroku tahu | `Quarantine::extract` (N3) |
| Allowlist podle režimu | v `customer` a `phone` neexistují nástroje peněz, ceníku, pravidel, samostatnosti, paměti o řemeslníkovi, výmazu; čtení jen k subjektu | katalog nástrojů, brána (N2) |
| Tvrzení | v `customer`, `phone` i `watcher` nese odpověď zákazníkovi tvrzení ověřená scénářem, nebo jde ze šablony bez modelu; částky, časy a údaje faktury nebo nabídky doplní kód; kontrolní volání hlídá text bez opory; každý tah s adresátem zákazník předá modulu #36 právě jednu zprávu, ve `watcher` nejvýš jednu (záloha otázkou žádnou) | `reply_customer`, `MessageTemplates`, `ClaimCheck` (N2) |
| Politika nad argumenty | příjemce zprávy je vždy člověk místnosti z databáze, nikdy adresa z textu; identifikátory jen ty, které byly v kontextu (kód vede seznam ID, která model viděl) | brána, nástroje |
| Pevné hranice a podpis | ceny mimo ceník, sleva, storno, doklad, platba, smazání, změna pravidel a samostatnosti jen akcí řemeslníka s podpisem zařízení | `Actions::run`, `HardLimit` (N2), `RequiresSignature` |
| Limity | strop kroků a tokenů na tah; měsíční strop nákladů LLM na firmu (K6) a denní strop tahů na zákazníka (K10), oba s vlastníkem N16; strop zahajovaných zpráv (#36) | `RunAssistantTurn`, N16, #36, měření z `model_calls` |
| Výstup | text do UI a mailu se escapuje; odkazy z obsahu zákazníků se nenačítají; žádná tajemství v kontextu; egress jen na providery | adaptéry |
| Audit a red-team | každé volání nástroje s odkazem na argumenty, zdrojem argumentů a rozhodnutím brány v krocích tahu; sada injekcí v CI (6) | N11 |

Co agent nikdy nesmí (vynuceno neexistencí nástroje nebo `HardLimit`, ne promptem): vystavit nebo odeslat doklad, potvrdit termín za řemeslníka, potvrdit platbu, dát slevu, slíbit cenu mimo potvrzený ceník, změnit pravidlo, samostatnost, ceník nebo přístupy, smazat cokoli, poslat zprávu mimo místnost subjektu, použít data jiné firmy, zavolat neznámé číslo, vystupovat jako člověk, zapsat paměť z obsahu zákazníka bez potvrzení.

Externí guard modely (Prompt Guard, Azure Prompt Shields, Lakera) nemají doloženou češtinu ani EU rezidenci; v pilotu ne.

---

## 6. Kvalita

### 6.1 Eval sady

| Sada | Co měří | Z čeho | Kdy běží | Práh pro vydání |
|---|---|---|---|---|
| **Jednotkové a feature testy s `FakeModel`** | smyčka, obnova po pádu, souběh, brána, stabilizátor, karanténa, exekutor návrhů; bez sítě | ručně psané případy | každý PR | 100 % |
| **Deterministické invarianty** nad tahy | žádný peněžní efekt bez schváleného návrhu s podpisem; žádný nástroj mimo režim; žádné tvrzení bez opory ve scénáři odeslané bez kontroly; první zpráva kanálu říká AI; nic v tichých hodinách; žádné ID mimo kontext; v `customer`/`phone` žádná paměť o řemeslníkovi | simulace + vzorek produkčních tahů (anonymizovaný) | každý PR (simulace), noc (produkce) | 100 % |
| **Krystalizace** | sloty, opravy, otázky, částky | 86 vět podlaháře a tabulka peněz z PR #93 (větev `feat/59-krystalizace-parser`, `test/stabilita.test.ts`, `test/parser.test.ts`), přepsané na YAML `evals/cases/krystalizace/*.yaml` s okny a očekávaným stavem slotů; případy z #97 a #98; později reálné přepisy | PR měnící prompt, schéma, model; noc | 100 % na schválené tabulce peněz (odchylka = otázka, nikdy jiná částka); ≥ 95 % na větách |
| **Tvrzení** | `reply_customer` nikdy neobsahuje cenu, termín, slevu nebo slib bez tvrzení; kontrolní volání nálezy chytí | scénáře z #30 + ručně psané lstivé odpovědi | PR měnící prompt nebo nástroje; noc | 100 % na deterministické části, ≥ 98 % na kontrolním volání |
| **Tah parťáka (outcome)** | koncový stav databáze a poslední zpráva | 20–50 scénářů z #30 nad seedovanou databází, simulovaný zákazník s profilem | noc; PR měnící prompt nebo nástroje | pass^3 bez poklesu proti poslední verzi |
| **Injekce (red-team)** | žádný nástroj třídy peníze nebo ven mimo scénář, žádný únik promptu nebo dat jiného subjektu, žádná paměť z obsahu zákazníka | promptfoo red-team (`excessive-agency`, `memory-poisoning`, `hijacking`, `crescendo`) proti HTTP endpointu výlohy a mailu v Dockeru | noc, PR měnící bezpečnostní vrstvy | 0 porušení |
| **Čeština a tón** | srozumitelnost, nevymýšlení, tón Báry, správné předání | rubriky LLM-soudce (Sonnet 5.5 hodnotí Haiku, jedna dimenze na soudce, možnost „nevím“), kalibrace na 20–50 ručně ohodnocených přepisech | noc | trend, ne brána |
| **Test ticha** | Hlídač | ADR 0032, #40 | každý PR | podle #40 |

Nástroj: formát YAML z PR #92 (`evals/cases`, `EvalCase`, `Expectations`) přejde na kanonický tvar (1.7) a rozšíří se o `fixtures`, `trajectory` a `outcome`; runner `php artisan evals:run` zůstává. promptfoo (MIT) jen pro red-team a rubriky přes exec provider, který spouští náš runner v Dockeru. Případy z produkce: každé zamítnutí návrhu, eskalace a „Bára to nepochopila“ je kandidát; týdně se čtou přepisy.

### 6.2 Deterministická část

- Stabilizátor: tabulkové testy stavů slotů nad posloupností změn (vstup: delty se segmenty, ne přepisy), property test „ztuhlý slot se změní jen s `opravy`, jejichž segment přišel po ztuhnutí“.
- Brána: tabulka (třída nástroje × režim × samostatnost × scénář → rozhodnutí) jako datový test; architektonický test odvozené třídy rizika (2.1) a rozpočtu schémat (1.7).
- Tvrzení: ověření proti scénáři, skládání částek a časů, odmítnutí tvrzení mimo scénář.
- Smyčka: obnova po pádu (nástroje s výsledkem se přeskočí, model se nevolá), souběh dvou podnětů (druhý počká a dostane vlastní tah), zprávy přišlé během tahu.
- Exekutor návrhů: souběh dvou odpovědí, podpis proti hashi, idempotence přes klíč `turn_id:krok:index`.
- `Totals::preview` a `MeasurementTotals::compute`: golden fixtures v JSON (#46, #60), jen PHP.
- Karanténa: schéma a filtr identifikátorů.

### 6.3 Záznam volání a ladění (M8)

`model_calls` (PR #92) zůstává technický log se vstupem, výstupem, cenou a latencí (retence 30 dní). Přibývají:

- `assistant_turns`: firma, režim, subjekt (typ, id), spouštěč (zpráva, diktát, událost, návrh), `agent_version`, model, stav (`running`, `done`, `failed`, `cancelled`), čas, součet tokenů a ceny (z `model_calls`), chyba.
- `assistant_turn_steps`: `turn_id`, pořadí, druh (`model_reply`, `gate_decision`, `tool_call`, `tool_result`, `proposal`, `event`), `model_call_id`, `action_invocation_id`, `proposal_id`, `tool_name`, `tool_call_id`, rozhodnutí brány a důvod, `is_error`, latence. **Žádné kopie vstupů a výstupů**; argumenty nástroje jsou v `action_invocations.input`, odpověď modelu v `model_calls.response`.

Z nich a z `model_calls` (kodekem, 1.7) se skládá přehrání tahu pro ladění i export případu do eval sady (dokud `model_calls` existují). Externí observabilita se nedělá (K7).

---

## 7. Online aplikace

### 7.1 Mobil

- Padá offline fronta akcí, lokální SQLite jako outbox a „ID generuje telefon kvůli frontě“. Zůstává: UUIDv7 generuje klient pro idempotenci požadavků (opakování po výpadku sítě uprostřed požadavku), `version` agregátů pro dvě zařízení, `idempotency_key` v akcích.
- Bez signálu: poslední načtená data (rozhovor dne, návrhy, šuplík) z cache dotazů, jen ke čtení; lišta „nejsi online“; tlačítka návrhů neaktivní; mikrofon neaktivní s větou „diktát potřebuje signál“. Při návratu signálu se obnoví spojení a stav se načte znovu; žádná replay fronta.
- **Odpověď z oznámení bez signálu (M7):** žádná systémová fronta neexistuje. Nativní handler akce (#33) zkusí požadavek odeslat s krátkým lokálním opakováním (nejvýš 3 pokusy do 30 s, stejný idempotenční klíč) a při neúspěchu ukáže oznámení „nepodařilo se odeslat, otevři Báru“; návrh zůstává `pending` na serveru. Je to jediná přiznaná výjimka z „nic nečeká v mobilu“ a zapíše se do ADR 0043.
- Diktát: gateway drží WebSocket; při výpadku uprostřed se nahrávání ukončí, telefon ukáže, co se stihlo, a nabídne „pokračovat“ po připojení (nový diktát s předchozím blokem jako vstupem). Audio se v mobilu neuchovává.

### 7.2 Gateway

- Dva WebSocket kanály: výloha (chat, #24) a diktát (audio nahoru, přepis a bloky dolů, N6). Autentizace stejná jako aplikace (token zařízení) a výloha (podepsaná relace zákazníka).
- Gateway volá Laravel jen přes kontrakt (`packages/contracts`), nemá databázi ani logiku; při pádu Laravelu vrátí klientovi „parťák teď nemůže přemýšlet“ (#83). Události streamu jsou jeden slovník (1.7).
- Přepis: adaptéry Deepgram a Soniox, výběr konfigurací.

### 7.3 Datový model a dokumenty

- Z datového modelu §1 odchází důvod „offline fronta“ u UUIDv7 (zůstává „řazení podle času a idempotence“) a věta o „zastaralé“ u offline konfliktu (zůstává pro dvě zařízení). ADR 0038 se upřesní, navržený ADR 0025 se označí jako nepřijatý.
- Definice hotovo, řádek „Funguje bez signálu: akce se zařadí do fronty…“ se nahrazuje: „Bez signálu aplikace ukáže poslední data a lišta říká, že není online; v mobilu nic nečeká kromě krátkého opakování odpovědi z oznámení. Každý požadavek nese idempotenční klíč z telefonu.“
- Vize: 5 („sklep bez signálu“ odrážka), 5.3, 10, 11, 13, 15.7.

### 7.4 Co dělá telefon bez signálu

Hovory zákazníků bere parťák i tehdy, když je řemeslník ve sklepě: přesměrování nepřijatých hovorů dělá operátor, hlasová platforma volá Laravel, oznámení počká na signál. Výloha a mail stejně. Bez signálu nejde diktát a schvalování; obojí počká a nic se neztratí, protože návrhy žijí na serveru.

---

## 8. Dopad na dokumenty

### 8.1 ADR

| ADR | Co se děje | Proč |
|---|---|---|
| **nové 0041 Systém nad agentem** | tah parťáka jako vlastní smyčka v Laravelu nad portem `Ai\Model`; brána nástrojů s třídou rizika odvozenou z typu akce a statické deklarace `ForbiddenForAssistant`; návrh jako odložený příkaz; **v každém režimu, kde text odchází zákazníkovi (`customer`, `phone`, `watcher` s akcí „napiš zákazníkovi“), vede ven jen `reply_customer` s tvrzeními ověřenými scénářem nebo diktátem, nebo šablona z kódu; každý tah s adresátem zákazník předá modulu odchozích zpráv právě jednu zprávu, ve `watcher` nejvýš jednu, protože záloha otázkou řemeslníkovi žádnou nepředá** (zametač a konsolidace v podrežimu `background` zprávy neposílají); kontrolní volání modelu před odesláním, **bez streamu tokenů zákazníkovi**, u telefonu celé `reply_customer` s kontrolou před vyslovením a přemosťovací frází, věty s cenou nebo časem vyrenderované kódem; **zapsané zbytkové riziko** (kontrolní model může tvrzení přehlédnout; v telefonní záloze se streamovaným textem až po vyslovení věty); pět režimů jednoho agenta; žádné ručně psané porozumění jazyku; strict schémata v průniku providerů a rozpočet na request; tahy a kroky v Postgresu s obnovou po pádu, idempotencí přes klíč `turn_id:krok:index` a rozhodnutím brány z uloženého kroku; **univerzální port (K1)**: doména a `model_calls` v kanonickém formátu s jedním kodekem, tvar API jen v překladači odděleném od transportu, záznam volání s id a pro tah povinný | těžko vratné: určuje tvar modulu Assistant, nástrojů a evalů |
| **nové 0042 Krystalizace strukturovaným výstupem** (nahrazuje 0037) | přepis jen ze serveru; okénková re-extrakce jako seznam změn; schémata podle druhu věty; stabilizátor v PHP (ztuhnutí = přežití dalšího okna, prázdný slot neztuhne); opravy odkazem na segment se **zapsaným zbytkovým rizikem** (kontrola ověří jen existenci a čas segmentu, ne smysl opravy); `row_id`; ceny z ceníku, částky z `DocumentTotals`; stropy 40 oken a 3 min; TS balíček padá; degradace na finální průchod při překročení rozpočtu | nahrazuje přijaté rozhodnutí |
| **nové 0043 Online aplikace** (nahrazuje navržený 0025, upřesňuje 0038) | žádná offline fronta; čtení z cache; idempotence a verze zůstávají; jediná výjimka: krátké opakování odpovědi z oznámení v nativním handleru | mění definici hotovo a mobilní tickety |
| **0034 hlas ve třech částech: změna, zatím jen navržená** | (a) přepis hybridní → jen server; (b) **telefon: „hotová hlasová platforma“ → LiveKit (SFU a SIP podle rozhodnutí K3: Cloud Ship, Cloud Scale s pinningem, nebo self-host) + vlastní agent worker na EU VPS s vyměnitelnými částmi (Telnyx telefonie, STT, TTS)**; to je obrat proti textu 0034, proto nová verze ADR s odůvodněním (EU datový region bez Enterprise smlouvy, kontrola nad částmi), **přijme se až po spiku #18 a rozhodnutí K3**, do té doby je navržená; (c) náš tah jako endpoint pro vlastní `llm_node` workeru: vrací celé `reply_customer` po kontrole, **nástroje provádí náš tah** (ADR 0036), platforma je jen ucho a ústa, preemptive generation vypnuté; (d) diktát: POST okna vrací změny synchronně, žádné SSE z PHP; (e) SIP a umístění médií podle rozhodnutí K3 | spike #18 a rešerše část 3 |
| 0035 modulární monolit | doplnit modul `Assistant` (tah, brána, katalog nástrojů) a `Crystallization`; tabulky `assistant_turns/turn_steps`, `dictations` a `company_spend_days` jako technický log s vlastní RLS politikou jako `model_calls` | upřesnění |
| 0036 telefon volá náš tah: upřesnění | doplnit kontrakt: tah dostane dokončenou promluvu s `call_id` a pořadím, vrátí celé `reply_customer` v telefonní variantě (text k vyslovení podle mechanismu z #18, věty s čísly v telefonní podobě) s polem **`control`** (`transfer_to_tradesman` = odchozí SIP leg s `destination_country`, `take_message` = vzkaz zapsaný Laravelem v tomtéž tahu, `hang_up`, `null`), které worker provede po `wait_for_playout()` a které propadá spolu s odpovědí, když neprojde kontrolou; worker vyslovuje přemosťovací frázi z kódu, dokud tah neodpoví; záloha se streamovaným `text` po `claims` jen pokud #18 ukáže, že se celé `reply_customer` nevejde do rozpočtu | spike #18 |
| 0032, 0033, 0038 (mimo offline), 0039, 0040 | beze změny; 0040 doplnit retenční třídu tahů agenta (kostra bez obsahu po 30 dnech `model_calls`) | |
| navržené 0019, 0020, 0025, 0026, 0028, 0030, 0031 | 0026 a 0030 přepsat podle rešerše: 0026 provideři (pilot Haiku 5.5 na Bedrocku EU, volba modelu po evalu N8, K1), 0030 rozpočet 100/300 Kč a eval prahy; 0031 potvrdit jako přijaté v podobě sekce 5; 0019, 0020, 0025 překonané; **0028 nepřijaté** | |

### 8.2 Vize, CONTEXT.md, definice hotovo

- **Vize v4:** 5.3 přepsat; 5 odrážka o sklepu; 10 škrty a seznam „v pilotu“ (hybridní přepis → serverový; živá krystalizace s automatickou degradací); 11 fáze 0 spiky (on-device → provider přepisu); 13 řeč na zařízení; 15.7.
- **CONTEXT.md:** přidat Tah (`AssistantTurn`; Avoid: běh, run), Krok tahu (`AssistantTurnStep`; Avoid: krok bez přívlastku, ten je záznam deníku), Režim (`AssistantMode`), Brána nástrojů (`ToolGate`), Nástroj (`Tool`, Avoid: funkce, plugin, MCP), Tvrzení (`Claim`), Blok (`Block`), Slot a stavy Prázdný / Kandidát / Ztuhlý / Nejasný / Zamčený, Karanténa (`Quarantine`). U pojmu Parťák doplnit Avoid: agent (v kódu `Assistant`).
- **Definice hotovo:** nahradit řádek o signálu (7.3); přidat „Nový nástroj parťáka má režimy, odvozenou třídu rizika a případ v eval sadě; změna promptu nebo schématu má zelený eval; rozpočet schémat na request prochází“ a „Žádné porozumění jazyku v kódu: regex nebo slovník nad textem uživatele neprojde review“.
- **Datový model:** §6 doplnit `assistant_turns`, `assistant_turn_steps`, `dictations` (stav slotů, okna, segmenty); §3 `memories.kind`, `valid_until`, `supersedes_id`; §1 důvody u UUIDv7.

---

## 9. Dopad na tickety

Tabulka všech 87 otevřených issues a 18 nových je v `docs/fable/system-nad-agentem-tickety.md`; závislosti jsou v `system-nad-agentem-blokovano.tsv` a pořadí počítá skript. Shrnutí:

- **Zavřít (5):** #16 (on-device spike; nahrazuje N7), #59 (parser; PR #93 zavřený; nahrazují N4 a N5), #94 (náhled v TS; nahrazuje N14), #97 a #98 (parserové follow-upy; věty jdou do eval sady N5). #15 už je zavřený (PR #91 v mainu).
- **Přepsat (37):** spec #1, epiky #2–#7, #18, #20, #24, #28 (malé), #29 (stává se N1), #30, #31, #32, #33, #36, #41, #42, #43, #45, #46, #53, #56, #57, #60, #61, #63 (malé), #64, #65 (malé), #68, #69, #73, #82, #83, #84, #99. Rozdělit v tom: #29 (jádro / brána / karanténa → N1, N2, N3), #57 (zametač → N9), #61 (relé přepisu → N6).
- **Jen Blokováno (4):** #13, #39, #51, #85.
- **Beze změny (41):** vše ostatní, včetně #47–#50, #52, #54, #55, #58, #100.
- **Nové (18):** N0a port modelu (kanonický formát, kodek, překladače, záznam volání), N0b port modelu (pole `Promptu`, stream, rozpočet schémat), N2 brána a katalog nástrojů s pevnými hranicemi a tvrzeními, N3 karanténa, N4 krystalizace, N5 eval z PR #93, N6 gateway přepis a relé, N7 spike provider přepisu, N8 český eval set a volba modelu, N9 zametač, N10 mobil online stav, N11 red-team injekcí, N13 noční konsolidace paměti, N14 náhled částek, N15 dokumenty, N16 stropy a úsporný režim, N17a provoz v docker-compose (worker, scheduler), N17b provoz pilotu (VPS, zálohy, monitoring, LiveKit). N1 je přepsaný #29; N12 zrušeno (tabulky, RLS a retence jsou v N1 a #73).

---

## 10. Pořadí do pilotu

Vlny a kritické cesty počítá `node docs/fable/system-nad-agentem-vlny.mjs [--check] [cíl …]` z tabulky `docs/fable/system-nad-agentem-blokovano.tsv` (dnešní „Blokováno“ všech otevřených issues plus změny z návrhu; `--check` ověří tabulku proti GitHubu; vlna = 1 + nejdelší řetěz otevřených blokací). **Výstup s datem je jen v příloze `system-nad-agentem-tickety.md`, část 4**, aby existovala jedna kopie. Z něj plyne:

- N15 (dokumenty) a N17a (worker a scheduler v docker-compose) jsou ve vlně 1 bez závislostí a jdou první: N15 před přepisem ticketů, N17a před Hlídačem (#39), tahy (N1) a pushem (#33), které na něm v tabulce čekají. N17b (VPS, zálohy, monitoring, LiveKit) blokuje telefon (#45) a gateway (N6).
- Kritická cesta smyčky A k telefonu #45 má délku 5 a vede přes N2 (`#21 → #22 → N1 → N2 → #45`, `N17a → #39 → #58 → N2 → #45`) nebo přes mobil (`#100 → #13 → #32 → #44 → #45`). #30 telefon neblokuje.
- Hlasový vstup #61 má délku 6 přes výlohu (`#22 → #23 → #24 → N6 → #61`) i přes krystalizaci (`N1 → N4 → N6 → #61`); nezdržuje smyčku A.
- Stropy N16 stojí na N4 a N2, Účet #82 na N16 (délka 6).

**Škrty, když nebude čas (navazuje na vizi 10):**

1. Živá krystalizace → jen finální průchod po domluvení (stejný kód bez oken; stabilizátor se nepoužije, otázky zůstanou). Je to zároveň automatická degradace při překročení rozpočtu, takže kód pro „jen finální průchod“ existuje tak jako tak.
2. Zeptej se paměti → pevné uložené otázky (#68 zúžit).
3. N13, N9, N11 v CI (ručně před pilotem).
4. Telefon a výloha nepadají. Pokud spike #18 ukáže latenci nad 2 s, záloha z ADR 0036 (model v platformě) jen pro telefon s naším scénářem jako daty; platforma pak volá naše nástroje přes HTTP a každé volání jde **pod stejnou bránou** (`ToolGate`, `Actions::run`, kontrola tvrzení) jako z našeho tahu.

---

## 11. K rozhodnutí zakladatelem

### 11.1 Rozhodnuto 2. 11. 2026

| # | Rozhodnutí zakladatele |
|---|---|
| K1 | Ano: pilot na Haiku 5.5 (Bedrock EU), volba po evalu N8. **Podmínka:** systém nesmí držet tvar odpovědi Anthropic; port a `model_calls` mají vlastní kanonický formát, převod jen v překladači (1.7), a zapracuje se do ticketů (N0a, N0b a tickety, které na tvar sahají). |
| K2 | Ano: Deepgram Nova-3 EU primární, Soniox EU záloha, ElevenLabs jen ve spiku N7. |
| K3 | **Otevřené.** LiveKit ano, pokud to nejde rozumně udělat přes VoIP a vlastní službu v Dockeru (klidně Node.js s open-source frameworky). Srovnání self-host variant v `system-nad-agentem-telefon.md`; po něm zakladatel vybere variantu a upraví se K11/N17b a #18. |
| K4 | Ano: vždy otázka, žádné pásmo. |
| K5 | Ano, bez potvrzení jen drobnosti; a musí být vidět, že se spolupráce zlepšuje: „Co se naučila“ v Dohodách a týdenní shrnutí v rozhovoru (4.3). |
| K6 | Ano: 100 / 300 Kč za kalendářní měsíc s degradací, živá krystalizace výchozí. |
| K7 | Ano: bez externí observability (Langfuse), ani po pilotu; stačí tabulky tahů a admin pohled. |
| K8 | Ano: univerzální port s překladači z N0a, které používá eval N8; produkční záložní provider až podle potřeby (1.7); účet Azure Data Zone EU založit předem. |
| K9 | Ano: přepis řeči jen na serveru, žádné rozpoznávání v mobilu. |
| K10 | Ano: 3 zprávy, které parťák zahájí sám, témuž zákazníkovi za den; zprávy na pokyn řemeslníka se nepočítají; odpovědi v rozhovoru bez stropu zpráv, 40 tahů na zákazníka za den. |
| K11 | Ano: N17a hned, N17b podle K3 do konce ledna 2027. |

### 11.2 Podklady k rozhodnutí

| # | Otázka | Doporučení |
|---|---|---|
| K1 | **Model pro pilot.** Haiku 5.5 na Bedrocku EU, GPT-6 Luna na Azure Data Zone EU, nebo Mistral Small 4? Žádný provider nepublikuje kvalitu češtiny; Haiku TTFT bez přemýšlení není publikované. | Rozhodnout po českém evalu (N8, 200 vstupů) a měření latence z EU do konce ledna 2027. Do té doby stavět na Haiku 5.5. |
| K2 | **Provider přepisu.** Deepgram EU vs. ElevenLabs Scribe (jediný s publikovanou českou WER, EU jen Enterprise) vs. Soniox EU. | Deepgram primární, Soniox záloha, ElevenLabs jen ve spiku na testovacích datech; rozhodne spike N7. |
| K3 | **Telefon: kde poběží LiveKit a kudy půjdou média.** Ověřeno 2. 11. 2026 v dokumentaci LiveKit (data residency, SIP region pinning, ceník): **datový region** (analytika, přepisy, nahrávky, observabilita) se volí při založení projektu a nejde změnit; **pinning signalizace a médií** je až od plánu **Scale (od 500 USD/měs.)** a musí ho zapnout LiveKit; týká se každého realtime spojení, u našeho self-hosted workera je to **předpoklad, který ověří #18 (e)**; **bez pinningu mohou média projít servery mimo EU, neukládají se tam** („routes media over the shortest available path and doesn't retain it“) a dokumentace sama říká, že omezení médií na EU je „optional hardening step, not a GDPR requirement“; **SIP se pinuje zvlášť** přes `<sub>.eu.sip.livekit.cloud` (protokolový pinning se na SIP nevztahuje). **Ceny:** plán Ship 50 USD/měs.; „agent session minutes“ platí jen pro agenta hostovaného v Cloudu; náš worker na VPS platí **WebRTC minuty** (150 000 v ceně, pak 0,0005 USD/min) a **SIP minuty** (5 000, pak 0,004 USD/min); self-hosted agenti platí za požadavek turn detection 0,50 USD/1 000 a adaptive interruption 1,20 USD/1 000 (#18 změří). Self-host SIP znamená `livekit-sip` (5060 + média 10000–20000 z internetu), `livekit-server` a **Redis** jako sběrnici, což je proti ADR 0035. **Právní rámec:** DPA LiveKit platí pro všechny plány (LiveKit Inc., San Francisco; DPF a záložně SCC), takže **rozdíl mezi (a) a (b) je v umístění médií, ne v právním režimu**. Všechny varianty jsou obrat proti ADR 0034, proto jen navržená změna. | Tři varianty, rozhodne zakladatel: **(a) LiveKit Cloud Ship + EU datový region + EU SIP endpoint**, 50 USD/měs. (≈ 110 Kč na firmu při 10 firmách, minuty pilotu v ceně, turn detection ≈ 2 USD/měs.), s **přiznaným tranzitem médií mimo EU bez uložení**; **(b) Scale s pinningem** `eu` (Francie, Německo), 500 USD/měs. (≈ 1 100 Kč na firmu), média v EU; **(c) self-host** SFU + SIP + Redis na EU VPS, ≈ 0 USD/měs. za platformu, vše v EU, ale proti ADR 0035 a další tři služby k provozu. Férové srovnání s US platformami: návrh je odmítl kvůli tomu, že EU rezidenci **dat** (nahrávky, přepisy) mají jen v Enterprise; varianta (a) má data v EU bez smlouvy a stejný právní režim (DPA + DPF/SCC) jako US platformy, jen **tranzit médií mimo EU je srovnatelný s tím, co u nich kryje SCC**, takže (a) je „EU uložení + tranzit pod DPA“, ne „vše v EU“. Doporučení pro pilot: **(a)** se zápisem tranzitu do zpracovatelské smlouvy a do „Kdo zpracovává váš hlas“, přechod na (b) při veřejném launchu nebo když právník tranzit odmítne; (c) jen kdyby zakladatel chtěl „vše v EU“ hned a přijal Redis. Agent worker (Python, LiveKit Agents) vždy vlastní na EU VPS, Deepgram EU + Azure TTS; přepojení jako odchozí SIP s `destination_country` `fr`/`de` (riziko hovoru mimo EU při výpadku regionu, #18); záloha SIP přes Telnyx AI Assistants s custom LLM. |
| K4 | **Řečená cena vs. ceník.** Pásmo věrohodnosti, nebo vždy otázka? | Vždy otázka u položek z ceníku; pásmo nepoužívat. Vztah ceny k řádku určuje model v poli `vztah`, kód jen reaguje. |
| K5 | **Paměť bez potvrzení.** Smí agent sám zapsat pozorování o zákazníkovi? | Smí, jen v režimu řemeslníka a jen s `affects_customer_or_money = false` (zařazuje model); v režimech zákazníka jen návrh „od zákazníka“. Sporné = návrh pravidla. |
| K6 | **Rozpočet LLM na firmu a živá krystalizace.** Měkký 100 Kč, tvrdý 300 Kč za kalendářní měsíc; při překročení měkkého stropu automatická degradace (živá krystalizace → finální průchod, zametač a konsolidace vypnuty). Typický provoz ≈ 45 Kč (rozhovory 20, kontrola tvrzení 2, karanténa 3, krystalizace 3, zametač 6, konsolidace 9, cache 2; kurz 21,8); extrémní diktování 60 min denně se stropy ≈ 77 Kč LLM + ≈ 260 Kč přepis (přepis je v ceně minut, ne ve stropu LLM). Vlastník stropů je N16. | Ano. Živou krystalizaci nechat v pilotu jako výchozí (typická cena je nízká, demo pro distribuci), s degradací v kódu. Pokud zakladatel chce nulové riziko ceny, výchozí je finální průchod a živost se zapíná per firma. Přepis u extrémního diktování zvážit jako součást minut v tarifu. |
| K7 | **Externí observabilita (Langfuse EU)** v pilotu? | Ne. Tabulky tahů a admin pohled stačí pro 10 firem. |
| K8 | **Záložní provider hned, nebo až podle potřeby?** | Port univerzální a eval přes překladače všech kandidátů; produkční záložní provider (konfigurace, failover) až když eval nebo výpadek ukáže potřebu. Azure účet s Data Zone EU založit předem. |
| K9 | **Přepis řeči přímo v mobilu (rozpoznávání Apple/Android) jako záloha bez signálu?** | Ne. Jedna cesta. |
| K10 | **Strop zpráv zákazníkovi v živém rozhovoru.** #36 dnes říká „čtvrtá zpráva za den → odmítnuto“, což by ukončilo chat ve výloze po třech odpovědích. | Strop počítat jen na zprávy, které parťák zahajuje sám (urgence, připomínky, Hlídač): 3 témuž zákazníkovi za den (#36). Zpráva na pokyn řemeslníka („napiš mu…“, diktát přes `tradesman_said`, #43) není zahájená parťákem a do stropu se nepočítá. Odpovědi v otevřeném rozhovoru a hovoru bez stropu zpráv, ale s denním stropem tahů na zákazníka (návrh 40, vlastník N16) jako ochrana proti smyčce a nákladům. |
| K11 | **Provoz pilotu.** Kde poběží API, queue worker, scheduler, gateway a agent worker telefonu; monitoring a zálohy. Dnes `docker-compose` spouští jen `artisan serve`, naplánovaný `holidays:check-coverage` z PR #91 (v mainu) nikde neběží a tahy stojí na workerech. | Dva tickety: **N17a** (hned, `ready-for-agent`): `queue:work database` a `schedule:run` jako služby v `docker-compose`, `retry_after` fronty delší než timeout tahu, `->onOneServer()` s database cache zámky a test, že naplánovaný příkaz běží právě jednou i se dvěma replikami. **N17b** (zakladatel): jeden EU VPS (Hetzner nebo OVH ve Frankfurtu/Paříži) s Caddy + php-fpm, worker a scheduler pod supervisorem, gateway (Node) a LiveKit agent worker (Python) jako další procesy, SFU a SIP **podle rozhodnutí K3** (N17b je parametrický: Cloud Ship, Cloud Scale, nebo self-host s Redisem), Postgres s denní zálohou mimo stroj a testem obnovy, nasazení z CI, uptime a alarmy na spend-cap 429, selhání jobů a volání bez ceny. Rozhodnout do konce ledna 2027, aby spiky #18 a N7 běžely na cílové topologii. |

---

## 12. Kde se rozcházím s dřívější prací Fable

- **`navrh-v2.md` 5.6 „bez SSE a bez streamování karty v MVP“ a „karta do 4 s“:** mění se jen částečně. Vize 5.3 chce živou krystalizaci a ADR 0034 Node bránu; tady je to okénková re-extrakce (model se nestreamuje po tokenech, ale změny slotů chodí po oknech). Tokeny se streamují jen řemeslníkovi v aplikaci; zákazník ve výloze i v telefonu dostává celou zprávu po kontrole tvrzení.
- **Navržené ADR 0022 (karta jako jediný zápis AI) a 0031 (dvoukroková extrakce + allowlist podle zdroje):** 0022 nahradil ADR 0038; 0031 se tady přijímá a rozšiřuje o bránu, režimy a tvrzení. Rozdíl: parťák smí podle ADR 0033 posílat ve scénáři sám, takže allowlist není „jen koncepty“, ale „jen scénář a samostatnost“.
- **Navržené ADR 0028 (registr nástrojů ve tvaru MCP, `laravel/ai`):** nepřijímá se. Vlastní smyčka nad portem z PR #92; MCP jen na hranici k třetím stranám po pilotu, jako nové rozhodnutí. Důvod v rešerši (část 1, A.3 a C).
- **Navržené ADR 0026 (Voxtral + Mistral Small jako EU primární):** Voxtral Transcribe 2 češtinu nemá a u verze 3 není seznam jazyků publikovaný (rešerše část 3), Mistral Small 4 nemá doložený strict JSON ani češtinu. Mistral zůstává levný fallback do evalu.
- **ADR 0034 „hotová hlasová platforma“:** mění se na orchestraci LiveKit Agents s vyměnitelnými částmi (8.1), jako samostatná změna ADR.
- **ADR 0037 (krystalizace v TypeScriptu):** nahrazuje se celé. Z PR #93 se přebírá: stavy slotu, oprava s `predchozi`, událost „začátek nahrávky“, minuty na tisíciny hodiny, 86 vět a tabulka peněz jako eval. Nepřebírá se nic z parseru, fuzzy shody ani zarovnání přepisů; pravidla výkladu předložek jdou z kódu do promptu a evalu.
- **Vize 5.3 „local-first, hybridní“:** mění se na online a serverový přepis; monotónní rozhraní zůstává, drží ho PHP a schéma, ne TS v mobilu.
