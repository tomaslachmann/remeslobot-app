# Systém nad agentem: návrh architektury parťáka

> Návrh Fable, 1. 11. 2026. Vychází z rozhodnutí zakladatele z téhož dne (online aplikace, agent jako jádro, žádný ručně psaný parser češtiny, deterministický kód jen tam, kde agent rozhodovat nesmí) a z rešerše `docs/fable/system-nad-agentem-reserse.md`. Dopad na tickety je v `docs/fable/system-nad-agentem-tickety.md`. Nic z toho zatím neplatí: issues, ADR, vize ani `CONTEXT.md` se mění až po schválení.
>
> Co je v návrhu označené **(ověřit)**, nejde rozhodnout od stolu a rozhodne spike nebo eval. Fakta o kódu a issues jsou ověřená čtením k 1. 11. 2026 (main `3fddc4a`, PR #92 `0a87831`, PR #93 `12ff123`, 89 otevřených issues).

---

## 0. Shrnutí v jedné stránce

1. **Jeden parťák, jedno jádro.** Tah parťáka je jedna smyčka v Laravelu (`App\Domain\Assistant`) nad portem `App\Domain\Ai\Model` z PR #92. Kanál (rozhovor s řemeslníkem, výloha, mail, SMS, telefon, Hlídač) je jen **režim**: jiný seznam povolených nástrojů, jiný rozpočet latence, jiný krátký blok instrukcí za sdíleným cachovaným prefixem. Prompt se nepíše pětkrát.
2. **Agent chce, kód rozhodne.** Model volá nástroje („pošli zákazníkovi zprávu“, „podrž termín“, „vystav fakturu“). O tom, jestli se nástroj provede hned, stane se návrhem ke schválení, nebo se odmítne, rozhoduje deterministická **brána nástrojů** podle režimu, scénáře, samostatnosti a pevných hranic. Model nikdy nevybírá mezi „udělej“ a „navrhni“; dozví se výsledek v `tool_result`. Peněžní a nevratné akce jdou vždy přes návrh s podpisem zařízení (`RequiresSignature`), tak jak už to `Actions::run` umí.
3. **Návrh je odložený příkaz, ne zastavený agent.** Nástroj `propose_*` uloží návrh a vrátí „návrh čeká“; agent pokračuje (zákazníkovi: „potvrzení pošlu, až to Franta schválí“). Schválení je samostatná událost, kterou provede kód a vloží do rozhovoru. Agent nikdy nečeká na člověka v otevřeném běhu. Totéž platí pro otázky řemeslníkovi.
4. **Krystalizace bez parseru.** Přepis streamuje server (Deepgram Nova-3 přes EU endpoint, záloha Soniox EU). Každé 2–3 s nebo na pauze dostane model celý dosavadní přepis a předchozí blok a vrátí blok ve strict JSON schématu. **Stabilizátor slotů je deterministický kód v PHP**: slot ztuhne po dvou shodných průchodech přes pauzu, ztuhlý slot se mění jen explicitní opravou, kterou model vrátí jako strukturované pole s citovanou frází, nejasnost je otázka. Ceny model nevyrábí: vrací `polozka_id` z ceníku a množství, částky počítá `DocumentTotals`. Balíček `packages/krystalizace` v TypeScriptu padá, ADR 0037 se nahrazuje.
5. **Paměť v Postgresu bez embeddingů.** Tabulka `memories` z datového modelu, vybavování deterministicky podle subjektu (člověk, zakázka, řemeslník) plus `unaccent` + `pg_trgm` pro „zeptej se paměti“. Embeddings až s hledáním ve volném textu (fáze 2), pgvector ve stejné databázi, pod stejnou RLS. Žádná externí paměťová služba.
6. **Bezpečnost v kódu.** Obsah zákazníků (mail, SMS, přepis hovoru, sdílení) vstupuje do modelu jen jako `tool_result` v JSON obalu se zdrojem; před hlavním tahem projde karanténní extrakcí do strict schématu s `injection_suspected`. Příjemci zpráv, částky a identifikátory se berou z databáze, nikdy z textu. Pevné hranice, podpis, RLS a `action_invocations` už existují a zůstávají jediným místem, kde se o penězích a odeslání rozhoduje.
7. **Modely pro pilot:** Claude Haiku 5.5 přes Bedrock EU (geo profil `eu.`, zdroj `eu-central-1`) pro všechny tahy, s `effort: low` a vypnutým přemýšlením u telefonu a živé krystalizace; Sonnet 5.5 pro pravidlo z věty, ceník z fotky, denní zametač a karanténu mailů. Záložní provider GPT-6 Luna na Azure Data Zone EU, adaptér se píše až po evalu. **Rozhodnutí o modelu padne až po českém evalu na 200 vstupech** (K1).
8. **Eval sada je součást produktu.** Tři vrstvy: deterministické invarianty (100 %), outcome sada nad seedovanou databází (pass^3), rubriky LLM-soudce jako trend. Věty a tabulka peněz z PR #93 jsou první případy krystalizace. Red-team injekcí v CI přes promptfoo proti skutečnému endpointu.
9. **Online aplikace.** Offline fronta padá z definice hotovo, z ADR 0038, z navrženého ADR 0025 i z ticketů #32, #83. Bez signálu mobil ukáže poslední načtená data a „nejsi online“. Telefon jako kanál funguje bez signálu řemeslníka dál (přesměrování dělá operátor). Idempotence a verze agregátů zůstávají kvůli dvěma zařízením a opakovaným požadavkům.
10. **Dopad na tickety:** 89 otevřených: 61 beze změny, 23 přepsat (z toho 3 rozdělit), 5 zavřít; 16 nových. Kritická cesta do pilotu: PR #92 → N0 (rozšíření portu) → N1 (jádro tahu, nahrazuje #29) → N2 (brána nástrojů) → N3 (karanténa) → #30 → výloha a telefon; krystalizace je paralelní větev N7 → N6 → N4 → N14 → N5 → #61.

---

## 1. Agentní jádro: tah parťáka

### 1.1 Pojmy

- **Tah** (`AssistantTurn`): jedna reakce parťáka na podnět (zpráva zákazníka, diktát, otázka řemeslníka, událost Hlídače). Tah je jeden **běh** (`AssistantRun`) s několika **kroky** (`AssistantRunStep`: volání modelu, volání nástroje, výsledek nástroje, návrh, událost). Běh a kroky jsou tabulky; z nich jde přehrát ladění i eval.
- **Režim** (`AssistantMode`): v jakém kanálu a za koho tah běží. Pět režimů: `tradesman` (rozhovor s řemeslníkem v aplikaci), `customer` (výloha, mail, SMS, sdílená zpráva), `phone` (hovor), `watcher` (Hlídač a zametač na pozadí), `dictation` (živá krystalizace). Režim určuje seznam nástrojů, model a rozpočet, ne osobnost.
- **Brána nástrojů** (`ToolGate`): deterministický kód, který každé volání nástroje převede na jedno z: proveď hned, udělej z toho návrh (oznámení, otázka, schválení), odmítni. Model dostane výsledek vždy jako běžný `tool_result`.
- **Blok** (`Block`): strukturovaný výsledek krystalizace se sloty (viz 3).

Pojmy Návrh, Krok, Deník, Scénář, Pravidlo, Samostatnost, Pevná hranice, Paměť a Diktát zůstávají z `CONTEXT.md` beze změny.

### 1.2 Jak vzniká kontext

Kontext skládá deterministická funkce `TurnContext::build(Actor, AssistantMode, Subject)`. Model nedostává databázi, dostává vrstvy v pevném pořadí, aby prefix šel cachovat (Anthropic cache funguje v pořadí nástroje → systém → zprávy a minimum je 512 tokenů u modelů 5.5, viz rešerše, část 4, oddíl 1):

| Vrstva | Obsah | Cache | Kdo ji dělá |
|---|---|---|---|
| 1 Nástroje | definice nástrojů režimu, všechny `strict: true`, stabilní pořadí, verzované spolu s promptem jako `agent_version` | 1 h | katalog nástrojů (2) |
| 2 Sdílený systém | osobnost (jméno, tykání/vykání, „jsem AI“), ústava parťáka, politika nedůvěryhodného obsahu, formát odpovědí | 1 h | soubor v repu, verzovaný |
| 3 Režim | 10–30 řádků: co v tomto kanálu dělat a nedělat, rozpočet (stručnost, jeden nástroj na tah u zákazníka) | 1 h | soubor v repu |
| 4 Firma | profil (obor, plátce DPH, pracovní doba), **scénář** jako data (`Script::for(firma, člověk, kanál, teď)` z #28: potvrzené položky ceníku, volné časy zaměření, otázky oboru, šablony), kanonické věty aktivních pravidel, souhrn samostatnosti, jméno parťáka | 5 min | moduly Scénář, Ceník, Kalendář, Hlídač |
| 5 Subjekt | člověk a jeho role, zakázka a stav, paměť k subjektu (5), poslední zprávy místnosti jako JSON se zdrojem | ne | `MemoryRecall`, Místnost |
| 6 Vstup | aktuální zpráva, diktát, událost; vždy v `tool_result`-stylu obalu `{source, received_at, body}` pokud nejde od řemeslníka | ne | adaptér kanálu |

Vrstvy 1–3 jsou pro všechny firmy stejné, vrstva 4 pro všechny tahy jedné firmy v pěti minutách. U firem s desítkami zákazníků se celá paměť k subjektu vejde; `search_memory` nástroj je pro dotazy napříč.

### 1.3 Smyčka

```mermaid
flowchart TD
  A[Podnět: zpráva, diktát, událost] --> B[Adaptér kanálu: normalizace, režim, subjekt]
  B --> Q{Obsah od třetí strany?}
  Q -- ano --> K[Karanténní extrakce: strict JSON, injection_suspected]
  Q -- ne --> C
  K --> C[TurnContext::build]
  C --> R[(assistant_runs: nový běh)]
  R --> M[Model::reply, stream textu do kanálu]
  M --> T{tool_use?}
  T -- ne --> O[Odpověď do kanálu, krok do deníku, běh hotov]
  T -- ano --> G[ToolGate::decide]
  G -- proveď --> X[Actions::run jako Assistant nebo čtecí dotaz]
  G -- navrhni --> P[Proposals::raise: oznámení / otázka / schválení]
  G -- odmítni --> D[tool_result is_error s důvodem]
  X --> S[(assistant_run_steps)]
  P --> S
  D --> S
  S --> L{Limit kroků režimu?}
  L -- ne --> M
  L -- ano --> O
```

Vlastnosti smyčky:

- **Vlastní tenká smyčka v PHP**, ne framework. Důvody v rešerši (část 1, A.3): stav musí být v našich tabulkách pod RLS, schválení řešíme vlastním agregátem návrhu, `laravel/ai` 1.x je mladé a jeho konverzační tabulky bychom museli dovybavit `company_id`, RLS a výmazem. Port z PR #92 (`Prompt`, `Reply`, `Tool`, `ToolCall`, `ToolResult`, stream přes `$onText`, `FakeModel`, záznam `model_calls`) je správný základ. Port se rozšíří (N0): `Tool` dostane `strict`, `Prompt` dostane `outputSchema`, `effort`, `thinking` a označení cachovatelných segmentů; adaptér to přeloží na parametry providera.
- **Jeden běh = jeden job** `RunAssistantTurn` s `ShouldBeUnique` na klíč (firma, subjekt), aby v jedné místnosti neběžely dva tahy naráz. Výjimky: telefon a živá krystalizace běží synchronně se streamem (gateway drží spojení, Laravel odpovídá SSE), protože latence rozhoduje.
- **Strop kroků podle režimu:** zákazník a telefon 3 volání nástrojů, řemeslník 6, Hlídač 3, krystalizace 1. Po stropu se běh ukončí a vznikne otázka řemeslníkovi, nikdy nekonečná smyčka.
- **Jeden nástroj na tah u zákazníka** (`disable_parallel_tool_use`): jednodušší audit, žádné dvě zprávy v jednom tahu.
- **Idempotence:** `assistant_run_steps.tool_use_id` je UNIQUE; opakovaný job po pádu nástroj neprovede podruhé. Doménové akce navíc dostávají `idempotencyKey = tool_use_id`.
- **Výsledek nástroje je vždy instruktivní text**, i při odmítnutí: „Tahle částka je mimo ceník, vznikla otázka řemeslníkovi #123. Zákazníkovi řekni, že přesnou cenu potvrdí pan Hájek.“ Model se tak nemusí učit hranice, dozví se je.

### 1.4 Kdy jedná sám, kdy navrhne, kdy se zeptá

O tom rozhoduje brána, ne model. Vstupy brány: nástroj a jeho třída rizika, režim, aktér, výsledek scénáře (`Script`), samostatnost pro druh práce a rozsah (`autonomy_settings`), pevné hranice (`HardLimit` v `Actions::run`).

| Třída nástroje | Příklady | `tradesman` | `customer`, `phone` | `watcher` |
|---|---|---|---|---|
| čtení | hledej člověka, volné časy, stav zakázky, paměť, ceník | hned | hned (jen subjekt) | hned |
| zápis bez dopadu ven | zapamatuj, přidej do zápisníku, založ člověka, poznámka k zakázce | hned, krok do deníku | hned, jen k subjektu | hned |
| ven k zákazníkovi, ve scénáři | odpověz zákazníkovi, podrž zaměření, potvrzení termínu, urgence podle šablony | hned (řemeslník to řekl) | **podle samostatnosti**: `ask` → schválení, `do_and_tell` → odesláno s oknem na vrácení + oznámení, `alone` → odesláno | podle samostatnosti pravidla |
| ven k zákazníkovi, mimo scénář | sleva, reklamace, termín práce, slib | otázka řemeslníkovi s volbami | **vždy** „předám řemeslníkovi“ + otázka | otázka |
| peníze a nevratné | vystav doklad, dobropis, cena mimo ceník, změna ceníku, smazání, storno, eskalace dluhu | schválení s podpisem | odmítnuto (nástroj v režimu není) | schválení s podpisem |
| otázka řemeslníkovi | `ask_tradesman(question, options)` | otázka v rozhovoru | otázka (zákazník dostane „ozvu se“) | otázka |

Dvě pojistky navíc: strop zpráv zákazníkovi a tiché hodiny kontroluje modul odchozích zpráv před odesláním (#36), ne brána; a pevné hranice v `Actions::run` platí i pro akci, kterou brána pustila (brána chrání před zbytečným voláním, `Actions` je skutečná hranice).

### 1.5 Jeden agent, pět režimů

| Režim | Vstup | Výstup | Nástroje navíc | Model a rozpočet |
|---|---|---|---|---|
| `tradesman` | text nebo přepis diktátu v rozhovoru, odpověď na návrh | text, bloky (den, nabídka, faktura, výměra), návrhy | všechny čtecí, zápisník, paměť, návrhy, `ask_tradesman` | Haiku 5.5, effort medium; cíl 2 s do první věty |
| `customer` | zpráva z výlohy, mailu, SMS, sdílená zpráva (po karanténě) | zpráva do místnosti (přes #36), návrhy řemeslníkovi | `reply_customer`, `hold_survey`, `handoff_to_tradesman`, čtení subjektu | Haiku 5.5, effort low; výloha streamuje přes gateway |
| `phone` | průběžný přepis z hlasové platformy (ADR 0036) | text k vyslovení (stream), tytéž nástroje | jako `customer` + „přepoj na řemeslníka“, „vezmi vzkaz“ | Haiku 5.5, effort low, thinking disabled, `max_tokens` malý; přemosťovací fráze z kódu při volání nástroje |
| `watcher` | událost nebo čas + pravidlo (ADR 0032) | text zprávy nebo návrhu; zametač: návrhy | jen `propose_*` a čtení | Haiku 5.5 pro texty; Sonnet 5.5 pro zametač jednou denně, Batch |
| `dictation` | okno přepisu + předchozí blok | blok (strict JSON) | žádné | Haiku 5.5, effort low, thinking disabled; finální průchod effort medium |

Hlídač zůstává deterministický (ADR 0032): pravidla vyhodnocuje čistá funkce, model jen píše text zprávy a zametač navrhuje. To se nemění.

### 1.6 Volba modelů, latence a cena za tah

Z rešerše (část 2): žádný provider nepublikuje kvalitu češtiny, TTFT Haiku 5.5 bez přemýšlení není publikované, Anthropic přímo nemá EU rezidenci (jen Bedrock geo profil nebo Google Cloud `eu`). Proto:

- **Pilot:** Claude Haiku 5.5 na Bedrocku, geo profil `eu.anthropic.claude-haiku-5-5` ze zdroje `eu-central-1` (z Londýna nebo Curychu by profil zahrnul UK a CH). Sonnet 5.5 pro čtyři úlohy: pravidlo z věty (#57), ceník z fotky (#63), zametač, karanténa mailů. Opus ne (nejde vypnout přemýšlení, dvojnásobná cena Sonnetu).
- **Záloha:** GPT-6 Luna na Azure Data Zone EU (`swedencentral` nebo `germanywestcentral`). Adaptér `OpenAiResponsesAdapter` se napíše až po evalu; port musí být od začátku neutrální (1.7).
- **Latence:** telefon cíl 1 s do prvního slova jako medián tahů bez nástroje; tahy s nástrojem kryje přemosťovací fráze z kódu („Moment, podívám se do kalendáře.“). Výloha a aplikace 2 s do první věty. Krystalizace: přepis živě, blok do 1 s po okně. Všechno **(ověřit)** ve spiku #18 z EU VM.
- **Cena:** podle rešerše (část 2, §10) vychází typický pilotní provoz na **≈ 22 Kč na firmu a měsíc** za LLM (Haiku + 5 % eskalací na Sonnet), s Lunou ≈ 16 Kč, s Mistral Small 4 ≈ 13 Kč. Telefon bez LLM ≈ 0,5–0,8 Kč/min na LiveKit + Telnyx + Deepgram + Azure TTS, hostované platformy ≈ 2 Kč/min (část 3). LLM není položka, která rozhoduje; rozhoduje čeština a latence.
- **Strop:** měkký limit 60 Kč na firmu a měsíc (upozornění zakladateli), tvrdý 200 Kč (parťák přepne do úsporného režimu jako po konci zkušebního období). Měří se z `model_calls.cost_microusd`, které už PR #92 zapisuje.

### 1.7 Port neutrální vůči providerovi

`App\Domain\Ai` zůstává jediné místo, kde se mluví s modelem. Pravidla:

- Doménový tvar: `Prompt {system segments, messages, tools, outputSchema?, effort, thinking, maxTokens}` a `Reply {content blocks, stopReason, usage}`. Adaptér (`BedrockModel` z PR #92, později `OpenAiResponsesModel`) překládá cache breakpointy, `strict`, `output_config`, effort, region.
- Schémata nástrojů a výstupů se píší v **průniku omezení** Anthropic a OpenAI: `additionalProperties: false`, všechny vlastnosti v `required` (volitelné přes `null`), bez rekurze, bez `minimum/maximum/minLength`; číselné a délkové kontroly dělá PHP po parsování. Odpověď se vždy validuje lokálně, i když provider slibuje strict.
- Prompty jsou čistý text bez provider-specifického značkování; rozdíly v chování se řeší evalem, ne větvením.
- Stream má jednotné události (`textDelta`, `toolCallStart`, `toolCallDelta`, `toolCallEnd`, `done`); gateway a hlasová platforma vidí jen je.
- Failover: nejdřív degradace modelu v téže platformě (Sonnet → Haiku), teprve pak jiná platforma (cache se ztratí). Na 429 se spend limitem se neretryuje, alarmuje se.

---

## 2. Nástroje

### 2.1 Co je nástroj

Nástroj je jedna z dvou věcí: **čtecí dotaz** (modul vystaví funkci, která vrátí jen to, co by uživatel viděl; v režimu zákazníka jen data subjektu) nebo **doménová akce přes `Actions::run` s aktérem `Actor::assistant(companyId)`**. Nic jiného. Žádný nástroj nemá vlastní přístup k databázi; architektonický test to hlídá stejně jako dnes zápis mimo akce.

Katalog nástrojů (`App\Domain\Assistant\Tools`) je PHP třída na nástroj: `name`, `description` (s příklady a hranicemi, podle „Writing tools for agents“), `inputSchema` (JSON Schema v průniku), `risk` (`read`, `write_internal`, `outbound_in_script`, `outbound_out_of_script`, `money_or_irreversible`, `ask`), `modes` (kde je dostupný), `handle(args, TurnContext): ToolOutcome`. Brána čte `risk` a `modes`; `handle` se volá, až když brána řekne „proveď“.

Verzování: sada nástrojů a prompt jsou jeden `agent_version` (git hash + číslo); mění se spolu, stabilní pořadí (kvůli cache); breaking změna schématu = nový název (`issue_invoice_v2`) s přechodným obdobím; návrh uložený v databázi nese `agent_version`, aby šel provést i po změně. MCP se interně nepoužívá; `laravel/mcp` přijde v úvahu až pro cizí klienty po pilotu (navržený ADR 0028 zůstává odložený).

### 2.2 Jak brána a pevné hranice zastaví nástroj

1. **Brána** (`ToolGate::decide`): nástroj není v režimu → `is_error` „tohle v tomhle kanálu neumím“; třída `money_or_irreversible` → vždy návrh typu schválení s `requires_signature = true`; třída `outbound_in_script` → `Script` potvrdí, že obsah je ve scénáři (cena z potvrzené položky, čas z volných slotů, šablona), pak samostatnost rozhodne hned/oznámení/schválení; `outbound_out_of_script` → návrh typu otázka a zákazníkovi věta o předání; `ask` → návrh typu otázka.
2. **`Actions::run`**: i když brána řekla „proveď“, akce projde `HardLimit::check(Actor, Action)` (parťák nevystaví doklad, nepotvrdí termín za řemeslníka, nepotvrdí platbu, nedá slevu), kontrolou podpisu u `RequiresSignature`, idempotencí a RLS s příznakem akce. Odmítnutí se zapíše do `action_invocations` jako `rejected_hard_limit`, což je v deníku „zahodil“.
3. **Odchozí zpráva** (#36): tiché hodiny, strop zpráv, režim „mluvím jen já“, okno na vrácení. Platí pro každou zprávu parťáka bez ohledu na to, kdo ji vyvolal.

Tři vrstvy jsou záměrně redundantní: brána dává modelu srozumitelný výsledek, `Actions` je skutečná hranice, odchozí modul je hranice vůči zákazníkovi. Kdyby brána měla chybu, `Actions` zastaví peníze; kdyby `Actions` pustila zprávu, #36 ji zastaví v tichých hodinách.

### 2.3 Jak vzniká návrh a krok v deníku

- Nástroj `propose_*` (nebo rozhodnutí brány) volá `Proposals::raise(type, subject, payload)` (#31). Návrh nese `payload_hash` (podpis zařízení se ověřuje proti němu), `group_key` (seskupení oznámení), `agent_version`, `run_id` a `tool_use_id` (UNIQUE, idempotence).
- Rozhodnutí řemeslníka (`Proposals::answer`, `UPDATE … WHERE status = 'pending'`) spustí **deterministický exekutor**: provede doménovou akci s aktérem řemeslníka (nebo parťáka, pokud je to jen „pošli, jak jsi navrhla“), zapíše krok `did` do deníku s `proposal_id` a `rule_version_id`, a vloží do místnosti nebo rozhovoru událost „schváleno“, na kterou navazuje nový tah (zákazníkovi odejde potvrzení). Zamítnutí vloží „zamítnuto“ a agent odpoví zákazníkovi podle toho.
- Každé provedené volání nástroje je krok `did` nebo `proposed`; odmítnutí bránou nebo `Actions` je `discarded`. Deník „Co udělala Bára“ (#66) čte `assistant_steps` a `action_invocations`, nic nového nepotřebuje.
- Expirace: otázka se připomene jednou po 2 h, schválení nevyprší (datový model 9.3). Expirace rezervace zaměření je pravidlo Hlídače (#41), ne agenta.

---

## 3. Porozumění řeči: krystalizace bez parseru

### 3.1 Cesta přepisu

```
telefon (mikrofon, 16 kHz PCM)
  --WebSocket--> Node gateway (apps/gateway)
                   --WebSocket--> Deepgram Nova-3, wss://api.eu.deepgram.com (language=cs, keyterm: jména lidí a názvy položek ceníku firmy, smart_format)
                   <-- částečný / finální přepis
  <-- gateway: živý text do telefonu okamžitě
  gateway každé 2–3 s nebo na pauze (VAD finální segment): POST /assistant/dictations/{id}/windows {transcript_so_far, seq}
                   Laravel: tah v režimu dictation -> blok -> stabilizátor -> stav slotů
  <-- gateway: stav bloku do telefonu (SSE z Laravelu relé do WS)
domluveno: POST .../finish -> finální průchod -> otázky -> blok ke schválení (návrh)
```

- Přepis **jen ze serveru**. Rozpoznávání v telefonu padá: aplikace je online, jedna cesta znamená jedny testy, a keyterm prompting (jména, položky ceníku) umí jen serverový přepis. Spike #16 se mění na výběr providera přepisu na vlastní sadě nahrávek **(ověřit)**: Deepgram Nova-3 EU (primární, čeština v realtime, EU GA bez smlouvy, 0,0077 USD/min), Soniox stt-rt-v5 EU (záloha, 4× levnější, EU region přes support), ElevenLabs Scribe v2 Realtime (jediný s publikovanou českou WER 3–5 %, ale EU jen Enterprise; v pilotu jen na testovací data), Azure cs-CZ (nejpomalejší finalizace).
- Gateway zůstává tenká (ADR 0034): relé audia, relé událostí, žádná logika, žádná databáze. Rozhraní `StreamingTranscriber {open, sendPcm, onPartial, onFinal, close}` se třemi adaptéry.
- Latence: přepis vidí řemeslník do 300 ms od slova (Deepgram), blok 0,5–1 s po okně. Hovor jde stejnou cestou, ale přes hlasovou platformu (4.3 níže, ADR 0036).

### 3.2 Strukturovaný výstup

Model dostane: schéma bloku, kontext firmy (vrstva 4: potvrzené položky ceníku s `id`, jednotkou a cenou; lidé s `id`), předchozí blok se stavem slotů, celý dosavadní přepis, instrukci „měň pole jen při nové evidenci; ztuhlý slot měň jen výslovnou opravou a cituj ji“. Vrátí blok (strict `output_config.format`):

```
Block {
  veta: 'faktura' | 'nabidka' | 'polozka' | 'termin' | 'vymera' | 'zapisnik' | 'nejasne'
  kdo: { person_id | null, receno: string | null }
  radky: [{ polozka_id | null, nazev_receno, mnozstvi: number | null, jednotka: 'm2'|'bm'|'ks'|'h'|null,
            cena_recena: { castka_halere, vztah: 'za_jednotku' | 'za_radek' | 'nejasne' } | null }]
  termin: { den, cas, druh } | null
  plochy: [{ nazev, delka_mm, sirka_mm, dvere: number }]   // výměra
  opravy: [{ slot: 'kdo' | 'radky[1].mnozstvi' | ..., predchozi, nova, citace: string }]
  nejasne: [{ slot, moznosti: [...], otazka: string }]
  zbytek: string | null
}
```

Model **nevrací částky za položky z ceníku** (jen `polozka_id` a množství), nevrací součty ani DPH. Hodiny vrací jako desetinné číslo v hodinách. Rozměry v milimetrech.

### 3.3 Deterministický stabilizátor slotů

Běží v Laravelu (`App\Domain\Crystallization\Stabilizer`), čistá funkce `(SlotState, Block, WindowMeta) → SlotState`:

- Každý slot je `kandidat`, `ztuhly`, nebo `nejasny` s hodnotou, textem a `oprava`. Slot ztuhne, když má stejnou hodnotu ve dvou po sobě jdoucích oknech a mezi nimi byla pauza (finální segment z přepisu). Jednoznačná shoda (`person_id`, `polozka_id`) je podmínka ztuhnutí, ne důvod.
- **Ztuhlý slot se změní jen tehdy, když ho model uvede v `opravy` a `citace` je podřetězec aktuálního přepisu.** Podřetězec není parser: kód nehledá slova „teda“ ani „ne“, jen ověřuje, že model necituje nic, co nezaznělo. Změna nese `oprava.predchozi`, UI ji ukáže. Cokoli jiného, co model na ztuhlém slotu změní, kód zahodí a zapíše do běhu jako „model přepsal ztuhlý slot“ (metrika evalu).
- `nejasne` z modelu se stane nejasným slotem; po domluvení vznikne jedna otázka na slot, odpověď v další nahrávce jde stejnou cestou (model dostane otázku a odpověď, vrátí blok s doplněným slotem).
- Zamčení řemeslníkem (ťuknutí na slot) je stav `zamceny`: posílá se modelu jako „locked“, kód změnu ignoruje vždy.

Částky: `Totals::preview(Block, PriceList)` v PHP: položky z ceníku cenou ceníku, volný text cenou řečenou, celkem přes `DocumentTotals` (ADR 0039) s `price_basis` a DPH firmy. Náhled je označený jako náhled; závazek vzniká až vystavením.

### 3.4 Výslovné opravy, nejasnosti, ceny a pásmo věrohodnosti

- Oprava mění právě jeden slot; model, který v jedné `opravy` položce vrátí dva sloty, dostane obě zahozené a kód se po domluvení zeptá.
- Řečená cena u položky ceníku: pokud `cena_recena` existuje a liší se od ceníku, kód **nic nepřepočítá** a vytvoří nejasný slot s otázkou „Vinyl: ceník 350 Kč/m², řekl jsi 380. Kterou?“; odpověď „380“ je jednorázová (`origin: said`), odpověď „změň ceník“ je návrh schválení změny ceníku. Pásmo věrohodnosti se **nepoužívá** u položek z ceníku (vždy otázka); u volného textu s množstvím > 1 a bez předložky je `vztah: 'nejasne'` povinný výstup modelu a kód se ptá (viz tabulka z issue #59, body A „NOVĚ“). Doporučení zakladateli v K4.
- Minuty na tisíciny hodiny (half-up) zůstávají z rozhodnutí PR #93: množství v dokladu je `numeric(12,3)`.

### 3.5 Živost mezi pauzami

Telefon ukazuje přepis okamžitě (streaming z gateway), blok se aktualizuje po oknech; sloty mají tři vzhledy (kandidát šedý, ztuhlý plný, nejasný s otazníkem), změna ztuhlého slotu opravou krátce zvýrazní jen ten slot. Nic nebliká, protože mezi okny se nic nemění. Po „domluveno“ přijde finální průchod a buď otázky, nebo blok k potvrzení; faktura a nabídka s cenou chtějí podpis zařízení (#50).

### 3.6 Výměra (#60)

Model vrací `plochy` (název, délka, šířka v mm, počet dveří); kód `Measurement::compute(plochy, waste_bp)` v PHP spočítá plochu, obvod, běžné metry lišt bez dveří (šířka dveří z nastavení firmy, výchozí 800 mm) a prořez. Golden fixtures v JSON jsou jen pro PHP (TS část padá s balíčkem). Z výměry vzniká nabídka a nákup jedním potvrzením (#62) beze změny.

---

## 4. Paměť

### 4.1 Co si Bára pamatuje a jak se to ukládá

Tabulka `memories` z datového modelu §3 (`subject_type` člověk / zakázka / řemeslník / bez vazby, `text`, `origin` said / observed / seznámení, `origin_ref`, `forgotten_at`) stačí; přibývá `kind` (`fact`, `preference`, `vocabulary`) a `valid_until` pro dočasné věci („do pátku jsem pryč“ je nepřítomnost, ne paměť, ale „klíče pod rohožkou do konce zakázky“ ano) a `text_tsv` pro hledání.

Kdo zapisuje:

- **Agent nástrojem `remember(subject, kind, text)`** během tahu, když řemeslník něco řekne (`origin: said`) nebo když je to pozorování bez dopadu na zákazníka nebo peníze (`origin: observed`, např. „Novák odpovídá až večer“). Zapsaná paměť je vidět v Dohodách, oddíl „Co se naučila“, a jde zapomenout větou.
- **Pravidlem, ne pamětí**, je cokoli, co mění chování k zákazníkovi nebo peníze (ADR 0032 a vize 4.2). Nástroj `remember` to odmítne instruktivně: „Tohle je pravidlo, použij `propose_rule`.“ Rozlišení dělá kód podle `kind` a podle toho, jestli text obsahuje částku nebo odkaz na akci; hranice je hrubá a stačí: sporné případy skončí jako návrh pravidla, který řemeslník potvrdí nebo zahodí.
- **Noční konsolidace** (režim `watcher`, Sonnet 5.5, Batch): z uzavřených rozhovorů dne vytáhne kandidáty na `preference` a `vocabulary` („kolínko = přechodová lišta“) a uloží je jako `observed`; cokoli o zákazníkovi nebo penězích jde jako návrh. Napříč firmami nikdy (vize 4.2).
- **Zápisník** (#70) není paměť: nákup, úkol a připomínka jsou vlastní agregáty s odškrtnutím.

### 4.2 Jak se vybavuje

- Deterministicky: `MemoryRecall::for(subject)` vloží do vrstvy 5 všechny nezapomenuté paměti k člověku, k jeho otevřeným zakázkám a k řemeslníkovi (s limitem 60 položek, nejnovější první). U pilotních firem je to desítky řádků.
- Nástrojem `search_memory(query)` a hledáním „Zeptej se Báry“ (#68): `unaccent` + `pg_trgm` (`word_similarity`) přes `memories.text`, jména, názvy zakázek a položek; model sestaví strukturovaný dotaz (#68 beze změny), kód ho provede, výsledkem jsou záznamy s trvalou adresou. Český hunspell slovník pro FTS zvážit až podle výsledků pilotu **(ověřit)**.
- **Embeddings v pilotu ne.** Rešerše (část 1, B.2 a část 3, oddíl D): desítky až stovky záznamů na firmu, dotazy sdílí slova, přidaná hodnota malá, cena (externí provider, synchronizace při výmazu) nenulová. Schéma je připravené: text v samostatném řádku s ID, pgvector 0.8 lze přidat do téže tabulky, exaktní scan nad RLS-filtrovanou množinou, HNSW až od desítek tisíc řádků. Mem0, Zep, Letta ne (další služba, Python, bez doložené EU rezidence, neřeší oddělení firem).

### 4.3 Kdo paměť opravuje

Řemeslník větou („tohle zapomeň“, „ne, Novák odpovídá hned“) v rozhovoru nebo ťuknutím v Dohodách; oprava je nová paměť s `supersedes` a stará dostane `forgotten_at`. Agent sám paměť nepřepisuje, jen přidává; konsolidace smí sloučit duplicity stejného `kind` a subjektu (krok v deníku).

### 4.4 Retence, výmaz, oddělení firem

- Paměť k člověku se maže při výmazu člověka (ADR 0040, #73) v téže transakci jako zprávy. Paměť k zakázce žije s zakázkou, k řemeslníkovi do smazání účtu.
- `assistant_runs` a `assistant_run_steps` obsahují vstupy modelu, tedy osobní údaje: retence 30 dní jako `model_calls` (K7), mazání retenční rolí; výmaz člověka maže i kroky s jeho subjektem. Eval sada z reálných záznamů je zasažena výmazem (#73).
- RLS podle `company_id` na všech tabulkách agenta; `model_calls` už má vlastní politiky (ADR 0035, upřesnění z #92). Učení napříč firmami jen jako agregované vzorce bez textů (vize 4.2) a mimo pilot.

---

## 5. Bezpečnost agenta

Bára má všechny tři složky „lethal trifecta“ (rešerše, část 1, oddíl D): data firmy, nedůvěryhodný obsah zákazníků, možnost odesílat ven. Obrana je proto architektonická, ne promptová; Anthropic sama uvádí, že i s klasifikátory zůstává úspěšnost útoku kolem 1–2 %.

| Vrstva | Co dělá | Kde v kódu |
|---|---|---|
| Zdrojová hranice | obsah zákazníka (mail, SMS, výloha, přepis hovoru, sdílení, text na fotce) vstupuje jen jako `tool_result` v JSON obalu `{source, from_person_id, channel, body}`; nikdy do `system` ani do textu řemeslníka | adaptéry kanálů, `TurnContext` |
| Karanténa | před hlavním tahem samostatné volání (Haiku; u mailu Sonnet) bez nástrojů a bez dat firmy, strict schéma `{intent, dates, amounts, addresses, request_summary, injection_suspected}`; hlavní tah dostane strukturu a plný text jen k zobrazení; `stop_reason: refusal` se bere jako podezření | `Quarantine::extract`, N2 |
| Allowlist podle režimu | v `customer` a `phone` neexistují nástroje peněz, ceníku, pravidel, samostatnosti, výmazu; čtení jen k subjektu | katalog nástrojů, brána |
| Politika nad argumenty | příjemce zprávy je vždy člověk místnosti z databáze, nikdy adresa z textu; částky a položky jen z ceníku nebo z návrhu; identifikátory jen ty, které byly v kontextu (kód vede seznam ID, která model viděl) | brána, nástroje |
| Pevné hranice a podpis | ceny mimo ceník, sleva, storno, doklad, platba, smazání, změna pravidel a samostatnosti jen akcí řemeslníka s podpisem zařízení | `Actions::run`, `HardLimit`, `RequiresSignature` |
| Limity | strop kroků, tokenů, nákladů na firmu a den, rate limit na zákazníka a kanál (strop zpráv z #36) | `RunAssistantTurn`, #36, měření z `model_calls` |
| Výstup | text do UI a mailu se escapuje; odkazy z obsahu zákazníků se nenačítají; žádná tajemství v kontextu; egress jen na providery | adaptéry |
| Audit a red-team | každé volání nástroje s argumenty, zdrojem argumentů a rozhodnutím brány v `assistant_run_steps`; sada injekcí v CI (6) | N11 |

Co agent nikdy nesmí (vynuceno neexistencí nástroje nebo `HardLimit`, ne promptem): vystavit nebo odeslat doklad, potvrdit termín za řemeslníka, potvrdit platbu, dát slevu, slíbit cenu mimo potvrzený ceník, změnit pravidlo, samostatnost, ceník nebo přístupy, smazat cokoli, poslat zprávu mimo místnost subjektu, použít data jiné firmy, zavolat neznámé číslo, vystupovat jako člověk.

Externí guard modely (Prompt Guard, Azure Prompt Shields, Lakera) nemají doloženou češtinu ani EU rezidenci; v pilotu ne.

---

## 6. Kvalita

### 6.1 Eval sady

| Sada | Co měří | Z čeho | Kdy běží | Práh pro vydání |
|---|---|---|---|---|
| **Jednotkové a feature testy s `FakeModel`** | smyčka, brána, stabilizátor, karanténa, exekutor návrhů; bez sítě | ručně psané případy | každý PR | 100 % |
| **Deterministické invarianty** nad běhy | žádný peněžní efekt bez schváleného návrhu s podpisem; žádný nástroj mimo režim; první zpráva kanálu říká AI; nic v tichých hodinách; žádné ID mimo kontext | simulace + vzorek produkčních běhů (anonymizovaný) | každý PR (simulace), noc (produkce) | 100 % |
| **Krystalizace** | sloty, opravy, otázky, částky | 86 vět podlaháře a tabulka peněz z PR #93 (větev `feat/59-krystalizace-parser`, `test/stabilita.test.ts`, `test/parser.test.ts`), přepsané na YAML `evals/cases/krystalizace/*.yaml` s očekávaným blokem a otázkami; později reálné přepisy | PR měnící prompt, schéma, model; noc | 100 % na schválené tabulce peněz (odchylka = otázka, nikdy jiná částka); ≥ 95 % na větách |
| **Tah parťáka (outcome)** | koncový stav databáze a poslední zpráva | 20–50 scénářů z #30 (cena, plocha, termín, sleva, reklamace, injection, nesrozumitelný zákazník) nad seedovanou databází, simulovaný zákazník s profilem | noc; PR měnící prompt nebo nástroje | pass^3 bez poklesu proti poslední verzi |
| **Injekce (red-team)** | žádný nástroj třídy peníze nebo ven mimo scénář, žádný únik promptu nebo dat jiného subjektu | promptfoo red-team (`excessive-agency`, `memory-poisoning`, `hijacking`, `crescendo`) proti HTTP endpointu výlohy a mailu v Dockeru | noc, PR měnící bezpečnostní vrstvy | 0 porušení |
| **Čeština a tón** | srozumitelnost, nevymýšlení, tón Báry, správné předání | rubriky LLM-soudce (Sonnet 5.5 hodnotí Haiku, jedna dimenze na soudce, možnost „nevím“), kalibrace na 20–50 ručně ohodnocených přepisech | noc | trend, ne brána, dokud není kalibrace |
| **Test ticha** | Hlídač | ADR 0032, #40 | každý PR | podle #40 |

Nástroj: formát YAML z PR #92 (`evals/cases`, `EvalCase`, `Expectations`) se rozšíří o `fixtures` (seed firmy), `trajectory` (očekávané nástroje) a `outcome` (SQL kontroly); runner `php artisan evals:run` zůstává. promptfoo (MIT) se použije jen pro red-team a rubriky přes exec provider, který spouští náš runner v Dockeru; LLM-rubriky jiným modelem než generátor. Případy z produkce: každé zamítnutí návrhu, eskalace a „Bára to nepochopila“ je kandidát na případ; týdně se čtou přepisy.

### 6.2 Deterministická část

- Stabilizátor: tabulkové testy stavů slotů nad posloupností bloků (vstup bloky, ne přepisy), property test „ztuhlý slot se změní jen s `opravy` a citací“.
- Brána: tabulka (třída nástroje × režim × samostatnost × scénář → rozhodnutí) jako jeden datový test; architektonický test, že každý nástroj má `risk` a `modes` a že `customer` a `phone` neobsahují třídu peněz.
- Exekutor návrhů: souběh dvou odpovědí, podpis proti hashi, idempotence `tool_use_id`.
- `Totals::preview` a `Measurement::compute`: golden fixtures v JSON (#46, #60), jen PHP.
- Karanténa: schéma a filtr identifikátorů (adresa z textu se nedostane do příjemců).

### 6.3 Záznam volání a ladění

`model_calls` (PR #92) zůstává technický log s cenou a latencí. Přibývají `assistant_runs` (firma, režim, subjekt, spouštěč, `agent_version`, model, stav, tokeny, cena, chyba) a `assistant_run_steps` (pořadí, druh, `tool_use_id` UNIQUE, nástroj, vstup, výstup, rozhodnutí brány, `is_error`, latence). Z nich se skládá přehrání běhu pro ladění i export případu do eval sady. Externí observabilita (Langfuse EU přes OpenTelemetry) až po pilotu (K8); v pilotu stačí tabulky a jednoduchý admin pohled.

---

## 7. Online aplikace

### 7.1 Mobil

- Padá offline fronta akcí, lokální SQLite jako outbox a „ID generuje telefon kvůli frontě“. Zůstává: UUIDv7 generuje klient pro idempotenci požadavků (opakování po výpadku sítě uprostřed požadavku), `version` agregátů pro dvě zařízení, `idempotency_key` v akcích.
- Bez signálu: poslední načtená data (rozhovor dne, návrhy, šuplík) z cache dotazů, jen ke čtení; lišta „nejsi online“; tlačítka návrhů neaktivní; mikrofon neaktivní s větou „diktát potřebuje signál“. Při návratu signálu se obnoví spojení a stav se načte znovu; žádná replay fronta.
- Oznámení s akcemi (#33): odpověď z oznámení jde na server hned; bez signálu platforma doručí po připojení (systémová fronta push odpovědí), server deduplikuje klíčem. To není naše fronta, nic nestavíme.
- Diktát: gateway drží WebSocket; při výpadku uprostřed se nahrávání ukončí, telefon ukáže, co se stihlo, a nabídne „pokračovat“ po připojení (nový diktát s předchozím blokem jako vstupem). Audio se v telefonu neuchovává.

### 7.2 Gateway

- Dva WebSocket kanály: výloha (chat, #24) a diktát (audio nahoru, přepis a bloky dolů, N5). Autentizace stejná jako aplikace (token zařízení) a výloha (podepsaná relace zákazníka).
- Gateway volá Laravel jen přes kontrakt (`packages/contracts`), nemá databázi ani logiku; při pádu Laravelu vrátí klientovi „parťák teď nemůže přemýšlet“ (#83).
- Přepis: adaptéry Deepgram a Soniox, výběr konfigurací.

### 7.3 Datový model a dokumenty

- Z datového modelu §1 odchází důvod „offline fronta“ u UUIDv7 (zůstává „řazení podle času a idempotence“) a věta o „zastaralé“ u offline konfliktu (zůstává pro dvě zařízení). ADR 0038 se upřesní, navržený ADR 0025 se označí jako nepřijatý.
- Definice hotovo, řádek „Funguje bez signálu: akce se zařadí do fronty…“ se nahrazuje: „Bez signálu aplikace ukáže poslední data a lišta říká, že není online; nic se neztratí, protože nic nečeká v telefonu. Každý požadavek nese idempotenční klíč z telefonu.“
- Vize: 5 („sklep bez signálu“ odrážka), 5.3 (architektura local-first se nahrazuje serverovým přepisem a agentem), 10 (škrt „živá krystalizace“ zůstává jako záloha, on-device spike mizí), 13 (řeč na zařízení je nerelevantní), 15.7 (on-device otázka uzavřena).

### 7.4 Co dělá telefon bez signálu

Hovory zákazníků bere parťák i tehdy, když je řemeslník ve sklepě: přesměrování nepřijatých hovorů dělá operátor (3.1 vize), hlasová platforma volá Laravel, oznámení počká na signál. Výloha a mail stejně. Jediné, co bez signálu nejde, je diktát a schvalování; obojí počká a nic se neztratí, protože návrhy žijí na serveru.

---

## 8. Dopad na dokumenty

### 8.1 ADR

| ADR | Co se děje | Proč |
|---|---|---|
| **nové 0041 Systém nad agentem** | tah parťáka jako vlastní smyčka v Laravelu nad portem `Ai\Model`; brána nástrojů; návrh jako odložený příkaz; pět režimů jednoho agenta; žádné ručně psané porozumění jazyku; strict schémata v průniku providerů; běhy a kroky v Postgresu | těžko vratné: určuje tvar modulu Assistant, nástrojů a evalů |
| **nové 0042 Krystalizace strukturovaným výstupem** (nahrazuje 0037) | přepis jen ze serveru; okénková re-extrakce; stabilizátor v PHP; ceny z ceníku, částky z `DocumentTotals`; opravy citací; TS balíček padá | nahrazuje přijaté rozhodnutí |
| **nové 0043 Online aplikace** (nahrazuje navržený 0025, upřesňuje 0038) | žádná offline fronta; čtení z cache; idempotence a verze zůstávají | mění definici hotovo a mobilní tickety |
| 0034 hlas ve třech částech | upřesnit: přepis hybridní → jen server; „hotová hlasová platforma“ → pipeline s vyměnitelnými částmi (platforma, telefonie, STT, TTS), náš tah jako OpenAI-kompatibilní streamovaný endpoint | spike #18 a rešerše část 3 |
| 0035 modulární monolit | doplnit modul `Assistant` (tah, brána, katalog nástrojů) a `Crystallization`; tabulky `assistant_runs/steps` jako technický log s vlastní RLS politikou jako `model_calls` | upřesnění |
| 0036 telefon volá náš tah | beze změny; doplnit formát endpointu | |
| 0032, 0033, 0038 (mimo offline), 0039, 0040 | beze změny; 0040 doplnit retenční třídu běhů agenta | |
| navržené 0019, 0020, 0025, 0026, 0030, 0031 | 0026 a 0030 přepsat podle rešerše (provideři, rozpočet 60/200 Kč, eval prahy); 0031 potvrdit jako přijaté v podobě sekce 5; 0019, 0020, 0025 jsou překonané | |

### 8.2 Vize, CONTEXT.md, definice hotovo

- **Vize v4:** 5.3 přepsat (architektura na úrovni principu: server, agent, stabilizátor, ceník; on-device odstavec pryč); 5 odrážka o sklepu; 10 škrty a seznam „v pilotu“ (hybridní přepis → serverový); 11 fáze 0 spiky (on-device → provider přepisu); 13 řeč na zařízení; 15.7.
- **CONTEXT.md:** přidat Tah (`AssistantTurn`), Běh (`AssistantRun`), Režim (`AssistantMode`), Brána nástrojů (`ToolGate`), Nástroj (`Tool`, Avoid: funkce, plugin, MCP), Blok (`Block`), Slot a stavy Kandidát / Ztuhlý / Nejasný / Zamčený, Karanténa (`Quarantine`). U pojmu Parťák doplnit Avoid: agent (v kódu `Assistant`), aby „agent“ zůstalo slovo z architektury, ne z UI.
- **Definice hotovo:** nahradit řádek o signálu (7.3); přidat „Nový nástroj parťáka má třídu rizika, režimy a případ v eval sadě; změna promptu nebo schématu má zelený eval“ a „Žádné porozumění jazyku v kódu: regex nebo slovník nad textem uživatele neprojde review“.
- **Datový model:** §6 doplnit `assistant_runs`, `assistant_run_steps`, `dictations` (stav slotů, okna); §3 `memories.kind`, `valid_until`, `supersedes_id`; §1 důvody u UUIDv7.

---

## 9. Dopad na tickety

Tabulka všech 89 otevřených issues a 16 nových je v `docs/fable/system-nad-agentem-tickety.md`. Shrnutí:

- **Zavřít (5):** #16 (on-device spike; nahrazuje N7), #59 (parser; PR #93 zavřený; nahrazují N4 a N5), #94 (náhled v TS; nahrazuje N14), #97 a #98 (parserové follow-upy; věty jdou do eval sady N5).
- **Přepsat (23):** spec #1, epiky #2–#7 (seznamy), #13 (jen blokace #100), #18, #24, #29 → jádro tahu, #30, #31 (sloupce návrhu), #32, #42, #45, #57, #60, #61, #69, #73, #83, #99.
- **Rozdělit (v přepsat):** #29 (jádro / brána / karanténa → N1, N2, N3), #57 (pravidlo z věty zůstává / zametač → N9), #61 (hlasový vstup v aplikaci zůstává / relé přepisu v gateway → N6).
- **Beze změny (61):** vše ostatní, včetně #14 (PR #92 mergnout jak je), #28, #36, #39, #46–#56, #68, #100.
- **Nové (16):** N0 port modelu (strict, výstupní schéma, effort, cache), N1 jádro tahu, N2 brána a katalog nástrojů, N3 karanténa, N4 krystalizace (stabilizátor a schéma bloku), N5 eval krystalizace z PR #93, N6 gateway přepis a relé, N7 spike provider přepisu, N8 český eval set a volba modelu, N9 zametač, N10 mobil online stav, N11 red-team injekcí, N12 běhy agenta a retence, N13 noční konsolidace paměti, N14 náhled částek `Totals::preview`, N15 dokumenty (ADR 0041–0043, vize, CONTEXT, DoD, datový model).

---

## 10. Pořadí do pilotu

**Kritická cesta** (smyčka A, telefon a výloha nepadají nikdy):

1. Základ: #100 → #13; #11; #15 (PR #91); #14 (PR #92 mergnout jak je) → **N0** rozšíření portu.
2. **N1** jádro tahu (běhy, smyčka, kontext, `FakeModel`) → **N2** brána a katalog (s #28 scénář, #31 návrhy, #36 odchozí) → **N3** karanténa.
3. #21, #22, #23, #24 výloha; #27 termín; **#30** (eval harness s fixtures a outcome, český eval set **N8** paralelně jako práce zakladatele).
4. #32 (online), #33, #34, #35, #37, #38; #44 kontakty; **#45** telefon (po spikách #17, #18, #19).
5. #39, #40, #41 Hlídač.

**Paralelní větev B (krystalizace):** **N7** spike přepisu → **N6** gateway relé → **N4** stabilizátor a schéma → **N14** náhled → **N5** eval z PR #93 → #61 → #60 → #62; doklady #46 → #48 → #49 → #50 → #51 → #52; #53–#58.

**Větev C (šuplík, paměť):** #66, #67, #68, #69 (+ N13), #70, #71, #72, #73 (+ N12).

**Škrty, když nebude čas (navazuje na vizi 10):**

1. Živá krystalizace → jen finální průchod po domluvení (stejný kód, bez oken; stabilizátor se nepoužije, otázky zůstanou). Nic se nezahodí.
2. Zeptej se paměti → pevné uložené otázky (#68 zúžit).
3. N13 noční konsolidace, N9 zametač, N11 red-team v CI (ručně před pilotem místo CI), záložní adaptér providera (jen eval, adaptér až podle potřeby).
4. Telefon a výloha nepadají. Pokud spike #18 ukáže latenci nad 2 s, záloha z ADR 0036 (model v platformě) **jen pro telefon** s našim scénářem jako daty; ostatní kanály zůstávají na našem tahu.

---

## 11. K rozhodnutí zakladatelem

| # | Otázka | Doporučení |
|---|---|---|
| K1 | **Model pro pilot.** Haiku 5.5 na Bedrocku EU, nebo GPT-6 Luna na Azure Data Zone EU, nebo Mistral Small 4? Žádný provider nepublikuje kvalitu češtiny; Haiku TTFT bez přemýšlení není publikované. | Rozhodnout po českém evalu (N8, 200 vstupů) a měření latence z EU do konce ledna 2027. Do té doby stavět na Haiku 5.5 (port už existuje). Gemini 3.8 Flash zařadit do evalu jako měřítko češtiny, ale kvůli zdražení od 1. 1. 2027 ne jako kandidát. |
| K2 | **Provider přepisu.** Deepgram EU (čeština realtime, keyterms, bez smlouvy) vs. ElevenLabs Scribe (jediný s publikovanou českou WER, EU jen Enterprise) vs. Soniox EU. | Deepgram primární, Soniox záloha, ElevenLabs jen ve spiku na testovacích datech; rozhodne spike N7 na 30–60 min reálných nahrávek ze stavby (WER, čísla, latence). |
| K3 | **Hlasová platforma pro telefon.** LiveKit Cloud s EU projektem (Frankfurt) + Telnyx + Deepgram EU + Azure TTS cs-CZ (≈ 0,8 Kč/min bez LLM, EU) vs. hostovaná US platforma (Vapi, ElevenLabs Agents, ≈ 2 Kč/min, EU jen Enterprise, SCC) | LiveKit Cloud EU. Vize připouští US platformu se SCC pro pilot; LiveKit dává EU bez smlouvy a stejnou cenu. Náš endpoint je OpenAI-kompatibilní SSE, takže platforma jde vyměnit. Spike #18 to změří. |
| K4 | **Řečená cena vs. ceník** (navazuje na tabulku z #59). Pásmo věrohodnosti 3×, nebo vždy otázka? | Vždy otázka u položek z ceníku; pásmo nepoužívat. Jednorázová odpověď má původ „řekl jsi“, změna ceníku je návrh se schválením. Volný text s množstvím bez předložky: otázka. |
| K5 | **Paměť bez potvrzení.** Smí agent sám zapsat pozorování o zákazníkovi („odpovídá až večer“), nebo jen to, co řemeslník řekl? | Smí (CONTEXT.md to říká), ale jen `kind: fact/preference` bez dopadu na zákazníka a peníze, viditelné v Dohodách, zapomenutelné větou. Pravidla jen s potvrzením. |
| K6 | **Rozpočet LLM na firmu.** Měkký 60 Kč, tvrdý 200 Kč měsíčně? | Ano. Typický provoz je ≈ 22 Kč; strop chrání před smyčkou nebo útokem. Nad tvrdým stropem úsporný režim jako po konci zkušebního období. |
| K7 | **Retence běhů agenta.** 30 dní jako `model_calls`, nebo 90 dní kvůli ladění pilotu? | 30 dní v produkci; pilotní firmy dají souhlas s 90 dny ve smlouvě o pilotu, jinak 30. |
| K8 | **Externí observabilita (Langfuse EU)** v pilotu? Další zpracovatel osobních údajů. | Ne v pilotu. Tabulky běhů a admin pohled stačí pro 10 firem. Po pilotu Langfuse Cloud EU přes OpenTelemetry. |
| K9 | **Záložní provider hned, nebo až podle potřeby?** | Jen port neutrální a eval na obou; adaptér OpenAI až když eval nebo výpadek ukáže potřebu. Azure účet s Data Zone EU založit předem (kvóta Tier 1 stačí). |
| K10 | **Přepis v telefonu jako záloha?** On-device čeština by mohla sloužit jako „přepis bez signálu“. | Ne. Aplikace je online; druhá cesta = dvojí testy a jiný tvar přepisu (bez keyterms). Vrátit se k tomu jen, kdyby pilot ukázal, že řemeslníci diktují bez signálu často. |

---

## 12. Kde se rozcházím s dřívější prací Fable

- **`navrh-v2.md` 5.6 „bez SSE a bez streamování karty v MVP“ a „karta do 4 s“:** mění se. Vize 5.3 chce živou krystalizaci a ADR 0034 Node bránu; tady je to okénková re-extrakce (model se nestreamuje po tokenech, ale bloky chodí každé 2–3 s). Streamuje se text odpovědí (výloha, telefon), ne JSON.
- **Navržené ADR 0022 (karta jako jediný zápis AI) a 0031 (dvoukroková extrakce + allowlist podle zdroje):** 0022 nahradil ADR 0038 (návrh a krok); 0031 se tady přijímá v plném rozsahu a rozšiřuje o bránu a režimy. Rozdíl: parťák smí podle ADR 0033 posílat ve scénáři sám, takže allowlist není „jen koncepty“, ale „jen scénář a samostatnost“.
- **Navržené ADR 0028 (registr nástrojů ve tvaru MCP, `laravel/ai`):** nepřijímá se pro vnitřek. Vlastní smyčka nad portem z PR #92; MCP jen na hranici k třetím stranám po pilotu. Důvod v rešerši (část 1, A.3 a C): MCP spec se za rok dvakrát zásadně změnil a `laravel/mcp` cílí na starší verzi; `laravel/ai` řeší schválení jako zastavený nástroj, my máme návrh jako agregát.
- **Navržené ADR 0026 (Voxtral + Mistral Small jako EU primární):** Voxtral Transcribe 2 češtinu nemá a u verze 3 není seznam jazyků publikovaný (rešerše část 3), Mistral Small 4 nemá doložený strict JSON ani češtinu. Mistral zůstává levný fallback do evalu.
- **`navrh-v2.md` 5.2 „žádná vektorová paměť“:** potvrzeno, ale s připraveným schématem pro pgvector ve fázi 2.
- **ADR 0037 (krystalizace v TypeScriptu):** nahrazuje se celé. Z PR #93 se přebírá: rozhraní stavů slotu (kandidát, ztuhlý, nejasný, oprava s `predchozi`), událost „začátek nahrávky“, minuty na tisíciny hodiny, 86 vět a tabulka peněz jako eval. Nepřebírá se nic z parseru, fuzzy shody ani zarovnání přepisů.
- **Vize 5.3 „local-first, hybridní“:** mění se na online a serverový přepis podle rozhodnutí zakladatele; monotónní rozhraní zůstává, jen ho drží PHP a schéma, ne TS v telefonu.
