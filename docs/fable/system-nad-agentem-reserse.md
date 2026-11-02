# Rešerše: jak se staví produkční agentní systémy a kteří provideři přicházejí v úvahu

> Rešerše pro návrh `docs/fable/system-nad-agentem.md`. Provedena 1. 11. 2026 čtyřmi rešeršními průchody (frameworky a paměť; LLM provideři; řeč a embeddings; produkční vzory), každý s primárními zdroji. Soubor má dvě úrovně: **oddíl 1 je syntéza s rozhodnutími**, **oddíly A–D jsou úplné podklady** se srovnávacími tabulkami a seznamy zdrojů (URL a datum ověření). Co nešlo ověřit v primárním zdroji (ceníky renderované jen JavaScriptem, stránky s 403), je označené „(neověřeno)“ a v návrhu se na to nestaví.
>
> Haiku 5.5 na Bedrocku z PR #92 je v rešerši jen jeden z kandidátů, ne výchozí bod.

---

## 1. Syntéza a doporučení

### 1.1 Agentní smyčka a framework

| Možnost | Pro | Proti | Verdikt |
|---|---|---|---|
| Vlastní tenká smyčka v PHP nad oficiálním `anthropic-sdk-php` (nebo nad naším portem z PR #92) | stav v našich tabulkách pod RLS, žádný lock-in, přirozená vazba na PG frontu a `Actions::run` | retry nástrojů, streaming do WS, kompakci a schválení píšeme sami | **zvoleno** |
| `laravel/ai` 1.x | first-party, hotový tool-approval flow (pauza → PG → resume), stream protokoly Vercel/AG-UI, cache atributy, `Agent::fake()` | mladé API, konverzační tabulky bez `company_id`/RLS/výmazu, schválení jako zastavený nástroj (my máme návrh jako agregát), sub-agenti bez approvals | záloha; nepřijato pro jádro |
| Prism | 13 providerů, structured output, tools | bez HITL a konverzačního úložiště | záloha pro adaptéry |
| NeuronAI | workflow s `interrupt`/`resume`, replay | další abstrakce jednoho vendora | ne |
| Claude Agent SDK, Managed Agents, OpenAI Agents SDK, LangGraph, Vercel AI SDK, Mastra, Pydantic AI, ADK | referenční vzory HITL (interruptions + serializovaný stav, idempotence na `tool_call_id`) | jiný jazyk a runtime, stav mimo PG | jen vzory |
| Temporal (PHP SDK přes RoadRunner), Inngest, Restate, DBOS | durable execution, čekání dny bez compute | další runtime nebo bez PHP; pro desítky firem zbytečné | ne; místo toho stav v DB + `ShouldBeUnique` joby |

Společná poučka všech frameworků k lidskému schválení: stav pozastaveného běhu mimo proces, schválení není exactly-once (idempotentní klíč = `tool_use_id`), model vidí zamítnutí jako běžný `tool_result`, čekání je neomezené a potřebuje timeouty. Z toho plyne vzor **návrh jako odložený příkaz** (D.3): nástroj `propose_*` hned vrátí „čeká“, exekutor je deterministický job, agent nikdy nečeká.

### 1.2 Paměť

Strukturovaná paměť ve vlastních tabulkách s původem a platností, vyhledávání `unaccent` + `pg_trgm` (český hunspell slovník pro FTS jen volitelně), **bez embeddingů v pilotu**; pgvector 0.8.x (PG 18 podporuje) až s hledáním ve volném textu, exaktní scan nad RLS-filtrovanou množinou. Mem0, Zep/Graphiti, Letta, LangMem: další služba v Pythonu, graf DB nebo cizí cloud bez doložené EU rezidence, neřeší oddělení firem ani výmaz. Anthropic memory tool (client-side, GA) je použitelný jako zápisník agenta, ne pro strukturovaná fakta.

### 1.3 Strukturovaný výstup, nástroje, cache

- Anthropic structured outputs (`output_config.format`) i strict tools jsou GA včetně Bedrocku a Vertexu; omezení: `additionalProperties: false`, bez rekurze, bez `minimum/maximum/minLength`, max 20 strict nástrojů. OpenAI strict vyžaduje všechny vlastnosti v `required`. Gemini některá omezení tiše odstraní. ⇒ schémata v průniku, validace vždy lokálně.
- Prompt cache Anthropic: pořadí tools → system → messages, minimum 512 tokenů u modelů 5.5, zápis 1,25× (5 min) / 2× (1 h), čtení 0,1× (Sonnet/Opus 5.5 0,05×); změna nástrojů, `tool_choice`, effort nebo thinking cache zneplatní. OpenAI automatická od 1 024 tokenů s placeným zápisem; Mistral automatická bez poplatku; Gemini implicitní od 4 096.
- MCP spec je aktuálně 2026-07-28 (stateless, MRTR, deterministické pořadí `tools/list`); `laravel/mcp` dokumentace cílí na 2025-06-18. ⇒ interně PHP třídy nástrojů, MCP jen na hranici k třetím stranám.
- Verzování nástrojů: sada a pořadí stabilní, verzované spolu s promptem; breaking změna = nový název; uložené návrhy nesou verzi.

### 1.4 Prompt injection

Bára naplňuje „lethal trifectu“ (data firmy + nedůvěryhodný obsah + odesílání ven). Anthropic uvádí, že i s klasifikátory zůstává úspěšnost útoku 1–2 %. Obrana proto v kódu: obsah třetích stran jen v `tool_result` s JSON kódováním a zdrojem; karanténní extrakce do strict schématu s `injection_suspected` (dual LLM); allowlist nástrojů podle režimu; politika nad původem argumentů (CaMeL-lite: příjemce z DB, ne z textu); limity; audit. Externí guard modely (Prompt Guard 2, Azure Prompt Shields, Lakera) bez doložené češtiny a EU rezidence: nanejvýš doplňkový signál. OWASP LLM Top 10 2025 jako checklist (LLM01, 05, 06, 10).

### 1.5 Evaly

promptfoo (MIT, YAML, CI action, exec/HTTP provider spouštějící skutečný Laravel agent v Dockeru, red-team pluginy pro agenty) + Pest testy s fake modelem bez sítě; nightly LLM-rubric jiným modelem než generátor. Anthropic „Demystifying evals“: outcome místo trajektorie, pass^k pro zákaznické agenty, 20–50 úloh z reálných selhání, jedna dimenze = jeden soudce, žádný číselný „ship threshold“ bez čtení přepisů. Braintrust, LangSmith, DeepEval, Inspect nepřinášejí pro PHP nic navíc; OpenAI Evals se vypíná 30. 11. 2026. Observabilita: OTel GenAI konvence (stav Development) → Langfuse Cloud EU (Irsko) z PHP OTel SDK; self-host Langfuse vyžaduje Redis a ClickHouse.

### 1.6 LLM provideři (podrobně B)

| Kandidát | Cena EU (USD/M vstup / cache read / výstup) | TTFT (AA, z USA) | EU zpracování a uložení | Strict JSON + tools | Čeština (důkaz) |
|---|---|---|---|---|---|
| Claude Haiku 5.5, Bedrock `eu.` | 0,11 / 0,011 / 0,55 (+10 %, agregátory; neověřeno v konzoli) | bez přemýšlení nepublikováno; low 7,9 s včetně přemýšlení; Haiku 4.5 0,58 s | ano (EU-27 ze zdroje Frankfurt), AWS DPA, Anthropic bez přístupu | ano, GA | žádné číslo; 14-jazyčná tabulka bez cs |
| Claude Sonnet 5.5, Bedrock `eu.` | 2,2 / 0,11 / 11 | low 1,30 s; přemýšlení nelze vypnout | ano | ano | – |
| GPT-6 Luna, Azure Data Zone EU | 0,12 / 0,012 / 0,60 (+20 %, neověřeno) | 0,89 s | ano (EU Data Boundary vč. EFTA), MS DPA | ano (Responses API) | MMMLU bez cs |
| GPT-6.1 Terra, Azure DZ EU | ~1,1 / 0,055 / 5,5 | 0,96 s | ano | ano | – |
| Mistral Small 4, `api.eu.mistral.ai` | 0,165 / 0,0165 / 0,66 | 0,83–0,88 s | ano (EU + EFTA), ZDR na žádost; bez Batch a Files | function calling ano, strict negarantováno | Small 3.1 bez cs v seznamu; Apache 2.0 |
| Gemini 3.8 Flash, Vertex `eu` | 1,65 / 0,165 / 8,25 od 1. 1. 2027 | high 24,7 s; non-reasoning nepublikováno | ano (EU-27) | SO + tools jen preview | jediný s cs oficiálně v seznamu |
| gpt-oss-120b, OVHcloud | €0,08 / – / €0,40 | 0,74–0,81 s | ano (FR), zero retention | OpenAI-compat | žádný cs benchmark |

Klíčové posuny proti dosavadním předpokladům projektu: Anthropic přímo EU rezidenci nenabízí (`inference_geo` jen `us`/`global`); Mistral Medium 3.5 a Large 3 se retirují 30. 4. 2027; Gemini zdražuje 2× od 1. 1. 2027; nikdo nepublikuje kvalitu češtiny (BenCzechMark jen open-weight), tedy vlastní český eval je podmínka rozhodnutí.

**Doporučení pro pilot:** Haiku 5.5 (role hlavní agent, klasifikace, vision) + Sonnet 5.5 (složité případy) na Bedrocku EU; záloha GPT-6 Luna / Terra na Azure DZ EU; levný fallback Mistral Small 4; Gemini 3.8 Flash jen do evalu. **Náklad na firmu a měsíc** při zadaném pilotním provozu (1 400 tahů, 0,92 M necachovaných + 3,08 M cachovaných vstupních tokenů, 0,29 M výstupních, 5 % eskalací; 23,5 Kč/USD): Claude ≈ 22 Kč, Luna + Terra ≈ 16 Kč, Mistral ≈ 13 Kč, gpt-oss ≈ 19 Kč, Gemini 3.8 Flash ≈ 100+ Kč. LLM je proti telefonii a přepisu zanedbatelný.

**Port neutrální vůči providerovi:** doménový `LlmRequest/LlmResponse` (u nás `Prompt/Reply`), schémata v průniku, jednotné stream události, provider-specifika (cache breakpointy, effort/thinking, strict, region) za adaptérem.

### 1.7 Přepis češtiny, hlasové platformy, TTS, embeddings (podrobně C)

| Oblast | Primární | Záloha | Proč |
|---|---|---|---|
| Streamovaný přepis (diktát) | Deepgram Nova-3, `api.eu.deepgram.com` (cs realtime i batch, keyterm prompting, EU GA bez smlouvy, 0,0077 USD/min) | Soniox stt-rt-v5, EU region přes support (0,002 USD/min) | ElevenLabs Scribe v2 Realtime má jediný publikovaný český WER (3–5 %, vendor) a nejbohatší API, ale EU jen Enterprise. Čeština chybí u Deepgram Flux, AssemblyAI streaming, Voxtral Transcribe 2 (v3 seznam nepublikován). Nezávislý český ASR benchmark neexistuje. |
| Telefon | LiveKit Agents (Cloud EU Frankfurt nebo self-host) + Telnyx SIP s českým číslem + Deepgram/Soniox EU + Azure TTS; náš tah jako OpenAI-kompatibilní SSE | ElevenLabs Agents (custom LLM SSE, SIP), Twilio ConversationRelay (cs-CZ default) | Vapi EU jen Premier; Retell vlastní WS protokol; Bland custom LLM jen enterprise. OpenAI-kompatibilní SSE je de facto standard. |
| TTS | Azure Neural cs-CZ Vlasta / Antonin (jediný s garancí in-region) | Google Chirp 3 HD (30 cs hlasů), ElevenLabs Flash (cs, ~100 ms, EU Enterprise) | OpenAI TTS deprecated (1/2027). |
| Embeddings | žádné v pilotu | fáze 2: pgvector + text-embedding-3-small přes `eu.api.openai.com`, nebo self-host Qwen3-Embedding / BGE-M3 | malá firma = tisíce řádků; FTS + trigram stačí. |

Cena (telefon překonáno K3 / `system-nad-agentem-telefon.md`): diktát 0,05–0,22 Kč/min; telefon bez LLM ≈ 0,5–0,8 Kč/min na LiveKit + Telnyx vs. ≈ 2 Kč/min na hostovaných platformách.

### 1.8 Produkční vzory (podrobně D)

- Anthropic (Building effective agents, context engineering, writing tools, harnesses, evals): začít nejjednodušší, nástroje jako rozhraní s péčí (strict, jasné názvy, instruktivní chyby), cache prefix tools → system → messages, Haiku 5.5 effort low pro latenci, Opus/Sonnet 5.5 bez vypnutého přemýšlení, `tool_choice: any/tool` na 5.5 nejde (strukturu vynutit `output_config.format`), nedůvěryhodný obsah jen v `tool_result`.
- OpenAI: handoff je nástroj; guardrails blokující vs. paralelní; `needs_approval` ≠ exactly-once; rizikové ohodnocení nástrojů.
- HITL napříč frameworky → návrh jako odložený příkaz (1.1).
- Spolehlivost v Laravelu bez Redis: `database` queue, `ShouldBeUnique` (database cache zámky stačí; překonáno návrhem §1.3: tah používá `WithoutOverlapping` s `expireAfter`, aby se druhý podnět neztratil), `WithoutOverlapping`, `ThrottlesExceptions` jako circuit breaker; tabulky běhů a kroků s `tool_use_id` UNIQUE; degradace modelu před změnou platformy (cache je per platforma).
- AI recepční (Jobber, ServiceM8, Housecall Pro): všichni „scénář jako kód, LLM jako hlas“, uzavřený katalog akcí, eskalace klíčovým slovem, každý hovor nahrávka + přepis + shrnutí, limity konverzací; nikdo nepublikuje latenci; realita pipeline P50 ≈ 1–1,5 s, „< 1 s“ jen pro tahy bez nástroje s preemptive generation a přemosťovací frází.
- Diktát: žádný doložený vzor „stable slots“; Granola, Wispr, Superwhisper formátují po výroku. ⇒ okénková re-extrakce se strict schématem, stabilita a zámky v kódu.
- Evaly konverzačních agentů: outcome nad stavem DB (τ-bench), pass^3, simulátor uživatele s profilem (zdvořilejší než lidé, ±9 p. b.), promptfoo red-team (`excessive-agency`, `memory-poisoning`, `crescendo`).

### 1.9 Co zůstává k ověření spikem (vstup pro K1–K3 v návrhu)

1. Česká kvalita a TTFT Haiku 5.5 bez přemýšlení z EU (`eu-central-1`) proti GPT-6 Luna, Mistral Small 4 a Gemini 3.8 Flash na 200 českých vstupech.
2. Cena `eu.anthropic.claude-haiku-5-5` v AWS konzoli a potvrzení routingu jen do EU-27 (`GetInferenceProfile`).
3. Český WER, přesnost čísel a latence Deepgram / Soniox / ElevenLabs / Azure na nahrávkách ze stavby; Deepgram `smart_format` numerals pro cs.
4. LiveKit Cloud EU + Telnyx: end-to-end latence do prvního slova; ceníky Azure a Google TTS (JS stránky).
5. Nesrovnalost v podkladech: oddíl A uvádí `laravel/ai` jako 1.x podle dokumentace pro Laravel 13; oddíl D cituje článek o v0.10 (7/2026) s tool approval. Pro rozhodnutí je podstatné, že approval flow existuje; verze nerozhoduje, protože balíček nepřijímáme pro jádro.

---

## Část 1: agentní smyčky, paměť, strukturovaný výstup, prompt injection, evaly (oddíly A–E)

Kontext: Remeslobot / asistentka „Bára“. Backend Laravel 13 + PostgreSQL 18, jeden vývojář s AI agenty, Node gateway jen pro WebSockety, mobil React Native/Expo, pilot 1. 4. 2027. Datum rešerše: **1. 11. 2026**. Všechny zdroje ověřeny k tomuto datu, pokud není uvedeno jinak. Co nešlo ověřit z primárního zdroje, je označeno **(neověřeno)**.

Pozn. k číslům verzí: GitHub stránky načtené přes fetch často nezobrazují sekci Releases, proto jsou u některých balíčků místo čísla verze uvedeny jiné signály zralosti (větev, počet commitů, hvězdy).

---

### A. Agentní smyčky a frameworky

#### A.1 Tabulka možností

| Název | Verze / stav (k 1. 11. 2026) | Co umí | Trade-off pro Remeslobot | Zdroj |
|---|---|---|---|---|
| **Vlastní smyčka nad Messages API (PHP)** | Messages API stabilní; `anthropic-ai/sdk` 1.x (`^1.3.0`), PHP ≥ 8.1, PSR-18 (Guzzle doporučen pro streaming) | `messages->create/createStream`, retry 2× s backoffem (konfigurovatelné `maxRetries`), typované výjimky, middleware, OTel span na request, klienti pro Bedrock (`MantleClient`), Vertex, Foundry, AWS platform (beta). Beta `beta->messages->toolRunner` s `maxIterations`, `BetaRunnableTool`, `pushMessages()`; výjimky z nástroje se posílají jako `is_error`. Anthropic sama říká: *„When you need human-in-the-loop approval, custom logging, or conditional execution, use the manual loop instead“* (tool runner je pro jednoduché případy). SemVer: každá major verze SDK posílá jednu verzi API (1.0.0 = `2026-10-21`). | + Nulový lock-in na framework, plná kontrola nad stavem (lze ho uložit do PG po každém kroku), přirozené napojení na PG frontu a RLS. − Vše (retry nástrojů, kompakce, approvals, streaming do WS) píšete sami; PHP SDK nemá akumulátor streamovaného tool inputu (ruční skládání `partial_json`). | [1], [2], [3] |
| **Anthropic Claude Agent SDK** | Python + TypeScript; spouští binárku Claude Code jako knihovnu | Vestavěné nástroje (soubory, bash, web), hooks, subagenti, MCP, permission módy (`default`, `dontAsk`, `acceptEdits`, `bypassPermissions`, `plan`, `auto`), `canUseTool` callback pro runtime schvalování, sessions (resume/fork). Pro jiné jazyky: spustit CLI jako subprocess (`-p --output-format json`). Licence: Commercial Terms, zákaz claude.ai loginu pro třetí strany. | Určeno pro „coding-agent“ harness (soubory, shell). Pro PHP monolit znamená další proces (Node/Python) a stav mimo PG. Schválení je callback v běžícím procesu, nikoli durable pauza přes requesty. Nevhodné jako jádro Báry; použitelné pro interní dev-agenty. | [4], [5] |
| **Anthropic Managed Agents** | Beta (`managed-agents-2026-04-01`), Claude API + AWS/GCP (Anthropic managed) | Hostovaný harness se sandboxem, sessions, SSE eventy, steer/interrupt, MCP, scheduled deployments; REST API (použitelné z PHP). Není ZDR ani HIPAA (transkripty persistují do smazání). | + Žádná vlastní smyčka. − Beta, stav u Anthropic (GDPR/DPA posoudit), nástroje jsou sandbox/MCP, ne přímé PHP callbacks; přísné oddělení firem přes RLS by se muselo řešit přes MCP server s auth. | [6] |
| **OpenAI Agents SDK** | Python-first (MIT, ~30k★); TS varianta existuje **(neověřeno v této rešerši)** | Agents, handoffs, guardrails, sessions (SQLite, SQLAlchemy, Redis, MongoDB, Dapr), tracing, provider-agnostic (LiteLLM/any-llm). HITL: `needs_approval` (bool/callable), běh se pozastaví, `result.interruptions`, `to_state()`, `approve/reject`, `Runner.run(agent, state)`; `RunState.to_json/from_json` pro durable uložení; dokumentace výslovně varuje: snapshot není autentizovaný, idempotentní klíče pro side-effect nástroje, uložit version marker. Temporal plugin `temporalio-openai-agents`. | Python runtime vedle PHP; stav v cizím serializačním formátu. Dobrý referenční design HITL (interruptions + serializovaný stav) – stojí za okopírování do PHP. | [7], [8], [9] |
| **LangGraph (+ LangSmith Deployment, dříve LangGraph Platform)** | LangGraph 1.0 GA (changelog), aktuálně 1.x; `langgraph-checkpoint-postgres` 1.0.x (`PostgresSaver`/`AsyncPostgresSaver`), novější verze existují **(neověřeno)** | `interrupt()` v uzlu + `Command(resume=…)` na stejném `thread_id`; checkpointer povinný; po resume se uzel spustí od začátku (side-effecty před interruptem musí být idempotentní); `response_schema` od `langgraph>=1.2.12`. Platforma (přejmenována 10/2025 na LangSmith Deployment): hostovaný runtime, checkpointy, cron, HITL, streaming; ceník v LangSmith Plus ($39/seat). | Python/TS graf-runtime; stav v jejich checkpoint tabulkách, ne ve vašem doménovém modelu. Pro jednoho vývojáře v PHP je to druhý systém k provozu. Dobrý vzor „restart uzlu od začátku + idempotence“. | [10], [11], [12] |
| **Vercel AI SDK v6** | v6 GA (22. 12. 2025 dle sekundárních zdrojů; oficiální beta stránka: „stable end of 2025“); v7 zmiňován jen v jednom neoficiálním článku **(neověřeno)** | `ToolLoopAgent` (default 20 kroků, `stopWhen`, `prepareStep`), `generateText/streamText`, `tool({inputSchema, execute, needsApproval})` – bool nebo funkce; smyčka se zastaví, když nástroj potřebuje schválení; `Output.object/array/choice/text`; `HarnessAgent`; MCP klient; stream protokol, který Laravel AI SDK umí emitovat. | TS/Node. Pro Remeslobot relevantní hlavně jako **stream protokol pro WS gateway/mobil** (Laravel AI SDK ho podporuje), ne jako agentní jádro. | [13], [14], [15] |
| **Mastra** | TS, `@mastra/core` (verze neuvedena na docs) | Agents, tools (zod), workflows se `suspend()`/`resume()` – snapshot v konfigurovaném storage, HITL přes suspend, Studio, scaffolding. | TS-only; další runtime. | [16], [17] |
| **Pydantic AI** | Python (verze neuvedena na overview) | Agents, tools, `output_type` validace s retry, `requires_approval=True` / `ApprovalRequired` / `CallDeferred` → `DeferredToolRequests` + `DeferredToolResults` (klíčováno tool_call_id); doporučuje serializovat celou `conversation`; durable běh na Temporal/DBOS/Prefect/Restate; evals; OTel/Logfire. | Python. Nejčistší referenční model „deferred tools“ – přenositelný do PHP jako návrh datového modelu. | [18], [19] |
| **Google ADK** | Python, TS 2.0 GA, Go, Java, Kotlin | Agents, tools (function/MCP/OpenAPI), action confirmations, graph/sequential/loop/parallel workflows, sessions/state/memory, callbacks, resumable/cancellable runs, deploy na Agent Runtime/Cloud Run/GKE, model-agnostic (Claude adaptér). | Bez PHP; Google-centrické. | [20] |
| **Temporal** | Server OSS; Cloud pay-as-you-go $50/M actions (→ $25/M s volume), $150 kredit, bez minima; EU regiony: AWS Frankfurt/Irsko/Londýn, GCP Frankfurt (omezeno). **PHP SDK existuje** (workers přes RoadRunner, klient přes `grpc` ext, `protobuf` doporučen; Workflow Update experimentální, verze 2.11+ má feature flags) | Durable execution: smyčka agenta jako Workflow, LLM/tool volání jako Activities, HITL přes Signal + `wait_condition(timeout)` – čekání dny bez compute, timery přežijí výpadek. Kritika: autentizace signálů a provenance musíte řešit sami. | + Jediný „durable“ nástroj s PHP SDK. − RoadRunner worker = jiný runtime model než Laravel queue/Octane; další infrastruktura (server nebo Cloud); pro desítky–stovky běhů denně je PG fronta + stavový stroj v tabulce dostatečný. | [21], [22], [23], [24], [25] |
| **Inngest / AgentKit** | AgentKit TS (`@inngest/agent-kit`); oficiální SDK: TS, Python, Go. **PHP: jen neoficiální balíčky** (`highfive/inngest-php` – klient, „není SDK“; `dealnews/inngest-php-sdk` 0.1.x) | Durable steps, `waitForEvent`, Networks/Router, MCP, dev server s trace. | Bez oficiálního PHP SDK → ne. | [26], [27] |
| **Restate** | SDK: TS, Java, Kotlin, Python, Go, Rust, Ruby – **bez PHP** | Durable execution, durable promises/awakeables pro HITL, state, Cloud/BYOC/self-host. | Bez PHP → ne. | [28] |
| **Laravel AI SDK (`laravel/ai`)** | 1.x (953 commitů, dokumentace pro Laravel 13.x) | Class-based `Agent` (+`Conversational`, `HasTools`, `HasStructuredOutput`, `HasMiddleware`), `RemembersConversations` (tabulky `agent_conversations`, `agent_conversation_messages`), `schema(JsonSchema)`, `stream()` (SSE, **Vercel AI SDK protokol, AG-UI**), `broadcast()`, `queue()->then()->catch()`, tools (`make:tool`), provider tools, middleware per step, `#[MaxSteps]`, `Stop::when/unless`, `StepResult::stop()`, `RepairToolCalls`, sub-agenti, **tool approvals** (viz A.2), Anthropic prompt caching atributy `#[CacheInstructions('1h')]`/`#[CacheToolDefinitions]`, `ToolSearch` (regex/bm25), **MCP klient** přes `laravel/mcp` (`Client::web()->withToken()`, `Mcp::client()`, `Client::local()`), embeddings + nativní `vector` sloupce (pgvector, jen PG), reranking, files, vector stores, failover providerů, `Agent::fake()` + `fakeWithPendingApprovals`, events. Providery text: OpenAI, Anthropic, Gemini, Azure, Groq, xAI, DeepSeek, Mistral, Ollama. | + Jediný PHP framework s hotovým durable HITL (pauza → PG → resume v jiném requestu/jobu). + First-party Laravel, Fakes pro testy. − Mladý balíček (1.x), API se může hýbat; stav konverzace je v jejich tabulkách (musíte doplnit `company_id` + RLS a GDPR výmaz). − `strict` tools / `output_config` Anthropic nejsou v docs zmíněny (lze přes `providerOptions`, **neověřeno**). | [29], [30] |
| **`laravel/mcp`** | 1.x, docs pro 13.x | MCP **servery** v Laravelu: web (Streamable HTTP + SSE streaming odpovědí) i local (stdio), tools (input/output schema, validace, annotations, DI), prompts, resources, OAuth 2.1 / Sanctum auth, MCP Inspector. Dokumentace odkazuje na spec **2025-06-18** (aktuální spec je 2026-07-28, viz C). | Užitečné pro vystavení nástrojů Báry třetím klientům (např. Claude Desktop) a pro MCP klienta v `laravel/ai`. Pro interní nástroje agenta MCP **není nutné** – přímé PHP tool classes jsou jednodušší a cachovatelné. | [31] |
| **Prism (`prism-php/prism`)** | MIT, ~2.4k★, 666 commitů; verze neuvedena | 13 providerů (Anthropic, OpenAI, Gemini, Mistral, Ollama, Groq, xAI, DeepSeek, OpenRouter, Voyage, Perplexity, ElevenLabs, Z AI), text, structured output (Anthropic nativní od Sonnet 4.5+, fallback tool-calling mode; OpenAI json_schema strict), streaming, tools fluent API (`Tool::as()->for()->withStringParameter()->using()`), `withMaxSteps()` (default 1), `concurrent()` nástroje, tool error handling, provider tools, embeddings; MCP klient **Relay** (HTTP + STDIO, OAuth token, 153★, 23 commitů). **Žádné HITL/approval API.** | Zralejší a širší provider pokrytí než `laravel/ai`, ale bez approvals/konverzačního storage – HITL byste psali sami. Dobrá volba, pokud chcete vlastní smyčku s tenkou provider-abstrakcí. | [32], [33], [34], [35] |
| **NeuronAI (`inspector-apm/neuron-ai`)** | MIT, PHP ^8.1, větev 4.x (3 951 commitů, ~2.2k★) | Agents, tools/toolkits, MCP connector, structured output (PHP třídy + atributy), RAG, **Workflows** s `interrupt()/interruptIf()/awaitEvent()`, persistence `File/Database(PDO)/Eloquent`, `resume()`/`signal()`, `memoize()` pro durable kroky (replay), streaming, AG-UI/Vercel protokoly, 14 providerů vč. Anthropic a Bedrock. | Nejbližší „LangGraph v PHP“. Durable workflow s replay je silné, ale je to další abstrakční vrstva od jediného vendora (Inspector); menší komunita než Laravel/Prism. | [36], [37] |
| **LLPhant** | MIT, PHP ≥ 8.1, ~1.7k★, 610 commitů | LangChain-like: chat, embeddings, vector stores, RAG, QA s „detekcí prompt injection“, Jev classifier; providery OpenAI, Anthropic, Mistral, Ollama, OpenAI-compatible. | Spíš RAG knihovna než agentní runtime; bez HITL. | [38] |

#### A.2 Jak se řeší „pozastavený nástroj čekající na schválení člověkem“ a dlouhé běhy

Společný vzor napříč frameworky (OpenAI Agents SDK, Pydantic AI, LangGraph, Vercel AI SDK, Laravel AI SDK, NeuronAI):

1. Nástroj je označen jako schvalovaný (`needs_approval` / `requires_approval` / `Approvable` / `needsApproval`), staticky nebo funkcí nad argumenty.
2. Smyčka se **zastaví před spuštěním nástroje** a vrátí seznam čekajících volání (id, název, argumenty, důvod).
3. Aplikace **uloží stav** (historie zpráv + pending calls) do DB. Všichni výslovně doporučují ukládat stav durable a **autorizovat, kdo smí resumovat** (OpenAI: „SDK doesn't authenticate snapshots“; Laravel: „authorize access to the conversation before resuming… `conversationBelongsTo`“).
4. Resume = nový request/job s rozhodnutími klíčovanými `tool_call_id` (approve / reject / edit args), chybějící nebo neznámé id = chyba (`ApprovalMismatchException`).
5. Idempotence: LangGraph restartuje uzel od začátku; OpenAI: „approval doesn't guarantee exactly-once tool execution after a crash. Use idempotency keys“; Laravel: výsledek schváleného nástroje uloží **před** dalším voláním modelu, takže opakované odeslání rozhodnutí není potřeba.

Konkrétně v Laravel AI SDK: `implements Approvable` + `use InteractsWithApprovals`, volitelně `needsApproval(Request): Approval|bool`; agent vrátí `$response->hasPendingApprovals()` / `pendingApprovals` (id, tool, arguments, reason); resume `->prompt(…, decisions: new Decisions(['call_abc' => Decision::approve(), …])->rejectRemaining('…'))`; funguje pro `prompt`, `stream`, `queue`, `broadcast*`; při streamu event `tool_approval_request` (Vercel protokol má nativní approval parts, AG-UI „interrupts“); u queued agentů event `ToolApprovalRequested`; vyžaduje `Conversational`/`RemembersConversations` nebo `withMessages()`, jinak `ApprovalNotResumableException`; **sub-agenti approvals nepodporují** (pauza se ztratí – registrovat schvalované nástroje na top-level agentu).

Dlouhé běhy (minuty–dny): dvě školy. (a) **Durable execution engine** (Temporal, Restate, Inngest, DBOS) – smyčka je workflow, každý LLM/tool krok je activity s replayem; HITL = signal + timer. (b) **Stavový stroj v DB + fronta** – každý krok agenta je job, stav (zprávy, pending approvals, `step_no`) v PG, čekání na člověka je prostě řádek se stavem `awaiting_approval` a cron/scheduler pro timeouty. Laravel AI SDK a NeuronAI implementují (b) nad vlastními tabulkami; Pydantic AI/OpenAI SDK nechávají (b) na aplikaci a nabízejí (a) jako plugin.

#### A.3 Doporučení pro Remeslobot

Postavit agentní jádro jako **vlastní tenkou smyčku v PHP nad oficiálním `anthropic-ai/sdk`** (nebo nad `laravel/ai`, pokud přijmete jeho konverzační tabulky), se **stavem každého kroku v PostgreSQL** a s PG frontou jako exekutorem – ne Temporal, ne Python runtime. Důvod: jeden vývojář, monolit, RLS přes `company_id` se dá nejsnáz vynutit, když je stav agenta ve vašich tabulkách, a objem (desítky firem) nepotřebuje durable-execution engine. `laravel/ai` stojí za adopci kvůli hotovému **tool approval flow (pauza → PG → resume), stream protokolům (Vercel/AG-UI pro WS gateway a mobil), prompt caching atributům a Fakes pro testy**; rizikem je mladé 1.x API a potřeba dodat `company_id`/RLS/GDPR-výmaz do jeho tabulek (nebo implementovat vlastní `Conversational`). Prism je rozumná záloha, pokud `laravel/ai` nebude stačit u providerů, ale HITL byste museli dopsat; NeuronAI jen pokud chcete graf-workflow s replayem. Claude Agent SDK / Managed Agents nechte pro interní dev-automatizaci, ne pro Báru (jiný proces, stav mimo PG, beta, bez ZDR).

---

### B. Paměť agenta

#### B.1 Tabulka možností

| Název | Verze / stav | Co umí | Trade-off | Zdroj |
|---|---|---|---|---|
| **Vlastní tabulky v PG (fakta s původem)** | PG 18 | Tabulka `memories(company_id, subject_type/id, key, value, source_type, source_id, confidence, valid_from/to, created_by_run_id)`; RLS podle `company_id`; výmaz = `DELETE WHERE company_id` nebo kaskáda; dotaz = SQL (ILIKE/pg_trgm/FTS) + případně embedding. | + Plná kontrola, auditovatelný původ, triviální GDPR výmaz, RLS funguje nativně. − Extrakci faktů z konverzací musíte napsat (LLM call se structured outputem). | [39] (PG docs), vlastní návrh |
| **pgvector** | **0.8.7**, PG 13+ (Docker tagy pg13–pg18, Windows/Homebrew příklady s PG 18) | Typy `vector` (index do 2 000 dim), `halfvec` (4 000), `bit` (64 000), `sparsevec`; HNSW (lepší recall/rychlost, pomalejší build) a IVFFlat; iterativní index scany od 0.8.0 (`hnsw.max_scan_tuples` default 20 000); varování: filtr `WHERE` se aplikuje **po** ANN scanu (při 10% selektivitě a `ef_search=40` ~4 výsledky) → partial indexy, partitioning nebo iterativní scan. Hybrid search: FTS + RRF (příklad v pgvector-python). Laravel AI SDK má nativní `vector` sloupce a dotazy (jen PG). | Pro desítky–stovky záznamů na firmu je ANN index zbytečný – exaktní `ORDER BY embedding <=> $1` nad RLS-filtrovanými řádky je rychlejší a přesný. | [40], [41], [30] |
| **pgvectorscale** | PostgreSQL License; `diskann` index (StreamingDiskANN), build příklad `cargo pgrx init --pg18` | Komprimovaný SBQ layout, label filtering, benchmark vs Pinecone na 50M vektorech. | Pro Remeslobot overkill (řádově tisíce vektorů celkem). | [42] |
| **PG FTS + `unaccent` + `pg_trgm` pro češtinu** | PG 18 | PG nemá vestavěný český snowball stemmer (docs neuvádí; ověřit `\dFd`), čeština se řeší **ispell/hunspell slovníkem** (`.affix`/`.dict` v `$SHAREDIR/tsearch_data`, `CREATE TEXT SEARCH DICTIONARY czech_hunspell (TEMPLATE = ispell, …)`); existuje balíček `hunspell_cs_cz` (Pigsty, konfigurace `czech_hunspell`) **(sekundární zdroj, neověřeno z primárního repa)**; `unaccent` je filtrační slovník (pořadí v řetězci slovníků rozhoduje – test přes `ts_debug`); `pg_trgm` (trusted extension) – `similarity`, `word_similarity`, operátory `%`, `<->`, GIN/GiST indexy pro `LIKE/ILIKE/~`, ignoruje ne-alfanumerické znaky. | Pro jména, adresy, názvy materiálů a krátké poznámky stačí `unaccent` + `pg_trgm` (překlepy, skloňování částečně); hunspell FTS přidává morfologii, ale vyžaduje slovníkové soubory v image. | [43], [44], [45] |
| **Hybrid search (RRF)** | vzor | `tsvector` GIN + HNSW; dva CTE s pořadím, skóre `1/(k+rank)` sečteno s vahami (`rrf_k` default 50). | Jednoduché, v SQL, bez další služby. | [46] |
| **Mem0** | OSS Apache 2.0 (~68k★), Python/TS SDK, REST server v `server/`; Platform: Free (prvních 30 dní 10k adds/1k retrievals, s vlastním LLM klíčem 50k/10k), Custom (graph memory, on-prem, SSO, audit log) | LLM extrahuje fakta („single-pass ADD-only“), retrieval semantic + BM25 + entity; OSS **od v3 bez graph store** (Neo4j/Memgraph odstraněny); default OpenAI gpt-5-mini + text-embedding-3-small; 25 vector stores (pgvector mezi nimi **neověřeno** na této stránce). EU/data residency na pricing stránce **neuvedeno** (odkaz na „GDPR Ready“ stránku, neověřeno). | Platform = data v cizím cloudu bez doložené EU rezidence; OSS = další služba s vlastním LLM pipeline. Pro desítky faktů na firmu zbytečné. | [47], [48], [49] |
| **Zep / Graphiti** | Graphiti Apache 2.0 (~32k★), Python ≥ 3.10, nutná grafová DB (Neo4j 5.26, FalkorDB 1.1.2, Neptune; Kuzu deprecated); Zep Cloud: Free 10k kreditů, Flex $125, Flex Plus $375, Enterprise; BYOC; SOC 2 Type II; **EU region neuveden**, jen DPA pro EU zákazníky | Temporální znowledge graph (fakta s platností od–do, odkaz na epizodu); závislost na structured outputu LLM; referenční MCP/REST servery „not production-ready, no auth, no prompt-injection protection“. | Temporalita faktů je hezká idea, ale Neo4j + Python servis pro jednoho vývojáře je neúměrné; totéž lze mít sloupci `valid_from/valid_to` v PG. | [50], [51] |
| **Letta (MemGPT)** | Apache 2.0 (~25k★); self-host `letta server`; Letta Cloud (EU neuvedeno) | Memory blocks (in-context, editovatelné agentem i API, sdílitelné mezi agenty), persistovaná historie (recall), archival memory; „persisted in a database“ (konkrétní backend na stránce neuveden). | Celý agentní runtime, ne jen paměť; Python; lock-in na jejich model agenta. | [52], [53] |
| **LangMem** | Python, nad LangGraph `BaseStore` (`AsyncPostgresStore` pro produkci) | Hot-path memory tools vs. background memory manager (extrakce/konsolidace), semantic/episodic, optimalizace promptů. | Vázané na LangGraph. Vzor „background manager“ je přenositelný: cron job v PHP, který z uzavřených konverzací extrahuje fakta. | [54] |
| **Anthropic memory tool** | `memory_20250818`, **stable/GA**, všechny aktuální modely, Claude API + Bedrock + Vertex + Foundry; ZDR eligible | Client-side: Claude posílá `view/create/str_replace/insert/delete/rename` nad `/memories`, vaše aplikace je vykoná (mapování na DB/per-firma adresář); API automaticky přidá system instrukci („ALWAYS VIEW YOUR MEMORY DIRECTORY…“); SDK helpery v Py/TS/C#/Java; v PHP přes `BetaRunnableTool` (ruční handler); nutná ochrana path traversal, limity velikosti, expirace. Doplňky: context editing (beta `context-management-2025-06-27`, `clear_tool_uses`, `clear_thinking`), server-side compaction (`compact_20260112`). | + Paměť zůstává u vás (RLS, výmaz). − Model píše volný text do „souborů“ – pro strukturovaná fakta s původem je lepší vlastní tool `remember_fact(subject, key, value, source)`; memory tool se hodí pro poznámky agenta k rozdělané práci. | [55], [56] |
| **OpenAI „memory“** | Žádný API produkt paměti nalezen; Responses API je stateless, paměť ChatGPT není přes API dostupná; server-side compaction (2/2026) **(sekundární zdroj, neověřeno)** | — | Nerelevantní pro Anthropic-first stack. | [57] |

#### B.2 Kdy stačí strukturovaná paměť + SQL a kdy jsou nutné embeddings

- **Stačí SQL (strukturovaná paměť):** fakta typu „zákazník X preferuje SMS“, „firma fakturuje DPH 21 %“, „materiál Y bere u dodavatele Z“, ceníkové položky, otevírací doby. Desítky–stovky záznamů na firmu znamená, že lze **celou paměť firmy (nebo její relevantní podmnožinu podle subjektu/zákazníka) vložit do promptu** nebo ji agent načte nástrojem `search_memory(query)` nad `ILIKE`/`pg_trgm`/FTS. Přidaná hodnota embeddings je zde malá a cena (externí embedding API, další sloupec, synchronizace při výmazu) nenulová.
- **Embeddings dávají smysl**, až když (a) paměť přeroste řádově tisíce volných textových záznamů na firmu (historie e-mailů/SMS, dlouhé poznámky), (b) dotazy jsou parafráze bez sdílených slov („nechce, aby se mu volalo dopoledne“ vs. „kontaktovat jen odpoledne“), nebo (c) chcete RAG nad dokumenty (smlouvy, ceníky PDF). I pak: pgvector v téže DB, exaktní scan nad RLS-filtrovanou množinou, HNSW až od desítek tisíc řádků, hybrid RRF s FTS.
- **Původ a GDPR:** každý paměťový záznam nese `source_type/source_id` (zpráva, hovor, ručně) a `company_id`; výmaz zákazníka = smazání jeho subjektových faktů + embeddingů v jedné transakci; nic neodchází do třetí paměťové služby.

#### B.3 Doporučení pro Remeslobot

Strukturovaná paměť ve vlastních PG tabulkách s RLS podle `company_id` a sloupci původu/platnosti, plněná (1) explicitními nástroji agenta (`remember_fact`, `forget_fact`) a (2) nočním „background manager“ jobem, který z uzavřených konverzací extrahuje fakta přes structured output (vzor LangMem/Mem0, ale v PHP). Vyhledávání: `unaccent` + `pg_trgm` (+ volitelně hunspell FTS) – embeddings zatím ne; pgvector 0.8.x přidat až s RAG nad dokumenty, se stejným RLS a exaktním scanem. Mem0/Zep/Letta nepoužívat: přidávají Python servis, cizí cloud bez doložené EU rezidence a graf DB, aniž by řešily to, co je pro vás kritické (oddělení firem, původ faktů, výmaz). Anthropic memory tool lze zapnout jako „zápisník agenta“ pro rozdělanou práci, ale strukturovaná fakta držet mimo něj.

---

### C. Strukturovaný výstup, nástroje, MCP, caching

#### C.1 Tabulka možností

| Oblast | Stav (k 1. 11. 2026) | Detaily | Trade-off | Zdroj |
|---|---|---|---|---|
| **Anthropic structured outputs** | **GA (stable)**; Claude API, Claude Platform on AWS, **Bedrock (vč. InvokeModel)**, **Vertex (Google managed)**, Foundry – vše stable | `output_config.format = {type: json_schema, schema}` (starý `output_format` je deprecated – funguje jen s beta hlavičkou `structured-outputs-2025-11-13`, jinak 400). Omezení: `additionalProperties: false` povinné, bez rekurze, bez `minimum/maximum`, bez délek řetězců, `minItems` jen 0/1, interní `$ref` ano, formáty `date/date-time/email/uuid…` ano. Limity: 20 strict tools, 24 volitelných parametrů, 16 union typů; gramatika se kompiluje (timeout 180 s, cache 24 h). Změna `output_config` invaliduje prompt cache. `stop_reason: refusal` = 200 + účtováno; nedávat do schématu pole pro „reasoning“; enum casing není garantován. SDK helpery: `messages.parse()` (Py/TS), modelové třídy i pro **PHP**. | Nejčistší cesta pro klasifikace a extrakce v Bára; kombinovatelné se strict tools v jednom requestu. | [58] |
| **Anthropic strict tool use** | **stable**, všechny platformy | `strict: true` na nástroji → vstupy odpovídají `input_schema` a název je vždy platný; stejné schema limity; schémata cachována 24 h, **PHI nesmí být ve schématu**. | Zapnout na všech nástrojích Báry (ceny, termíny, ID) – odpadá validace/retry. | [59] |
| **Streaming strukturovaného výstupu (Anthropic)** | stable | JSON výstup přichází v `text` deltách (nutno akumulovat); u nástrojů `eager_input_streaming: true` per tool (nahrazuje beta hlavičku `fine-grained-tool-streaming-2025-05-14`) → `input_json_delta` bez bufferování, **může být neplatný JSON** (vrátit `{"INVALID_JSON": …}` s `is_error`). PHP SDK nemá akumulátor → ruční skládání. | Pro UI „píšící“ odpověď stačí text stream; partial JSON parsing dává smysl jen pro dlouhé výstupy. | [60], [58] |
| **OpenAI structured outputs** | GA | Responses API `text.format = {type: json_schema, strict: true}`; všechna pole `required` (volitelné přes `null` union), `additionalProperties: false`, max 5 000 vlastností, 10 úrovní vnoření, 120 000 znaků názvů/enumů, 1 000 enum hodnot; kořen objekt; `$ref`/`$defs` vč. rekurze; `refusal` pole; `configuration_update` pro změnu schématu v konverzaci; function calling `strict: true`. Podporuje `minimum/maximum/pattern/minItems` (na rozdíl od Anthropic). | Relevantní jen při failoveru providerů – držet schémata v průniku (bez numerických omezení, `additionalProperties:false`). | [61] |
| **Gemini structured output** | GA | `response_format: {type: text, mime_type: application/json, schema}`; podporuje `enum`, `format`, `minimum/maximum`, `minItems/maxItems`, `prefixItems`, `$ref` rekurzi; `minLength/maxLength/uniqueItems…` se tiše **odstraní** (validovat na klientu); streaming = částečné JSON řetězce k zřetězení; velká schémata → 400. | — | [62] |
| **Mistral** | custom structured output (`json_schema`) doporučen nad JSON mode; parametry `strict`, modely a limity **(neověřeno – detailní stránka se nepodařilo načíst)** | — | — | [63] |
| **MCP spec** | Aktuální **2026-07-28** (předchozí 2025-11-25, 2025-06-18) | 2026-07-28: protokol **stateless** – bez `initialize` handshake a bez `Mcp-Session-Id`, verze/capabilities v `_meta` každého requestu, povinné `server/discover`, `subscriptions/listen` místo GET streamu, **MRTR** (`resultType: input_required`) nahrazuje server-initiated elicitation/sampling, **tasks** přesunuty do extension, SSE resumability odstraněna, Roots/Sampling/Logging deprecated, DCR deprecated ve prospěch Client ID Metadata Documents, HTTP+SSE transport deprecated, `tools/list` má vracet **deterministické pořadí kvůli prompt cache**, `ttlMs`/`cacheScope` na list výsledcích, `inputSchema/outputSchema` = plné JSON Schema 2020-12. 2025-11-25: tasks (experimentální), URL elicitation, OIDC discovery, CIMD, JSON Schema 2020-12 default. **`laravel/mcp` docs odkazují na 2025-06-18** → ověřit kompatibilitu s 2026-07-28 klienty před vystavením serveru ven. | Spec se za rok dvakrát zásadně změnil; interní nástroje Báry držet jako PHP třídy, MCP jen na hranici k třetím stranám. | [64], [65], [66], [31] |
| **Tool versioning (best practices)** | Žádný autoritativní standard nenalezen; níže syntéza z primárních docs o cache | Anthropic: změna názvu/popisu/parametrů nástroje invaliduje cache na úrovni tools **i všeho za ní** (system, messages); gramatická cache strict tools přežije změnu `name`/`description`, ale ne změnu sady nástrojů; OpenAI: změna tools/pořadí/schémat/`text.format` ruší cache; MCP 2026-07-28: deterministické pořadí `tools/list` kvůli cache. ⇒ (1) sada a pořadí nástrojů per agent stabilní a verzovaná spolu s promptem (jeden `agent_version`), (2) breaking změna schématu = nový název (`create_invoice_v2`) + přechodné období, kdy jsou oba, (3) nástroje bez breaking změny měnit jen popis a nasazovat v dávce s promptem (jedna cache invalidace), (4) uložený `tool_use` v historii musí být vykonatelný i po změně – pending approvals vázat na `agent_version`, (5) žádné per-request dynamické nástroje (rozbíjí cache) – místo toho `ToolSearch`/deferred loading. | — | [67], [58], [64], [68] |
| **Prompt caching – Anthropic** | GA | Zápis 5 min = 1,25×, 1 h = 2× vstupu; čtení 0,1× (Opus/Sonnet 5.5: **0,05×**; Fable/Mythos 5.1: 0,025×). Minimum: **512 tokenů** (Opus/Sonnet/Haiku 5.5, Fable 5.1), 1 024 (Sonnet 4.6/4.5, Opus 4.8), 4 096 (Haiku 4.5, Opus 4.5/4.6). TTL 5 min (obnovuje se při každém hitu zdarma), 1 h za 2× zápis; max 4 breakpointy; pořadí `tools → system → messages`; automatický režim = jeden top-level `cache_control` (ne na legacy Bedrock ≤ Opus 4.6); `tool_choice`, obrázky, thinking config, `output_config.effort` invalidují. Ceny (per MTok): **Haiku 5.5** $0,10 / $0,50 (≤100k promptu; cache write $0,125, read $0,01), **Sonnet 5.5** $2 / $10 (read $0,10), **Opus 5.5** $4 / $20 (read $0,20), **Fable 5.1** $10 / $50 (read $0,25). Batch API −50 %. | Systémový prompt Báry + definice nástrojů snadno přesáhnou 512 tokenů → cache se vyplatí od druhého kroku smyčky; 1h TTL pro řídce aktivní firmy zvážit podle poměru 2× zápis vs. počet hitů. | [67], [69] |
| **Prompt caching – OpenAI** | automatické | Min. 1 024 tokenů (GPT-5.6+); čtení 0,1× (GPT-6.1 Sol/Terra 0,05×); GPT-5.6+: zápis 1,25× (30 min) / 2,5× (12 h) přes `prompt_cache_options.ttl`; starší modely `prompt_cache_retention` (`in_memory` 5–10 min, `24h`); `prompt_cache_key` pro routing (~15 req/min na klíč). | — | [68] |
| **Prompt caching – Gemini** | implicitní default od 2.5 | Min. 4 096 tokenů (Gemini 4 Argon, 3.8/3.6 Flash, 3.1 Pro), 2 048 (2.5); explicitní cache není pro Gemini 4 Argon+; ceny (do 31. 12. 2026 → od 1. 1. 2027): Flash 3.8 $0,75→1,50 in / $3,75→7,50 out, cached $0,075→0,15, storage $0,50→1,00 /M/h; Pro 3.1 $2 / $12, cached $0,20, storage $4,50/M/h; Batch −50 %. | — | [70], [71] |

#### C.2 Doporučení pro Remeslobot

(Překonáno návrhem §1.7: kvůli limitům na request je strict jen u nástrojů s dopadem na peníze a odeslání a u schémat krystalizace, ostatní se validují lokálně.) Všechny nástroje Báry definovat se `strict: true` a všechny klasifikační/extrakční kroky (záměr zprávy, parsování termínu, položek rozpočtu) přes `output_config.format` – obojí je GA na Claude API i Bedrock/Vertex, takže EU-hosting přes Bedrock (Frankfurt) neomezuje. Schémata psát v průniku omezení Anthropic/OpenAI (`additionalProperties:false`, bez numerických limitů, bez rekurze) a numerické/délkové kontroly dělat v PHP po parsování, aby failover providerů (Laravel AI SDK `Failover`) nerozbil kontrakt. Sadu nástrojů a systémový prompt verzovat jako jeden `agent_version`, držet pořadí stabilní a explicitně umístit cache breakpoint za definice nástrojů a instrukce (`#[CacheToolDefinitions]`, `#[CacheInstructions]`) – od 512 tokenů se u modelů 5.5 cache vyplácí (čtení 0,05×). MCP používat jen na hranici (vystavení nástrojů třetím klientům, případně cizí MCP servery), interně PHP tool třídy; než vystavíte `laravel/mcp` server veřejně, ověřit kompatibilitu se spec 2026-07-28 (stateless, MRTR), protože docs balíčku cílí na 2025-06-18.

---

### D. Obrana proti prompt injection

#### D.1 Tabulka možností

| Název | Stav | Co říká / umí | Použitelnost pro agenta čtoucího e-maily/SMS s nástroji | Zdroj |
|---|---|---|---|---|
| **OWASP Top 10 for LLM Apps 2025** | aktuální (2026 verze nenalezena) | LLM01 Prompt Injection, LLM02 Sensitive Information Disclosure, LLM03 Supply Chain, LLM04 Data/Model Poisoning, LLM05 Improper Output Handling, LLM06 **Excessive Agency**, LLM07 System Prompt Leakage, LLM08 Vector/Embedding Weaknesses, LLM09 Misinformation, LLM10 Unbounded Consumption. | Checklist pro ADR; pro Báru klíčové LLM01, LLM05, LLM06, LLM10. | [72] |
| **Anthropic guidance (platform docs)** | aktuální | Nepřímá injekce: **untrusted obsah pouze v `tool_result`** (nikdy v `system`/user text), označit zdroj (tool description / struktura výsledku), policy v system promptu, **JSON-encode** cizí text (jednoznačné hranice), vlastní instrukce **nedávat** do tool results (model je považuje za nedůvěryhodné) – poslat v následném user turnu nebo mid-conversation system message, least privilege, **screening tool outputů Haiku 5.5 + structured output** (`injection_suspected: bool`; `stop_reason: refusal` brát jako pozitivní), red-team vlastního agenta. Přímé útoky: harmlessness screen, input validace, throttling recidivistů. Computer/browser use mají serverové klasifikátory. | Přímo aplikovatelné; nejlevnější vrstva (Haiku 5.5 $0,10/MTok). | [73] |
| **Anthropic research „Mitigating the risk of prompt injections in browser use“** | 24. 11. 2025 | RL trénink na odmítání vložených instrukcí + klasifikátory na všem untrusted obsahu; ASR (Best-of-N útočník): Opus 4.5 model 8,0 % → se safeguards **1,4 %**; Sonnet 4.5 13,8 % → 1,9 %; Haiku 4.5 12,0 % → 2,4 %. „Prompt injection is not solved“; „even 1 % still represents meaningful risk“. | Potvrzuje: model + klasifikátor ≠ dostatečné; nutné deterministické hranice v kódu. | [74] |
| **OpenAI agent safety guidance** | aktuální | „Untrusted data never directly drives agent behavior“ – extrahovat jen strukturovaná pole (enum/validované JSON), untrusted vstup nikdy do developer message, **structured outputs mezi uzly** (žádný free-form kanál), approval gates pro MCP nástroje, vestavěné guardrails (PII, jailbreak) jsou „first wave, not foolproof“, evals + trace grading. | Totožný závěr jako Anthropic: struktura a schvalování v kódu. | [75] |
| **Dual LLM (Willison, 25. 4. 2023)** | vzor | Privileged LLM (nástroje, jen důvěryhodný vstup) vs. Quarantined LLM (čte untrusted, bez nástrojů); výsledky Q-LLM jen jako proměnné `$VAR` v kontroleru (obyčejný kód), výjimka: výstup omezený na pevné kategorie. Limity: složitost, UX, social engineering. | Prakticky: „Q-LLM“ = Haiku/Sonnet se structured outputem, který z e-mailu vytáhne `{intent, requested_date, amount, …}`; „P-LLM“ = Bára pracuje jen s těmito poli a plným textem jen pro zobrazení uživateli. | [76] |
| **Lethal trifecta (Willison, 16. 6. 2025)** | vzor | Přístup k soukromým datům + expozice untrusted obsahu + možnost externí komunikace = exfiltrace. Mitigace: nekombinovat všechny tři; po požití untrusted vstupu omezit akce s následky; 95% guardrail „not good enough“. | Bára má všechny tři (data firmy, maily zákazníků, odesílání SMS/e-mailů) ⇒ třetí nohu (odesílání) musí držet kód: allowlist příjemců odvozený z konverzace/zákazníka, ne z textu zprávy. | [77] |
| **CaMeL (DeepMind, 4/2025; Willison 11. 4. 2025)** | výzkum + referenční implementace | P-LLM generuje program v omezeném Pythonu, interpreter značkuje data **capabilities** (zdroj, kdo smí číst), policy rozhoduje o akcích (např. e-mail jen na důvěryhodného příjemce, jinak dotaz na uživatele); Q-LLM parsuje untrusted bez nástrojů. Bez AI v bezpečnostní vrstvě. Limity: údržba politik, únava ze schvalování. | „CaMeL-lite“ v PHP: každý údaj v kontextu agenta nese `source` (user / customer_email / system), nástroje s následky kontrolují politiku nad zdroji argumentů (příjemce z `customer_email` ⇒ approval). | [78] |
| **Spotlighting (Microsoft, Hines et al., 3/2024)** | výzkum | Delimiting (ASR ~60 % → ~30 %, nedoporučeno), **datamarking** (mezery → značka, ASR GPT-3.5 50 % → 3,1 %, GPT-4 Q&A 1,0 %, bez poklesu výkonu – doporučeno jako minimum), encoding/base64 (ASR 0–1,8 %, ale horší výkon u slabších modelů). | Levná promptová vrstva; Anthropic ekvivalent = JSON-encoding + `tool_result`. Azure Prompt Shields „Spotlighting (preview)“ = base64 s vedlejším efektem (model zmiňuje kódování). | [79], [80] |
| **Llama Prompt Guard 2** | 86M (mDeBERTa, multilingual) / 22M; Llama 4 Community License; 512 tokenů kontext | Binární klasifikátor injekce/jailbreak; eval jazyky EN, FR, DE, HI, IT, PT, ES, TH – **čeština netestována**; 86M: EN AUC 0,998, ~92 ms/klasifikace na A100; AgentDojo prevence 81,2 % při 3% ztrátě utility. Llama Guard 4 (12B) je obsahová bezpečnost (14 kategorií), **ne** injekce. | Self-host model navíc (GPU/CPU), bez českých dat; použitelný jen jako doplňkový signál, ne jako hranice. | [81], [82] |
| **Azure Prompt Shields** | GA; tool-response intervention point a Spotlighting v preview | User prompt attacks + document attacks (e-maily, web, tool results); „primarily trained and evaluated on English… evaluate… in every language used by your application“; v AACS API neblokuje, vrací `attackDetected` (max 5 dokumentů). | Pro češtinu nutné vlastní vyhodnocení; další cloud (Azure). | [80] |
| **Lakera Guard** | API `POST https://api.lakera.ai/v2/guard` (prompt attacks, PII, obsah, neznámé odkazy; policy, Detect mode); ceník, free tier (sekundárně 10k req/měs.), EU endpoint a jazyky **(neověřeno z primárního zdroje)** | — | SaaS klasifikátor; bez ověřené EU rezidence a češtiny. | [83], [84] |

#### D.2 Co musí být v kódu, ne v promptu

1. **Zdrojová hranice:** všechny zprávy zákazníků (e-mail, SMS, hlas-transkript) vstupují **pouze** jako `tool_result` s JSON-encoded obsahem a explicitním `source` (Anthropic guidance); nikdy se nekonkatenují do system/user promptu.
2. **Kvaranténa + struktura:** z untrusted textu nejprve samostatné volání (Haiku 5.5) se `output_config` vytáhne strukturovaná pole (záměr, datum, částka, adresa) + `injection_suspected`; hlavní agent dostává tato pole a plný text jen jako „pro zobrazení“ (Dual LLM / OpenAI „structured outputs between nodes“).
3. **Tool allowlist podle zdroje/kanálu:** v běhu, který zpracovává zákaznickou zprávu, jsou nástroje s následky (odeslat zprávu, změnit cenu, smazat, platba) buď nedostupné, nebo vždy `Approvable`; nástroje jen pro čtení jsou scoped na `company_id` (RLS) a na daný subjekt (zákazník, zakázka).
4. **Politika nad argumenty (CaMeL-lite):** příjemci zpráv a částky se validují proti DB (zákazník v konverzaci, limity firmy), ne proti textu; argument, jehož hodnota pochází z untrusted zdroje a míří do side-effect nástroje ⇒ approval.
5. **Žádná tajemství v kontextu**, egress allowlist (jen vaše API/providery), limity kroků (`MaxSteps`), tokenů (`Stop::unless(usage < N)`), nákladů a rate limity per firma (LLM10).
6. **Audit:** každý tool call s argumenty, zdrojem, rozhodnutím politiky a schválením v PG (nezbytné pro incident review i pro evals v E).
7. **Výstupy:** odpovědi agenta do UI/HTML escapovat (LLM05), odkazy ze zákaznických zpráv neklikat/nefetchovat automaticky.

V promptu zůstává: policy o nedůvěryhodném obsahu, označení zdrojů, instrukce „nahlas, nejednej“ při detekci instrukcí v obsahu.

#### D.3 Doporučení pro Remeslobot

Bára naplňuje „lethal trifectu“, proto obrana musí být architektonická: (1) zákaznický obsah jen přes `tool_result` + JSON-encoding + kvaranténní extrakce do strict schématu Haiku 5.5 (levné: ~$0,10/MTok), (2) side-effect nástroje v „zákaznickém“ běhu gatované `Approvable` s politikou nad původem argumentů a allowlistem příjemců z DB, (3) RLS + per-run tool allowlist v kódu, (4) audit a limity. Externí guard modely (Prompt Guard 2, Prompt Shields, Lakera) nemají doloženou češtinu ani EU rezidenci a Anthropic sama ukazuje, že i s klasifikátory zůstává ASR ~1–2 % – mohou být jen doplňkový signál do `injection_suspected`, nikdy jediná hranice. Do pilotu zařadit red-team sadu (e-maily/SMS s injekcemi) jako součást evals (E).

---

### E. Eval nástroje

#### E.1 Tabulka možností

| Název | Verze / licence / cena | Co umí | Trade-off pro PHP projekt | Zdroj |
|---|---|---|---|---|
| **promptfoo** | MIT, ~26,7k★; Community zdarma (vč. red team do 10k probes/měs.), Enterprise/On-prem custom | YAML config (prompts, providers, tests, assertions); deterministické: `equals`, `contains`, `icontains`, `regex`, `is-json`, `javascript`, `python`, `cost`, `latency`, `levenshtein`; model-graded: `llm-rubric`, `factuality`, `model-graded-closedqa`, `answer-relevance`, `g-eval`, `similar` (embeddings) – grading provider nastavitelný per assertion. **Exec provider** (`exec: php artisan bara:eval-run` – prompt, options JSON a context JSON jako argumenty, stdout = output) a **HTTP provider** (templating těla, `transformResponse`, auth, session handling, tool definice `{{tools}}`/`transformToolsFormat`). GitHub Action `promptfoo/promptfoo-action@v1` (Node ≥ 22.22) – před/po eval změněných promptů, komentář do PR, cache LLM volání přes `actions/cache`; red-team workflow. | Node v CI je triviální (`npx promptfoo`); přes exec/HTTP lze testovat **celý Laravel agent** (tool calls, approvals), ne jen prompt. Chybí nativní multi-step agent loop – řešit tím, že exec provider vrátí JSON s trajektorií a assertions jdou přes `javascript`. | [85], [86], [87], [88], [89], [90] |
| **Braintrust** | Starter $0 ($10 model kreditů, 1 GB, 10k scores, 14 dní), Pro $249/měs., Enterprise custom; EU: hybrid/self-host data plane jen Enterprise; blog uvádí EU region pro SaaS data plane **(sekundární/blog)** | Evals (LLM-judge, autoevals, code scorers), logs, playground, datasets; TS/Py SDK. | Bez PHP SDK; EU rezidence jen na Enterprise/hybrid ⇒ drahé pro jednoho vývojáře. | [91], [92] |
| **LangSmith** | Developer $0 (5k traces), Plus $39/seat (10k traces), Enterprise (self-host/hybrid); cloud **US nebo EU** | Tracing, online/offline evals, datasets, annotation queues, Tuned Evaluators (beta, jen US), Prompt Hub, Deployment (ex-LangGraph Platform). | Bez PHP SDK (OTel ano – neověřeno pro LangSmith); hodnota hlavně pro LangChain stack. | [93], [12] |
| **Langfuse** | MIT (kromě `ee/`), ~36,8k★; Cloud: Hobby $0 (50k units, 30 dní), Core $29 (100k), Pro $199, Enterprise $2 499; regiony **US/EU/JP**; self-host (Docker Compose/Helm; ClickHouse + Redis + Postgres + S3 **(komponenty částečně neověřeny z README)**) | Tracing (OTel), sessions/users, cost tracking, LLM-as-judge evaluators, custom scores, human annotation, datasets/experiments, prompt management (verze, labels, playground). | **OTel ingest ⇒ použitelné z PHP** (Anthropic PHP SDK emituje OTel spany). EU cloud za $0–29 nebo self-host. | [94], [95], [3] |
| **Arize Phoenix / Arize AX** | Phoenix: Elastic License 2.0, self-host (pip/Docker/Helm), Py + TS balíčky, OTel/OpenInference; AX cloud: Free (25k spans, 15 dní), Pro $50, Enterprise; regiony **US/EU/CA** | Tracing, LLM evals, datasets/experiments, playground, prompt management, MCP endpoint. | ELv2 (ne OSI); jinak podobné Langfuse. | [96], [97] |
| **DeepEval** | Apache 2.0, Python ≥ 3.9, pytest-style (`deepeval test run`) | G-Eval, hallucination, faithfulness, tool correctness, konverzační metriky (knowledge retention, role adherence…), agent/MCP metriky; Confident AI cloud. | Python test runner; pro PHP projekt by znamenal druhý test stack. | [98] |
| **Inspect AI (UK AISI)** | MIT, ~3,1k★, Python | Datasets/solvers/scorers, agenti, sandboxing (Docker/K8s), model-graded scorers, 200+ benchmarků, log viewer. | Výzkumně orientované; Python. | [99], [100] |
| **OpenAI Evals API** | **Rušeno**: read-only pro stávající uživatele 31. 10. 2026, vypnutí 30. 11. 2026 | `data_source_config`, `testing_criteria` (string_check, model graders…), runs, webhooks. | Nepoužívat. | [101] |
| **Anthropic eval guidance** | docs | Kritéria SMART, grading: code-based (exact match, cosine, ROUGE-L), LLM-based (Likert, binární), human; tipy: task-specific vč. edge cases, automatizovat, **objem nad kvalitou**, **grader = jiný model než generátor**. | Rámec pro návrh vlastní sady. | [102] |
| **Vlastní YAML + PHP runner** | — | Pest/PHPUnit datasety z YAML, `Agent::fake()`/`fakeWithPendingApprovals` (Laravel AI SDK) pro deterministické testy smyčky a approvals bez LLM; „live“ sada volající model s asserty na tool calls a strict JSON. | + Jeden jazyk, přístup k DB/RLS/fixtures. − Žádné UI, žádné LLM-rubric knihovny, reporting si píšete. | [30] |

#### E.2 Trade-offy

- **Deterministické vs. LLM-as-judge:** u Báry je většina kritických chování deterministicky ověřitelná (zavolal správný nástroj se správnými argumenty? vyžádal approval? dodržel strict schéma? neodeslal zprávu na adresu z e-mailu?). LLM-rubric (tón, čeština, úplnost odpovědi) dává smysl až nad tím a musí jít jiným modelem (např. Sonnet 5.5 hodnotí výstup Haiku, nebo naopak), s nižší vahou.
- **PR vs. nightly:** PR = malá sada (desítky případů) s cache (promptfoo cache / `actions/cache`), ideálně deterministické asserty + `Agent::fake()` testy bez LLM; nightly = plná sada (stovky případů vč. red-team injekcí) s LLM-judge; cena při Haiku 5.5 ($0,10/$0,50 per MTok) je u stovek případů v jednotkách USD za noc, u Sonnet 5.5 desítky.
- **Observabilita vs. evals:** Langfuse/Phoenix sbírají produkční trace a umožňují z nich dělat datasety; promptfoo dělá regresní běhy. Obojí se doplňuje.

#### E.3 Doporučení pro Remeslobot

Regresní evals postavit na **promptfoo** (MIT, YAML, CI action, cache) s **exec/HTTP providerem, který spouští skutečný Laravel agent v Dockeru** (`docker compose run --rm api php artisan bara:eval …`) a vrací JSON trajektorii (tool calls, approvals, finální strict JSON); asserty na PR převážně deterministické (`javascript`/`is-json`/`contains`), plus Pest testy s `Agent::fake()` pro smyčku a approval flow úplně bez LLM. Nightly rozšířit o `llm-rubric` (jiný model než generátor) a red-team sadu injekcí z oddílu D. Pro produkční trace použít **Langfuse EU cloud (Hobby/Core $0–29) nebo self-host**, plněný přes OTel z Anthropic PHP SDK, a z problémových trace tvořit nové YAML případy. Braintrust/LangSmith/DeepEval/Inspect nepřinášejí pro PHP projekt nic navíc za cenu dalšího jazyka nebo US-only/Enterprise rezidence; OpenAI Evals je k 30. 11. 2026 vypínán.

---

### Zdroje (ověřeno 1. 11. 2026, pokud není uvedeno jinak)

1. Anthropic PHP SDK docs – https://platform.claude.com/docs/en/cli-sdks-libraries/sdks/php
2. Anthropic tool runner (SDK) – https://platform.claude.com/docs/en/agents-and-tools/tool-use/tool-runner
3. anthropic-sdk-php (GitHub, oficiální, Apache-2.0) – https://github.com/anthropics/anthropic-sdk-php
4. Claude Agent SDK overview – https://code.claude.com/docs/en/agent-sdk/overview
5. Claude Agent SDK permissions – https://code.claude.com/docs/en/agent-sdk/permissions.md
6. Claude Managed Agents overview – https://platform.claude.com/docs/en/managed-agents/overview
7. OpenAI Agents SDK – human in the loop – https://openai.github.io/openai-agents-python/human_in_the_loop/
8. OpenAI Agents SDK docs / GitHub – https://openai.github.io/openai-agents-python/ ; https://github.com/openai/openai-agents-python
9. Temporal × OpenAI Agents SDK integrace – https://docs.temporal.io/develop/python/integrations/openai-agents ; https://pypi.org/project/temporalio-openai-agents/
10. LangGraph interrupts – https://docs.langchain.com/oss/python/langgraph/interrupts
11. LangGraph 1.0 GA (changelog) – https://changelog.langchain.com/announcements/ann_lxOZRCoFw2Qn9 ; langgraph-checkpoint-postgres – https://pypi.org/project/langgraph-checkpoint-postgres/1.0.0
12. LangSmith Deployment (ex-LangGraph Platform) – https://www.langchain.com/langgraph-platform
13. Vercel AI SDK – agents overview – https://ai-sdk.dev/docs/agents/overview
14. Vercel AI SDK – loop control – https://ai-sdk.dev/docs/agents/loop-control
15. Vercel AI SDK 6 beta announcement – https://ai-sdk.dev/v5/docs/announcing-ai-sdk-6-beta (datum GA 22. 12. 2025 ze sekundárních článků, neověřeno)
16. Mastra docs – https://mastra.ai/docs
17. Mastra suspend & resume – https://mastra.ai/docs/workflows/suspend-and-resume
18. Pydantic AI overview – https://pydantic.dev/docs/ai/overview/
19. Pydantic AI deferred tools – https://pydantic.dev/docs/ai/deferred-tools/
20. Google ADK – https://adk.dev/
21. Temporal AI cookbook – human in the loop (Python) – https://docs.temporal.io/ai-cookbook/human-in-the-loop-python
22. Temporal PHP SDK docs – https://docs.temporal.io/develop/php ; GitHub – https://github.com/temporalio/sdk-php
23. Temporal Cloud pricing – https://temporal.io/pricing
24. Temporal Cloud regions – https://docs.temporal.io/cloud/regions
25. StartupHub.ai kritika Temporal human API (sekundární) – https://www.startuphub.ai/news/temporal-s-human-api-pitch-leaves-auth-unanswered
26. Inngest AgentKit – https://agentkit.inngest.com/
27. Neoficiální PHP balíčky pro Inngest – https://packagist.org/packages/highfive/inngest-php ; https://packagist.org/packages/dealnews/inngest-php-sdk
28. Restate docs – https://docs.restate.dev/
29. laravel/ai (GitHub) – https://github.com/laravel/ai
30. Laravel AI SDK docs 13.x – https://laravel.com/framework/docs/13.x/ai-sdk (sekce Agents, Tools, Human Tool Approval, Streaming/Stream protocols, Queueing, Embeddings, Failover, Testing)
31. Laravel MCP docs – https://laravel.com/framework/docs/13.x/mcp
32. Prism (GitHub) – https://github.com/prism-php/prism
33. Prism docs – structured output – https://prismphp.com/core-concepts/structured-output.html
34. Prism docs – tools – https://prismphp.com/core-concepts/tools-function-calling.html
35. Prism Relay (MCP klient) – https://github.com/prism-php/relay
36. NeuronAI (GitHub) – https://github.com/inspector-apm/neuron-ai
37. NeuronAI human-in-the-loop – https://docs.neuron-ai.dev/workflow/human-in-the-loop
38. LLPhant (GitHub) – https://github.com/LLPhant/LLPhant
39. PostgreSQL docs – text search dictionaries – https://www.postgresql.org/docs/current/textsearch-dictionaries.html
40. pgvector README – https://github.com/pgvector/pgvector
41. pgvector hybrid search / RRF example – https://github.com/pgvector/pgvector-python/blob/master/examples/hybrid_search/rrf.py
42. pgvectorscale – https://github.com/timescale/pgvectorscale
43. hunspell_cs_cz (Pigsty, sekundární) – https://ext.pigsty.io/e/hunspell_cs_cz/
44. PostgreSQL docs – pg_trgm – https://www.postgresql.org/docs/current/pgtrgm.html
45. Discourse: custom Czech dictionary for Postgres FTS (sekundární) – https://meta.discourse.org/t/custom-dictionary-for-postgres-fulltext-search/153095
46. Supabase hybrid search (RRF SQL) – https://supabase.com/docs/guides/ai/hybrid-search
47. Mem0 Platform vs OSS – https://docs.mem0.ai/platform/platform-vs-oss
48. Mem0 pricing – https://mem0.ai/pricing
49. Mem0 OSS (GitHub) – https://github.com/mem0ai/mem0
50. Graphiti (GitHub) – https://github.com/getzep/graphiti
51. Zep pricing – https://www.getzep.com/pricing
52. Letta (GitHub) – https://github.com/letta-ai/letta
53. Letta memory docs – https://docs.letta.com/guides/agents/memory
54. LangMem – https://langchain-ai.github.io/langmem/
55. Anthropic memory tool – https://platform.claude.com/docs/en/agents-and-tools/tool-use/memory-tool
56. Anthropic context editing / compaction – https://platform.claude.com/docs/en/build-with-claude/context-editing
57. OpenAI memory (sekundární; žádný primární zdroj nalezen) – https://mem0.ai/blog/how-to-add-memory-to-openai-responses-api-agents
58. Anthropic structured outputs – https://platform.claude.com/docs/en/build-with-claude/structured-outputs
59. Anthropic strict tool use – https://platform.claude.com/docs/en/agents-and-tools/tool-use/strict-tool-use
60. Anthropic fine-grained tool streaming – https://platform.claude.com/docs/en/agents-and-tools/tool-use/fine-grained-tool-streaming
61. OpenAI structured outputs – https://developers.openai.com/api/docs/guides/structured-outputs
62. Gemini structured output – https://ai.google.dev/gemini-api/docs/structured-output
63. Mistral structured output – https://docs.mistral.ai/capabilities/structured-output/custom_structured_output (detailní stránka nenačtena)
64. MCP spec (latest = 2026-07-28) – https://modelcontextprotocol.io/specification/latest
65. MCP 2026-07-28 changelog – https://modelcontextprotocol.io/specification/2026-07-28/changelog
66. MCP 2025-11-25 changelog – https://modelcontextprotocol.io/specification/2025-11-25/changelog
67. Anthropic prompt caching – https://platform.claude.com/docs/en/build-with-claude/prompt-caching
68. OpenAI prompt caching – https://developers.openai.com/api/docs/guides/prompt-caching
69. Anthropic pricing – https://platform.claude.com/docs/en/about-claude/pricing
70. Gemini context caching – https://ai.google.dev/gemini-api/docs/caching
71. Gemini pricing – https://ai.google.dev/gemini-api/docs/pricing
72. OWASP Top 10 for LLM Applications 2025 – https://genai.owasp.org/llm-top-10/
73. Anthropic – mitigate jailbreaks and prompt injections – https://platform.claude.com/docs/en/test-and-evaluate/strengthen-guardrails/mitigate-jailbreaks
74. Anthropic research – prompt injection defenses (24. 11. 2025) – https://www.anthropic.com/research/prompt-injection-defenses
75. OpenAI – Agent Builder safety – https://developers.openai.com/api/docs/guides/agent-builder-safety
76. Simon Willison – Dual LLM pattern (25. 4. 2023) – https://simonwillison.net/2023/Apr/25/dual-llm-pattern/
77. Simon Willison – The lethal trifecta (16. 6. 2025) – https://simonwillison.net/2025/Jun/16/the-lethal-trifecta/
78. Simon Willison – CaMeL (11. 4. 2025) – https://simonwillison.net/2025/Apr/11/camel/
79. Hines et al., Spotlighting (arXiv 2403.14720, 20. 3. 2024) – https://arxiv.org/html/2403.14720
80. Azure AI Content Safety – Prompt Shields (aktualizováno 28. 8. 2026) – https://learn.microsoft.com/en-us/azure/ai-services/content-safety/concepts/jailbreak-detection
81. Llama Prompt Guard 2 86M (HF model card) – https://huggingface.co/meta-llama/Llama-Prompt-Guard-2-86M
82. Llama Guard 4 12B (HF model card) – https://huggingface.co/meta-llama/Llama-Guard-4-12B
83. Lakera Guard quickstart – https://docs.lakera.ai/docs/quickstart
84. Lakera pricing – agregátory (sekundární, neověřeno) – https://www.costbench.com/software/ai-security/lakera-guard/
85. promptfoo docs – intro – https://www.promptfoo.dev/docs/intro/
86. promptfoo – assertions – https://www.promptfoo.dev/docs/configuration/expected-outputs/
87. promptfoo – custom script (exec) provider – https://www.promptfoo.dev/docs/providers/custom-script/
88. promptfoo – HTTP provider – https://www.promptfoo.dev/docs/providers/http/
89. promptfoo – GitHub Action – https://www.promptfoo.dev/docs/integrations/github-action/
90. promptfoo (GitHub, MIT) a pricing – https://github.com/promptfoo/promptfoo ; https://www.promptfoo.dev/pricing/
91. Braintrust pricing – https://www.braintrust.dev/pricing
92. Braintrust EU / self-hosting – https://braintrust.dev/docs/security ; https://www.braintrust.dev/blog/eu-privacy-compliance (blog)
93. LangSmith pricing – https://www.langchain.com/pricing
94. Langfuse pricing – https://langfuse.com/pricing
95. Langfuse (GitHub) – https://github.com/langfuse/langfuse
96. Arize Phoenix (GitHub, ELv2) – https://github.com/Arize-ai/phoenix
97. Arize pricing – https://arize.com/pricing/
98. DeepEval (GitHub) – https://github.com/confident-ai/deepeval
99. Inspect AI docs – https://inspect.aisi.org.uk/
100. Inspect AI (GitHub, MIT) – https://github.com/UKGovernmentBEIS/inspect_ai
101. OpenAI Evals guide (deprecation notice) – https://developers.openai.com/api/docs/guides/evals
102. Anthropic – develop tests / evals – https://platform.claude.com/docs/en/test-and-evaluate/develop-tests

---

## Část 2: LLM provideři a modely

Stav k 1. 11. 2026. Všechny údaje ověřeny z primárních zdrojů v ten den, pokud není uvedeno „(neověřeno)“. Ceny v USD za 1M tokenů, pokud není uvedeno jinak. Kurz ČNB 30. 10. 2026: 21,814 Kč/USD, 24,360 Kč/EUR; pro výpočty používám konzervativních **23,5 Kč/USD** a **24,4 Kč/EUR** (zadání: 23–24 Kč/USD).

Role, které řešíme:

1. **Hlavní konverzační agent** – tool use, strukturovaný výstup, TTFT ≈ 1 s pro telefon.
2. **Levný/rychlý model** – klasifikace, extrakce (Hlídač, zametač, routing).
3. **Silnější model** – složité případy, eskalace.
4. **Vision** – čtení fotek faktur a ceníků.

---

### 0. Klíčové posuny oproti dosavadním předpokladům projektu

- **Anthropic přímo (api.anthropic.com) nenabízí EU rezidenci.** Parametr `inference_geo` má jen hodnoty `"global"` a `"us"`; workspace geo (uložení dat) je jen `"us"`. EU rezidence Claude existuje pouze přes **Amazon Bedrock** (geo profil `eu.anthropic.*`) a **Google Cloud (Google managed)** multi-region `eu`. Microsoft Foundry má jen US Data Zone. [A-DR]
- Modelové řady se posunuly: aktuální Claude je **Haiku 5.5 / Sonnet 5.5 / Opus 5.5** (Haiku 5.5 vydán 7. 10. 2026, $0,10/$0,50; Haiku 4.5 je legacy, $1/$5). [A-MOD][A-H55]
- OpenAI: **GPT-6 Luna** ($0,10/$0,50) je nástupce mini/nano; GPT-5-mini/nano stále existují, ale AA je vede jako deprecated. [O-PRICE]
- Google: **Gemini 3.8 Flash** a **Gemini 4 Argon**; 2.5 řada je „limited access“. Oznámené **zdražení 2×** (Argon 1. 12. 2026, 3.8 Flash 1. 1. 2027) – pro pilot 4/2027 počítat s vyššími cenami. [G-PRICE]
- Mistral: **Small 4** (Apache 2.0, $0,15/$0,60) a **Large 4** (preview, $0,70/$2,10); Medium 3.5 a Large 3 se retirují **30. 4. 2027**, tj. přesně v době pilotu. [M-PRICE][M-MOD]
- Český jazyk: **žádný z velkých providerů nepublikuje číslo pro češtinu.** Anthropic tabulka multilingual má 14 jazyků bez češtiny; OpenAI MMMLU bez češtiny; Google jen deklaruje „Czech (cs)“ v seznamu podporovaných jazyků; Mistral Large 4 „všechny úřední jazyky EU“. BenCzechMark měří jen open-weight modely. **Vlastní český eval set je nutnost.** [A-ML][CZ-*]

---

### 1. Anthropic Claude (Haiku 5.5 / Sonnet 5.5 / Opus 5.5)

#### Modely a ceny (Claude API, globální routing) [A-PRICE][A-MOD]

| Model | Vstup | Cache write 5 min / 1 h | Cache read | Výstup | Kontext / max výstup |
|---|---|---|---|---|---|
| Haiku 5.5 (prompt ≤ 100k) | 0,10 | 0,125 / 0,20 | 0,01 | 0,50 | 1M / 128k |
| Haiku 5.5 (prompt > 100k) | 0,50 | 0,625 / 1,00 | 0,05 | 2,50 | |
| Sonnet 5.5 | 2,00 | 2,50 / 4,00 | 0,10 (5 %) | 10,00 | 1M / 128k |
| Opus 5.5 | 4,00 | 5,00 / 8,00 | 0,20 (5 %) | 20,00 | 1M / 128k |
| Haiku 4.5 (legacy) | 1,00 | | 0,10 | 5,00 | 200k |

- Batch API −50 %. Haiku 5.5 používá nový tokenizer: stejný text ≈ **+30 % tokenů** oproti Haiku 4.5. [A-H55]
- Minimální cachovatelný prompt: 512 tokenů (Haiku 5.5, Sonnet 5.5, Opus 5.5); max 4 breakpointy; TTL 5 min (zdarma obnovováno) nebo 1 h; automatické cachování přes top-level `cache_control`. [A-CACHE]
- Retirement: Haiku 5.5 ne dříve než 7. 10. 2027; Sonnet 5.5 ne dříve než 28. 9. 2027 (první strana; partnerské platformy mají vlastní termíny). [A-MOD]

#### EU rezidence a cesty přístupu

| Cesta | EU zpracování | EU uložení | Cena vs. list | Poznámky |
|---|---|---|---|---|
| Claude API (api.anthropic.com) | **NE** (`inference_geo` jen `us`/`global`) | **NE** (workspace geo jen `us`) | 1,0× (global), 1,1× (us) | Pro EU rezidenci nepoužitelné. [A-DR] |
| **Amazon Bedrock, geo profil `eu.anthropic.claude-haiku-5-5`** | ANO – ze zdrojového regionu eu-central-1 routuje jen do Frankfurt, Stockholm, Milán, Španělsko, Irsko, Paříž | ANO – data v klidu (vč. abuse store) v regionu zpracování | geo profil = standardní cena; global ≈ −10 %; regionální endpoint +10 % (dle Anthropic docs). Agregátory uvádějí EU profil **$0,11/$0,55** pro Haiku 5.5 (neověřeno na AWS ceníku, JS). | Pozor: z eu-west-2 (Londýn) a eu-central-2 (Curych) profil zahrnuje i UK/CH – zdrojový region volit v EU-27. Žádný „in-region only“ endpoint pro Haiku 5.5 v EU. [B-H55][B-CRI][A-BED] |
| Google Cloud, Google managed, multi-region `eu` (`aiplatform.eu.rep.googleapis.com`) | ANO („ML processing stays within that specific geographical region“, pokrývá jen členské státy EU) | ANO | +10 % oproti global | Regionální endpointy (europe-west1 apod.) jen pro Sonnet 4.6 a starší; pro 5.5 jen global nebo multi-region. [A-GCP][G-DR] |
| Microsoft Foundry | Jen Global Standard nebo **US** Data Zone | – | 1,1× pro US DZ | Pro EU nevhodné. [A-FND] |
| Claude Platform on AWS / Google Cloud (Anthropic managed) | `inference_geo` jen us/global | workspace geo `us` | | Nevhodné. [A-DR] |

#### GDPR / DPA

- Anthropic DPA (účinnost 24. 2. 2025): Anthropic = zpracovatel, EU SCC modul 2 a 3 inkorporovány, UK a Swiss addendum, subprocesoři na trust.anthropic.com (stránka JS – seznam neověřen), lhůta pro námitku 15 dní, výmaz do 30 dnů po ukončení. [A-DPA]
- Výchozí retence Claude API: vstupy/výstupy mazány do 30 dnů; při flagu trust&safety až 2 roky. ZDR jen na schválení přes sales. [A-RET][A-ZDR]
- **Na Bedrocku Anthropic DPA nehraje roli**: AWS provozuje model v „Model Deployment Account“, do kterého Anthropic nemá přístup („model providers don't have access to Amazon Bedrock logs or to customer prompts and completions“). Platí AWS GDPR DPA. Abuse detection: pro Claude Fable 5/5.1 AWS retenuje veškerý provoz 30 dní; pro Haiku/Sonnet/Opus 5.5 stránka explicitní retenci neuvádí (model „zero operator access“). Při cross-region inference se případně retenovaná data ukládají v cílovém regionu. [B-DP][B-ABUSE]

#### Funkce

- **Structured outputs**: `output_config.format` (json_schema) + `strict: true` na nástrojích; bez beta hlavičky; podporováno na Bedrock, Google managed i Foundry. Omezení: bez rekurze, bez `minimum/maximum`, `minLength`, `additionalProperties` musí být `false`; max 20 strict nástrojů. [A-SO]
- **Streaming**: SSE, tool input jako `input_json_delta` (partial JSON); fine-grained tool streaming (`eager_input_streaming`). Na Bedrock „mantle“ endpointu stejné SSE jako první strana. [A-STREAM][A-BED]
- **Thinking/effort**: Haiku 5.5 má adaptivní thinking zapnutý, `effort` default `medium`; pro telefon použít `effort: low` + `thinking: {"type":"disabled"}` (povoleno do `high`). Sonnet 5.5 thinking **nelze vypnout** (jen `between_tools`). Opus 5.5 thinking nelze vypnout vůbec. [A-EFF]
- **Rate limity** (Claude API): Start tier Haiku 5.5 4 000 RPM / 2M ITPM / 400k OTPM; cache-read tokeny se do ITPM nepočítají. Bedrock mantle: default 2M vstupních TPM. [A-RL][A-BED]
- **Vision**: obrázek 1000×1000 px ≈ 1 296 tokenů, 1092×1092 ≈ 1 521 tokenů; max 600 obrázků/požadavek; na Bedrock/Google jen base64, max 5 MB. PDF podporováno na API, na Bedrock dokumentové bloky se počítají do limitu. [A-VIS]
- **Latence** (Artificial Analysis, měřeno z USA na Anthropic API): Haiku 5.5 non-reasoning TTFT **nepublikováno**; Haiku 5.5 `low` 7,89 s (zahrnuje thinking!), `max` 341 s; Haiku 4.5 non-reasoning 0,58 s, 81 t/s; Sonnet 5.5 `low` 1,30 s, 105 t/s; Opus 5.5 `low` 6,16 s. Haiku 5.5 výstup 158–235 t/s. Anthropic sám TTFT nepublikuje („fastest model to date“; Box: ~polovina latence Haiku 4.5). [AA-LB][AA-H55][A-ANN]
- **Čeština**: oficiální tabulka relativního výkonu vs. angličtina (Sonnet 4.5 / Haiku 4.5) – 14 jazyků, **čeština chybí**; nejbližší analogie: polština ani jiný slovanský jazyk v tabulce není, nejslabší evropský jazyk (němčina) 97,0 % / 94,3 %. Neformální český test halucinací (TruthfulQA, 2/2026): Claude Sonnet 4.5 EN 0,911 → CS 0,853 (největší propad ze testovaných). [A-ML][CZ-HAL]
- **Lock-in**: Messages API je vlastní formát; OpenAI-kompatibilní vrstva existuje, ale Anthropic ji explicitně označuje za „not … production-ready“, ignoruje `strict`, nepodporuje caching, nefunguje na Bedrock/Vertex. [A-OAI]

---

### 2. OpenAI (přímo + Azure / Microsoft Foundry)

#### Modely a ceny (Standard tier) [O-PRICE]

| Model | Vstup | Cache read | Výstup | Kontext | Poznámka |
|---|---|---|---|---|---|
| GPT-6 Luna | 0,10 | 0,01 | 0,50 | 1,05M | nástupce mini/nano; cache write 1,25× (0,125) |
| GPT-6.1 Terra | 1,00 | 0,05 | 5,00 | 1,05M | |
| GPT-6.1 Sol | 2,00 | 0,10 | 10,00 | 1,05M | |
| GPT-6 Astra | 10,00 | 1,00 | 50,00 | 1,05M | |
| GPT-5.4 mini / nano | 0,75 / 0,20 | 0,075 / 0,02 | 4,50 / 1,25 | 400k | AA: deprecated |
| GPT-5 mini / nano | 0,25 / 0,05 | 0,025 / 0,005 | 2,00 / 0,40 | 400k | AA: deprecated |
| gpt-realtime-2.1-mini (audio) | 10,00 | 0,30 | 20,00 | | text 0,60/0,06/2,40 |

- **Regionální (EU) zpracování = +10 % uplift** pro modely vydané po 5. 3. 2026 (GPT-5.4+, 5.6, 6.x). Batch/Flex −50 %. [O-PRICE]
- Prompt caching: automatické, min 1 024 tokenů prefixu, read 0,1× (0,05× u 6.1 Sol/Terra), **cache write 1,25×** (30 min) nebo 2,5× (12 h). [O-CACHE]

#### EU rezidence (přímo) [O-DATA]

- EU je jedna ze tří geografií (US, EU, UAE) s **regionálním uložením i zpracováním**. Endpoint `https://eu.api.openai.com`; projekt musí být založen jako EU (nelze převést); eligibilita „confirmed through OpenAI sales“.
- Pro EU zpracování je navíc vyžadován schválený **Modified Abuse Monitoring nebo ZDR** + „Modified Retention amendment“. Chat Completions v EU nelze volat se `store=true`.
- EU-processing modely zahrnují gpt-6-luna/sol/astra, 6.1-sol/terra, 5.6-*, 5.4-mini/nano, 5-mini/nano, gpt-realtime-2.1(-mini), gpt-transcribe, TTS. SIP endpoint pro telefon: `sip-eu.api.openai.com`.
- Default retence API: abuse-monitoring logy až 30 dní. ZDR na schválení; nekryje files, vector stores, batches.
- DPA: openai.com/policies/data-processing-addendum vrací 403 (datum verze 1. 1. 2026 jen ze snippetů – **neověřeno**). Subprocesoři (Microsoft vč. Irsko/Francie, CoreWeave, Oracle) – **neověřeno**. SOC 2 Type 2, ISO 27001/27701/42001 (trust.openai.com).

#### Azure OpenAI / Microsoft Foundry [AZ-DEP][AZ-REG][AZ-ABUSE][AZ-QUOTA]

- **Data Zone Standard (EU)**: zpracování pouze v EU Data Boundary (může zahrnovat EFTA – Norsko, Švýcarsko); data v klidu vždy v geografii resource. Global Standard = kdekoli.
- GPT-6 Luna/Sol, 6.1 Sol/Terra, 5.6-* v DZ EU v regionech francecentral, germanywestcentral, italynorth, norwayeast, polandcentral, spaincentral, swedencentral, switzerlandnorth, westeurope. gpt-realtime-2.1 DZ EU jen francecentral + swedencentral; realtime-mini v EU DZ **není**.
- Cena DZ EU ≈ +10–20 % nad list (gpt-6-luna DZ $0,12/$0,012/$0,60 – z agregátoru azurespeed.com, oficiální stránka je JS – **neověřeno**).
- Abuse monitoring: flagované prompty až 30 dní, reviewers pro EEA v EEA; opt-out „modified abuse monitoring“ přes Limited Access formulář. Data se nesdílí s OpenAI. Microsoft Products and Services DPA platí automaticky.
- Kvóty: Tier 1 gpt-6-luna 100k TPM DZ / 250k Global; Tier 3 1,1M / 2,5M.

#### Funkce a latence

- Structured Outputs `strict: true`, function calling strict (`additionalProperties:false` + vše required), streaming tool-call delt (`response.function_call_arguments.delta`). GPT-6 Astra / 6.1 Sol vyžadují Responses API; od GPT-5.4 Chat Completions nepodporuje tool calling s `reasoning_effort != none`. Assistants API ukončeno 26. 8. 2026. [O-SO][O-FC][O-RESP]
- Rate limity: tiery Free/Build/Launch/Grow; Luna Build 5 000 RPM / 2M TPM. [O-RL]
- Latence (AA): **GPT-6 Luna non-reasoning TTFT 0,89 s, 115 t/s**; GPT-6.1 Terra non-reasoning 0,96 s, 90 t/s; gpt-5.4-nano non-reasoning 0,70 s. Reasoning varianty 60–140 s TTFT – pro telefon nutné `reasoning.effort: none/low`. [AA-LUNA][AA-LB]
- Čeština: MMMLU (14 jazyků) češtinu neobsahuje; žádné oficiální číslo. [CZ-MMMLU]

---

### 3. Google Gemini (Vertex AI / „Gemini Enterprise Agent Platform“ + Gemini API)

#### Modely a ceny (Gemini API, Standard; Vertex non-global +10 %) [G-PRICE][G-REGPRICE]

| Model | Vstup | Cache read | Výstup | Poznámka |
|---|---|---|---|---|
| Gemini 4 Argon | 2,00 → **4,00** od 1. 12. 2026 | 0,10 → 0,20 | 10 → **20** | jen implicitní cache |
| Gemini 3.8 Flash | 0,75 → **1,50** od 1. 1. 2027 | 0,075 → 0,15 | 3,75 → **7,50** | audio vstup, Live API ne |
| Gemini 3.5 Flash-Lite | 0,30 | 0,03 | 2,50 | |
| Gemini 3.1 Flash-Lite | 0,25 | 0,025 | 1,50 | |
| Gemini 2.5 Flash / Flash-Lite | 0,30 / 0,10 | 0,03 / 0,01 | 2,50 / 0,40 | „limited access“ |
| Gemini 3.8 Live (audio) | text 0,75 / audio 3,00 | | text 4,50 / audio 12,00 | 99 jazyků vč. cs |

- Batch/Flex ≈ −50 %, Priority ≈ 1,8×. Implicitní cache min 4 096 tokenů (3.x/Argon). Explicitní cache **není** na Argon.

#### EU rezidence [G-LOC][G-DR][G-TERMS]

- **Gemini API (ai.google.dev)**: placená data „may be stored transiently or cached in any country“ → **žádná EU garance**. Pro EU jen Vertex.
- **Vertex multi-region `eu`**: „ML processing stays within that specific geographical region“, pokrývá jen členské státy EU. Pro Gemini 3.8 Flash je `eu` multi-region **jediná** EU volba (jednotlivé europe-* regiony nezaručují in-region ML processing). Global endpoint = bez rezidence.
- Provisioned Throughput: overflow jde defaultně na global endpoint – pozor na rezidenci.
- Data governance: Google netrénuje na datech, ale „may log prompts to detect abuse“ (doba neuvedena); u některých modelů „ZDR may not be possible“; implicitní cache v klidu ≤ 24 h, lze vypnout. Cloud DPA se SCC 2021, námitka vůči subprocesorům 90 dní. [G-GOV][G-DPA]

#### Funkce, latence, čeština

- Function calling (parallel, streamed `step.delta`), structured output přes `response_format`/`responseSchema` (některé constrainty tiše odstraněny, hluboká schémata → 400), kombinace structured output + tools jen preview na Gemini 3. Kvóty: dynamic shared quota, „rate limits are not guaranteed“. [G-FC][G-SO][G-RL]
- Latence (AA): Gemini 3.8 Flash **high 24,7 s** TTFT, 120 t/s; non-reasoning varianta nepublikována; 3.5 Flash-Lite (reasoning) 6,59 s, 406 t/s; 2.5 Flash 0,36 s, 203 t/s (deprecated). [AA-G38][AA-G35L]
- Čeština: oficiální seznam „All Gemini models can understand the following languages“ obsahuje **Czech (cs)**; Live API cs. Global MMLU jen pro 2.5 (Flash-Lite 84,5 %). Neformální CS test: Gemini 3 Flash EN 0,886 → CS 0,855 (nejmenší propad). [G-LANG][CZ-HAL]

---

### 4. Mistral AI

#### Modely a ceny [M-PRICE][M-MOD]

| Model | Vstup | Cache read | Výstup | Licence | Poznámka |
|---|---|---|---|---|---|
| Mistral Small 4 (26.03) | 0,15 | 0,015 | 0,60 | Apache 2.0 | 119B MoE / 6B aktivních, 256k, text+obraz, hybridní reasoning |
| Mistral Large 4 (26.10, preview) | 0,70 | 0,07 | 2,10 | „Mistral Ecosystem Open Weight License“ (slíbeno) | 1T / 52B aktivních, multimodální |
| Ministral 3 14B / 8B / 3B | 0,20 / 0,15 / 0,10 | | 0,20 / 0,15 / 0,10 | Apache 2.0 | text+vision |
| Mistral Medium 3.5 | (1,50 / 7,50 neověřeno) | | | | **deprecated 31. 10. 2026, retire 30. 4. 2027** |
| Mistral OCR 4.1 / 3 | $4 / $2 za 1 000 stran | | | | |
| Voxtral (STT) | 0,0035–0,008 $/min | | | | voice agents $0,04/min |

- Batch −50 %. Prompt caching automatické, read 10 %, bloky 64 tokenů, bez poplatku za write. [M-CACHE]

#### EU rezidence a GDPR [M-REG][M-ZDR][M-DPA]

- **`api.eu.mistral.ai`** – inference v „multiple data centers in EU and EFTA countries“; cena **1,1×** (vstup, výstup, cache). Regionálně **jen chat completions + function calling**; Agents, Batch, Files API nejsou. Help center: servery ve Švédsku (snippet, neověřeno).
- Výchozí retence 30 dní; ZDR na žádost přes support (Mistral může odmítnout), jen pro bezstavové volání.
- DPA 27. 7. 2026, Mistral AI SAS Paříž, francouzské právo, SCC 2021/914; **lhůta pro námitku vůči subprocesorům jen 10 dní**. SOC 2 Type II, ISO 27001/27701.

#### Funkce, latence, čeština

- Function calling (`tool_choice` auto/any/none, parallel), structured output `response_format: json_schema` – schéma je prependováno do system promptu, **není dokumentována serverová garance (strict)**. OpenAI-kompatibilní `/v1/chat/completions`. Rate limity dle tieru spendu (čísla jen v konzoli). [M-FC][M-SO]
- Latence (AA): **Small 4 TTFT 0,83–0,88 s, 162–177 t/s**; Large 4 (high) 1,42 s, 161 t/s; Ministral 3 8B 0,84 s. [AA-MIS]
- Čeština: Small 3.1 model card vyjmenovává ~25 jazyků **bez češtiny**; Small 4 / Large 4 seznam nemají; Large 4 „trained on 160+ languages including every official language of the EU“. Mistral Small 4 je na BenCzechMark leaderboardu (skóre nevyčteno – Space je JS). Neformální CS test: Mistral Large 3 EN 0,793 → CS 0,761. [M-LANG][CZ-BCM][CZ-HAL]

---

### 5. Open-weight modely v EU hostingu

Zjištění: Llama 4 **nenabízí žádný EU host** a jeho model card češtinu nevyjmenovává. EU katalogy konvergují na **Qwen 3.5/3.6/3.8** (vision, čeština explicitně mezi 119 jazyky Qwen3), **Gemma 4** (26B-A4B, 31B), **gpt-oss-120b/20b**, Mistral Small 3.2/4, DeepSeek V4 Flash, GLM 5.x. [CZ-QWEN][CZ-L4]

| Host (lokalita) | Modely (výběr) | Cena €/1M vstup/výstup | Retence / DPA | API |
|---|---|---|---|---|
| **OVHcloud AI Endpoints** (FR) | gpt-oss-120b **0,08/0,40**, gpt-oss-20b 0,04/0,15, Qwen3.8-27B 0,40/2,70 (vision), Qwen3.5-397B 0,60/3,60, Qwen3.5-9B 0,10/0,15 | | „hosted and run in the EU“, zero retention mimo billing, ISO 27001, SOC 2, HDS; 400 req/min, SLA 99,5 % | OpenAI-compat, function calling + structured output |
| **Scaleway Generative APIs** (Paříž) | gpt-oss-120b 0,15/0,60, Gemma 4 26B 0,25/0,50, Qwen3.6-35B 0,25/1,50, Qwen3.5-397B 0,60/3,60, Mistral Small 3.2 0,15/0,35 (ceny ze snippetu/mirroru, web 403) | | netrénuje, HTTP obsah max 2 týdny jen pro vyšetření zneužití; DPA v AI Services Specific Conditions (neověřeno) | OpenAI-compat; AA: Gemma 4 26B TTFT 0,85 s, gpt-oss-120b 1,42 s |
| **IONOS AI Model Hub** (DE) | Qwen3.5-9B 0,10/0,15, Mistral Small 24B 0,10/0,30, gpt-oss-120b 0,15/0,65, Qwen3.8-27B 0,40/2,70, Qwen3.5-397B 0,60/3,60, LightOnOCR 2 0,15/0,30 | | prompty **nejsou logovány ani persistovány**, bez subprocesorů, DPA součástí smlouvy, ISO 27001, BSI C5 | OpenAI-compat, tool calling; limit 5 req/s |
| **STACKIT** (DE, Schwarz) | Gemma 4 31B 0,45/0,65, gpt-oss-120b 0,45/0,65, Qwen3.8-27B 0,45/0,65, Qwen3 VL 235B 1,50/1,75 | | neukládá, netrénuje | OpenAI-compat |
| **Nebius Token Factory** | gpt-oss-120b $0,15/0,60, Qwen3.5-397B 0,60/3,60 (neověřeno, stránka 404) | | **sdílené endpointy = region „Global“**; EU jen dedicated endpoint; ZDR opt-in | OpenAI-compat |
| T-Systems LLM Hub (DE) | gpt-oss, Qwen 3.8, Gemma 4, Mistral Small 4 | 0,20/0,65 příklad | **minimum €1 000/měsíc** | |
| Together / Fireworks | | | EU jen dedicated/Enterprise | |
| Hetzner GPU (self-host) | GEX63 RTX PRO 6000 96 GB **€999/měsíc**; GEX131 od €1 499 | | plná kontrola | vlastní vLLM |

- Latence (AA, medián providerů): **gpt-oss-120b 0,74–0,81 s, 206–250 t/s**; Gemma 4 31B non-reasoning 1,77 s, 61 t/s; Qwen3.8-27B ~4 s (reasoning i non-reasoning – pomalé pro telefon); Qwen3.6-35B-A3B 1,96 s. [AA-OSS][AA-LB]
- Aleph Alpha: PhariaAI opuštěno, Kolibri-1 bez veřejné ceny, fokus EN/DE – nerelevantní. DeepL: EU endpoint default, čeština ano, API Growth ≈ €23,80/měsíc + ~€22/1M znaků (neověřeno) – jen pro překlad, ne pro agenta. [AA-ALEPH][DEEPL]

---

### 6. České benchmarky – co skutečně existuje [CZ-*]

- **BenCzechMark** (BUT FIT, TACL 2025, 54 úloh): vyžaduje log-likelihoods → **jen open-weight**. V datech jsou Llama 4 Scout/Maverick, Qwen3.6/3.8, Gemma 3/4, Mistral Small 4, DeepSeek V4-Flash, EuroLLM; **bez Claude/GPT/Gemini/gpt-oss**. Skóre se renderují jen v HF Space (nevyčteno).
- **Czech-Bench** (CIIRC): leaderboard hází chybu, obsahuje jen 2024 modely (claude-3-opus, gpt-4o).
- **MiniCzechBenchmark** (NeurIPS 2025): trvalý propad 10–30 % EN→CS; multiple-choice přesnost ≠ kvalita české generace.
- **MMMLU (OpenAI)**: 14 jazyků, čeština **ne**. Global MMLU (Cohere) čeština ano, ale bez tabulky pro aktuální frontier modely.
- Neformální test halucinací v češtině (2/2026, 800 ot.): Claude Sonnet 4.5 0,911→0,853; Gemini 3 Flash 0,886→0,855; Mistral Large 3 0,793→0,761.
- Oficiální deklarace češtiny: Gemini (všechny modely) ANO; Qwen3 ANO; Gemma 3 „140+ jazyků“ bez seznamu; Llama 4 NE; Mistral Large 4 implicitně (EU jazyky); Claude bez seznamu („most world languages“); gpt-oss bez seznamu.

**Důsledek**: rozhodnutí o kvalitě češtiny nelze opřít o veřejná čísla. Před pilotem postavit vlastní eval (~200 reálných českých vstupů: SMS, mail, přepis hovoru, diktát řemeslníka, fotka faktury) a změřit 3–4 kandidáty na: správnost extrakce do JSON, přirozenost odpovědi (hodnocení LLM-judge + člověk), skloňování jmen/adres, čísla a částky.

---

### 7. Srovnávací tabulka (kandidáti pro role)

Ceny v USD/1M při EU rezidenci (včetně EU přirážky, kde existuje). TTFT = Artificial Analysis, non-reasoning/low varianta, měřeno z USA.

| Model / cesta | Role | Vstup / cache read / výstup (EU) | TTFT | EU zpracování + uložení | DPA / retence | Tools + strict JSON | Streaming tool delt | Cache | Čeština (důkaz) |
|---|---|---|---|---|---|---|---|---|---|
| **Claude Haiku 5.5 – Bedrock `eu.`** | 1, 2, 4 | 0,11 / 0,011 / 0,55 (≈ +10 %; agregátory, neověřeno) | non-reasoning nepublikováno; Haiku 4.5 0,58 s; Haiku 5.5 low 7,9 s (s thinkingem) | ANO (geo profil EU-27 z Frankfurtu) | AWS DPA; Anthropic bez přístupu; ZOA | ANO, strict + json_schema | ANO (`input_json_delta`) | 512 tok, 10 %, 4 breakpointy | žádné číslo; 14-jaz. tabulka bez cs |
| Claude Sonnet 5.5 – Bedrock `eu.` | 3 | 2,2 / 0,11 / 11 | low 1,30 s | ANO | AWS | ANO | ANO | 5 % cache read | – |
| Claude Haiku 5.5 – Google Cloud `eu` | 1, 2 (záloha) | +10 % | – | ANO (jen EU-27) | Google Cloud DPA, abuse log doba neuvedena | ANO | ANO | ANO | – |
| **GPT-6 Luna – Azure DZ EU** | 1, 2, 4 | 0,12 / 0,012 / 0,60 (+20 %, neověřeno) | **0,89 s**, 115 t/s | ANO (EU Data Boundary vč. EFTA) | MS DPA; flag 30 d, opt-out formulář | ANO (Responses API) | ANO | 1 024 tok, write 1,25× | MMMLU bez cs |
| GPT-6 Luna – OpenAI `eu.api` | alt. | 0,11 / 0,011 / 0,55 (+10 %) | 0,89 s | ANO (sales + MAM/ZDR) | DPA 403 (neověřeno) | ANO | ANO | ANO | – |
| GPT-6.1 Terra – Azure DZ EU | 3 | ~1,1 / 0,055 / 5,5 | 0,96 s | ANO | | ANO | ANO | ANO | – |
| **Mistral Small 4 – `api.eu.mistral.ai`** | 1, 2, 4 | 0,165 / 0,0165 / 0,66 (1,1×) | **0,83–0,88 s**, 162–177 t/s | ANO (EU+EFTA, Švédsko neověřeno) | DPA FR; 30 d, ZDR na žádost | function calling ANO; JSON schema **bez strict garance** | ANO | automatická, 10 %, bez write poplatku | Small 3.1 bez cs v seznamu; Apache 2.0 = lze self-host |
| Mistral Large 4 – EU | 3 | 0,77 / 0,077 / 2,31 | 1,42 s | ANO | | | | | „všechny jazyky EU“ |
| Gemini 3.8 Flash – Vertex `eu` | 1 (2027 ceny) | 1,65 / 0,165 / 8,25 (od 1. 1. 2027, +10 %) | high 24,7 s; non-reasoning nepublikováno | ANO (EU-27) | Google DPA; abuse log doba neuvedena | ANO (SO+tools jen preview) | ANO | implicit min 4 096 | **cs oficiálně v seznamu** |
| Gemini 3.5 Flash-Lite – Vertex `eu` | 2 | 0,33 / 0,033 / 2,75 | 6,59 s (reasoning) | ANO | | ANO | ANO | | cs ano |
| **gpt-oss-120b – OVHcloud** | 1, 2 | €0,08 / – / €0,40 | **0,74–0,81 s**, 206–250 t/s | ANO (FR) | zero retention, ISO/SOC2 | ANO (OpenAI-compat, kvalita strict neznámá) | ANO | **ne** | žádný cs benchmark; MMMLU bez cs |
| Qwen3.8-27B – OVH/IONOS | 4 | €0,40 / – / €2,70 | ~4 s | ANO | zero retention | ANO | ANO | ne | cs v 119 jazycích Qwen3; na BenCzechMark |
| Qwen3.5-397B-A17B – OVH/IONOS/Scaleway | 3 | €0,60 / – / €3,60 | 2,24 s | ANO | | ANO | ANO | ne | cs ano |
| Gemma 4 26B-A4B – Scaleway | 2 | €0,25 / – / €0,50 | 0,85 s (Scaleway) | ANO | | ANO | | ne | na BenCzechMark |

---

### 8. Doporučení pro pilot (1. 4. 2027)

#### Primární volba: Claude přes Amazon Bedrock, EU geo profil – potvrzeno jako nejlepší kandidát, s podmínkami

| Role | Primární | Nastavení | Záloha (jiný provider) |
|---|---|---|---|
| 1 Hlavní agent (chat, mail, SMS, telefon) | **Claude Haiku 5.5**, `eu.anthropic.claude-haiku-5-5`, zdroj eu-central-1 | telefon: `effort: low` + `thinking: disabled`, streaming, 1h cache na system prompt + tools; chat/mail: `effort: medium`, adaptive thinking | **GPT-6 Luna** na Azure DZ EU (swedencentral/germanywestcentral), `reasoning.effort: none` |
| 2 Klasifikace/extrakce (Hlídač, zametač, routing) | **Claude Haiku 5.5** (stejný model, strict tools) | `effort: low`, `thinking: disabled`, strict JSON schema, Batch kde nejde o latenci (−50 %) | Mistral Small 4 `api.eu.mistral.ai` nebo gpt-oss-120b @ OVH (−30–70 % ceny, bez cache) |
| 3 Složité případy | **Claude Sonnet 5.5** `eu.anthropic.claude-sonnet-5-5` | `effort: medium/high`, thinking `between_tools` pro agentní smyčky | GPT-6.1 Terra Azure DZ EU; (Opus 5.5 jen na výjimky – 2× cena Sonnetu) |
| 4 Vision (faktury, ceníky) | **Claude Haiku 5.5** (obrázek ≈ 1,3–1,5k tokenů, strict JSON pro položky) | fotky zmenšit na ≤ 1 568 px delší strana, PDF na Bedrock base64 | Qwen3.8-27B @ IONOS/OVH, nebo Mistral OCR 4.1 ($4/1 000 stran) |

**Odůvodnění:**

1. **EU rezidence s nejmenší právní složitostí**: Bedrock EU geo profil drží zpracování i uložení v EU-27 (ze zdroje Frankfurt), Anthropic nemá k datům přístup, platí jediný DPA (AWS). OpenAI přímo vyžaduje sales schválení + MAM/ZDR amendment; Azure DZ je self-serve, ale s formulářem na opt-out abuse monitoringu; Mistral má ZDR jen na žádost a v EU endpointu chybí Batch/Files.
2. **Jedna rodina pro 3 role** (Haiku/Sonnet se stejným API, cache, strict tools) snižuje počet promptů k údržbě; Haiku 5.5 má strict JSON schema s garantovanou validací, což Mistral nedokumentuje a open-weight hosty negarantují.
3. **Cena je u všech kandidátů zanedbatelná** vůči telefonii/STT (viz §10: 8–30 Kč/firmu/měsíc). Rozhodují kvalita češtiny a latence, ne cena.
4. **Rizika Claude**: (a) TTFT Haiku 5.5 bez thinkingu nepublikováno – **změřit z EU** (cíl < 1 s na Bedrock eu-central-1); (b) čeština bez veřejných čísel a v neformálním testu největší propad EN→CS – **vlastní eval před rozhodnutím**; (c) EU cena +10 % je z agregátorů, ověřit v AWS konzoli.
5. **Záloha GPT-6 Luna / Azure DZ EU** je nejsilnější alternativa: stejná cenová hladina, publikované TTFT 0,89 s, 1M kontext, EU Data Boundary. Nevýhoda: tool calling s reasoningem jen přes Responses API (jiný formát než Chat Completions), cache write se platí.
6. **Mistral Small 4** je atraktivní jako „evropský“ a open-weight fallback (lze přenést na vlastní Hetzner GPU při růstu), ale bez strict JSON a bez důkazu češtiny; Ministral/Small 3.1 češtinu explicitně nevyjmenovávají.
7. **Gemini** vypadá na papíře nejlépe pro češtinu (jediný provider, který ji oficiálně deklaruje, a nejmenší propad v CS testu), ale 3.8 Flash bude od 1. 1. 2027 **10–15× dražší** než Haiku/Luna a jeho non-reasoning TTFT není publikováno; Flash-Lite má TTFT 6,6 s s reasoningem. Doporučuji zařadit **Gemini 3.8 Flash do českého evalu** jako měřítko kvality a případně ho použít jen pro roli 3.

#### Co udělat před rozhodnutím (do 1/2027)

- Český eval set (200 vstupů) → Haiku 5.5, GPT-6 Luna, Mistral Small 4, Gemini 3.8 Flash, gpt-oss-120b.
- Latenční měření z EU (Hetzner/OVH VM ve Frankfurtu): TTFT p50/p95 pro Bedrock eu-central-1, Azure swedencentral, api.eu.mistral.ai, OVH.
- Ověřit v AWS konzoli cenu `eu.anthropic.claude-haiku-5-5` a potvrdit, že z eu-central-1 nejde routing mimo EU-27 (`GetInferenceProfile`).
- Zařadit Azure subscription s Data Zone EU jako hotovou zálohu (účet, kvóta Tier 1 = 100k TPM je pro pilot dostačující).

---

### 9. Provider-neutrální port

#### Společná podmnožina (co port musí umět, aby fungoval na Claude, OpenAI i OpenAI-kompatibilních hostech)

| Koncept | Claude Messages API | OpenAI Responses / Chat Completions | Mistral / OVH / IONOS (OpenAI-compat) | Gemini |
|---|---|---|---|---|
| Zprávy (system, user, assistant, tool result) | `system` top-level; `tool_result` bloky v user zprávě | `instructions`/system role; `tool` role | OpenAI tvar | `systemInstruction`; `functionResponse` |
| Definice nástrojů (name, description, JSON schema input) | `tools[].input_schema` | `tools[].function.parameters` | OpenAI tvar | `functionDeclarations` (subset OpenAPI) |
| Volání nástrojů ve výstupu | `tool_use` blok (id, name, input) | `function_call` item / `tool_calls[]` | `tool_calls[]` | `functionCall` |
| JSON výstup dle schématu | `output_config.format` json_schema | `text.format` json_schema | `response_format` json_schema | `responseSchema` |
| Streaming textu | SSE `content_block_delta.text_delta` | `response.output_text.delta` | `choices[].delta.content` | `candidates[].content.parts` |
| Streaming argumentů nástroje | `input_json_delta.partial_json` | `response.function_call_arguments.delta` | `delta.tool_calls[].function.arguments` | `step.delta` |
| Obrázek na vstupu | `image` blok base64 | `input_image` | `image_url` | `inlineData` |
| Usage | `usage.input_tokens/output_tokens/cache_*` | `usage.input_tokens_details.cached_tokens` | `usage` | `usageMetadata` |

Doporučený návrh v Laravelu:

- Interní **doménový model** `LlmRequest { system, messages[], tools[], outputSchema?, maxTokens, stream }` a `LlmResponse { text?, toolCalls[], usage, stopReason }`, převod přes adaptér per provider (AnthropicAdapter, OpenAiResponsesAdapter, OpenAiCompatAdapter pro Mistral/OVH/IONOS). Gemini adaptér až bude potřeba (odlišný tvar schémat).
- **JSON Schema psát v průniku omezení**: žádná rekurze, žádné `minimum/maximum/minLength/maxLength` (Claude odmítne, Gemini tiše odstraní), `additionalProperties: false` a všechny vlastnosti v `required` (OpenAI strict), max ~20 nástrojů (Claude strict limit 20, Gemini doporučuje ≤ 10–20). Validovat odpověď **vždy lokálně** (Mistral/open-weight strict negarantují) a mít opravnou smyčku.
- **Prompty**: žádný provider-specifický markup; system prompt jako čistý text; rozdíly v chování (Claude verbose, Luna stručné) řešit evalem, ne větvením promptů.
- **Streaming** přes jednotné událostní rozhraní (`textDelta`, `toolCallStart`, `toolCallArgsDelta`, `toolCallEnd`, `done`), protože telefonní pipeline potřebuje první větu co nejdřív.

#### Provider-specifické (držet za feature-flagem adaptéru)

- **Prompt caching**: Claude explicitní `cache_control` breakpointy (min 512 tok, 5 min/1 h, write 1,25×/2×); OpenAI automatické s `prompt_cache_key` a placeným write 1,25×; Mistral automatické bez poplatku; Gemini implicitní min 4 096; open-weight hosty bez slevy. Adaptér rozhoduje, kam dát breakpoint; doména jen označí „stabilní prefix“.
- **Thinking/effort**: Claude `output_config.effort` + `thinking.type` (disabled / between_tools / adaptive; Sonnet 5.5 nelze vypnout); OpenAI `reasoning.effort: none|low|…` (Chat Completions od 5.4 nepodporuje tools s reasoningem); Mistral hybrid reasoning přes system prompt; Gemini `thinkingBudget`. Pro telefon mapovat na „žádné uvažování“ u všech.
- **Strict mode**: Claude `strict: true` na nástroji + `output_config.format`; OpenAI `strict: true` + `additionalProperties:false`; Mistral/open-weight – jen lokální validace.
- **Region/endpoint**: Claude = inference profil ID (`eu.anthropic.*`) a AWS region v URL; OpenAI = `eu.api.openai.com` / Azure resource region; Mistral = `server="eu"`; Vertex = `aiplatform.eu.rep.googleapis.com`. Nikdy neposílat `inference_geo` na Bedrock (nepodporováno).
- **Nepřenositelné**: Claude mid-conversation effort (beta), server-side tools, Files API, Batch API (na Bedrock mantle není); OpenAI Responses stateful `store`/`previous_response_id` (v EU stejně zakázáno); Gemini thought signatures.

---

### 10. Odhad nákladů na jednu řemeslnickou firmu za měsíc

#### Předpoklady (ze zadání + doplněné)

| Zátěž | Počet tahů | Vstup necachovaný / tah | Cache read / tah | Výstup / tah |
|---|---|---|---|---|
| Zprávy zákazníků (výloha/mail/SMS): 30 × 3 tahy | 90 | 500 | 2 500 | 300 |
| Hovory: 20 × 15 tahů (4–6k vstup s cache) | 300 | 1 000 | 4 000 | 150 |
| Hlasové diktáty řemeslníka: 100 | 100 | 1 000 | 3 000 | 300 |
| Hlídač/zametač: 30/den × 30 | 900 | 500 | 1 500 | 200 |
| Fotky: 10 (≈ 1 500 tok obrázek + 600 prompt) | 10 | 2 100 | 0 | 400 |
| **Součet** | 1 400 | **0,92M** | **3,08M** | **0,29M** |

- Cache write: odhad **0,5M tokenů/měsíc** (system prompt + nástroje ≈ 2–4k tokenů, obnovované každých 5 min v provozní době).
- Eskalace na silnější model: **5 % tahů** (70 tahů; 1 000 necache + 4 000 cache vstup, 500 výstup).
- STT/TTS/telefonie **nejsou** zahrnuty (jiná rešerše). Neuvažuji DPH.
- Kurz 23,5 Kč/USD, 24,4 Kč/EUR.

#### Výpočet (USD → Kč)

**A) Claude Haiku 5.5 + Sonnet 5.5, Bedrock EU (list +10 %)**

| Položka | Tokeny | Cena/1M | USD |
|---|---|---|---|
| Haiku vstup necache | 0,92M | 0,11 | 0,101 |
| Haiku cache read | 3,08M | 0,011 | 0,034 |
| Haiku cache write (5 min) | 0,5M | 0,1375 | 0,069 |
| Haiku výstup | 0,29M | 0,55 | 0,157 |
| **Haiku mezisoučet** | | | **0,36** |
| Sonnet vstup necache | 0,07M | 2,20 | 0,154 |
| Sonnet cache read | 0,28M | 0,11 | 0,031 |
| Sonnet výstup | 0,035M | 11,00 | 0,385 |
| **Sonnet mezisoučet** | | | **0,57** |
| **Celkem** | | | **0,93 USD ≈ 22 Kč** |

**B) GPT-6 Luna + GPT-6.1 Terra, Azure Data Zone EU (+20 % / +10 %, neověřeno)**

| Položka | Tokeny | Cena/1M | USD |
|---|---|---|---|
| Luna vstup necache | 0,92M | 0,12 | 0,110 |
| Luna cache read | 3,08M | 0,012 | 0,037 |
| Luna cache write (1,25×) | 0,5M | 0,15 | 0,075 |
| Luna výstup | 0,29M | 0,60 | 0,172 |
| **Luna mezisoučet** | | | **0,39** |
| Terra vstup necache | 0,07M | 1,10 | 0,077 |
| Terra cache read | 0,28M | 0,055 | 0,015 |
| Terra výstup | 0,035M | 5,50 | 0,193 |
| **Terra mezisoučet** | | | **0,29** |
| **Celkem** | | | **0,68 USD ≈ 16 Kč** |

**C) Mistral Small 4 + Large 4, api.eu.mistral.ai (1,1×)**

| Položka | Tokeny | Cena/1M | USD |
|---|---|---|---|
| Small vstup necache | 0,92M | 0,165 | 0,152 |
| Small cache read | 3,08M | 0,0165 | 0,051 |
| Small cache write | – | 0 | 0 |
| Small výstup | 0,29M | 0,66 | 0,189 |
| **Small mezisoučet** | | | **0,39** |
| Large vstup necache | 0,07M | 0,77 | 0,054 |
| Large cache read | 0,28M | 0,077 | 0,022 |
| Large výstup | 0,035M | 2,31 | 0,081 |
| **Large mezisoučet** | | | **0,16** |
| **Celkem** | | | **0,55 USD ≈ 13 Kč** |

**D) Pro srovnání – gpt-oss-120b @ OVHcloud + Qwen3.5-397B (bez cache slevy)**: vstup 4,0M × €0,08 + výstup 0,29M × €0,40 = €0,43; eskalace 0,35M × €0,60 + 0,035M × €3,60 = €0,34; **celkem €0,77 ≈ 19 Kč**.

**E) Pro srovnání – Gemini 3.8 Flash @ Vertex `eu` v cenách od 1. 1. 2027 (1,65 / 0,165 / 8,25)**: 0,92 × 1,65 + 3,08 × 0,165 + 0,29 × 8,25 = **4,4 USD ≈ 103 Kč** jen za hlavní model; Flash-Lite 3.5 (0,33 / 0,033 / 2,75) ≈ 1,2 USD ≈ 28 Kč.

#### Shrnutí nákladů

| Varianta | Kč / firma / měsíc | Pozn. |
|---|---|---|
| A Claude Haiku 5.5 + Sonnet 5.5 (Bedrock EU) | **≈ 22 Kč** | 60 % jde na 5 % eskalovaných tahů na Sonnet |
| B GPT-6 Luna + 6.1 Terra (Azure DZ EU) | **≈ 16 Kč** | DZ přirážka neověřena |
| C Mistral Small 4 + Large 4 (EU) | **≈ 13 Kč** | bez strict JSON |
| D gpt-oss-120b + Qwen3.5 (OVH) | ≈ 19 Kč | bez cache, bez důkazu češtiny |
| E Gemini 3.8 Flash (Vertex eu, 2027) | ≈ 100+ Kč | po zdražení |

Citlivost: při 3× větším provozu (delší kontexty, retry, tool smyčky) jsou A–D stále **< 70 Kč/firma/měsíc**. Pro 100 firem v pilotu tedy řádově **1 500–2 500 Kč/měsíc** za LLM. Náklad LLM je proti telefonii a STT/TTS nepodstatný; rozhodovat podle kvality češtiny a TTFT.

---

### 11. Zdroje (ověřeno 2026-11-01, pokud není uvedeno jinak)

Anthropic
- [A-PRICE] https://platform.claude.com/docs/en/about-claude/pricing
- [A-MOD] https://platform.claude.com/docs/en/about-claude/models/overview
- [A-H55] https://platform.claude.com/docs/en/models/haiku-5-5/overview
- [A-ANN] https://www.anthropic.com/claude-haiku-5-5
- [A-DR] https://platform.claude.com/docs/en/manage-claude/data-residency
- [A-CACHE] https://platform.claude.com/docs/en/build-with-claude/prompt-caching
- [A-SO] https://platform.claude.com/docs/en/build-with-claude/structured-outputs
- [A-STREAM] https://platform.claude.com/docs/en/build-with-claude/streaming
- [A-EFF] https://platform.claude.com/docs/en/build-with-claude/effort
- [A-RL] https://platform.claude.com/docs/en/api/rate-limits
- [A-VIS] https://platform.claude.com/docs/en/build-with-claude/vision
- [A-ML] https://platform.claude.com/docs/en/build-with-claude/multilingual-support
- [A-OAI] https://platform.claude.com/docs/en/cli-sdks-libraries/libraries/openai-sdk
- [A-BED] https://platform.claude.com/docs/en/build-with-claude/claude-in-amazon-bedrock
- [A-GCP] https://platform.claude.com/docs/en/build-with-claude/claude-models-on-google-cloud/google-managed
- [A-FND] https://platform.claude.com/docs/en/build-with-claude/claude-in-microsoft-foundry
- [A-DPA] https://www.anthropic.com/legal/data-processing-addendum
- [A-RET] https://privacy.claude.com/en/articles/7996866-how-long-do-you-store-personal-data
- [A-ZDR] https://privacy.claude.com/en/articles/8956058-i-have-a-zero-data-retention-agreement-with-anthropic-what-data-is-retained
- Subprocesoři https://trust.anthropic.com/subprocessors – stránka JS, obsah neověřen

Amazon Bedrock
- [B-H55] https://docs.aws.amazon.com/bedrock/latest/userguide/model-card-anthropic-claude-haiku-5-5.md
- [B-CRI] https://docs.aws.amazon.com/bedrock/latest/userguide/cross-region-inference.html a .../inference-profiles-support.html
- [B-DP] https://docs.aws.amazon.com/bedrock/latest/userguide/data-protection.html
- [B-ABUSE] https://docs.aws.amazon.com/bedrock/latest/userguide/abuse-detection.html
- Ceník https://aws.amazon.com/bedrock/pricing/ – Anthropic tabulky JS, nevyčteno; EU $0,11/$0,55 z agregátorů (pi.dev, getmaxim.ai, requesty.ai) – neověřeno

OpenAI / Azure
- [O-PRICE] https://developers.openai.com/api/docs/pricing
- [O-DATA] https://developers.openai.com/api/docs/guides/your-data
- [O-CACHE] https://developers.openai.com/api/docs/guides/prompt-caching
- [O-SO] https://developers.openai.com/api/docs/guides/structured-outputs
- [O-FC] https://developers.openai.com/api/docs/guides/function-calling
- [O-RESP] https://developers.openai.com/api/docs/guides/responses-vs-chat-completions
- [O-RL] https://developers.openai.com/api/docs/guides/rate-limits
- OpenAI DPA https://openai.com/policies/data-processing-addendum/ – 403, neověřeno; https://trust.openai.com
- [AZ-DEP] https://learn.microsoft.com/en-us/azure/ai-foundry/foundry-models/concepts/deployment-types
- [AZ-REG] https://learn.microsoft.com/en-us/azure/foundry/foundry-models/concepts/models-sold-directly-by-azure-region-availability
- [AZ-ABUSE] https://learn.microsoft.com/en-us/azure/ai-foundry/openai/concepts/abuse-monitoring
- [AZ-QUOTA] https://learn.microsoft.com/en-us/azure/ai-foundry/openai/quotas-limits
- Azure ceny: https://azure.microsoft.com/en-us/pricing/details/azure-openai/ (JS); azurespeed.com – neověřeno

Google
- [G-PRICE] https://ai.google.dev/gemini-api/docs/pricing (last updated 2026-10-30)
- [G-REGPRICE] https://cloud.google.com/gemini-enterprise-agent-platform/generative-ai/pricing (JS, +10 % ze snippetu)
- [G-LOC] https://docs.cloud.google.com/vertex-ai/generative-ai/docs/learn/locations
- [G-DR] https://docs.cloud.google.com/vertex-ai/generative-ai/docs/learn/data-residency
- [G-TERMS] https://ai.google.dev/gemini-api/terms
- [G-GOV] https://docs.cloud.google.com/vertex-ai/generative-ai/docs/data-governance
- [G-DPA] https://cloud.google.com/terms/data-processing-addendum
- [G-FC] https://ai.google.dev/gemini-api/docs/function-calling
- [G-SO] https://ai.google.dev/gemini-api/docs/structured-output
- [G-RL] https://ai.google.dev/gemini-api/docs/rate-limits
- [G-LANG] https://docs.cloud.google.com/vertex-ai/generative-ai/docs/learn/models

Mistral
- [M-PRICE] https://docs.mistral.ai/inference/pricing ; https://mistral.ai/pricing
- [M-MOD] https://docs.mistral.ai/getting-started/models/models_overview/ ; https://mistral.ai/news/mistral-small-4 ; https://mistral.ai/news/mistral-large-4
- [M-REG] https://docs.mistral.ai/studio-api/regional-inference
- [M-ZDR] https://docs.mistral.ai/admin/monitor-comply/zero-data-retention
- [M-DPA] https://legal.mistral.ai/terms/data-processing-addendum
- [M-CACHE] https://docs.mistral.ai/studio-api/conversations/advanced/prompt-caching
- [M-FC] https://docs.mistral.ai/capabilities/function_calling/
- [M-SO] https://docs.mistral.ai/studio-api/conversations/structured-output/custom
- [M-LANG] https://huggingface.co/mistralai/Mistral-Small-3.1-24B-Instruct-2503

EU open-weight hosting
- OVHcloud https://www.ovhcloud.com/en/public-cloud/ai-endpoints/ ; katalog https://www.ovhcloud.com/en-gb/public-cloud/ai-endpoints/catalog/
- Scaleway https://github.com/scaleway/docs-content/blob/main/pages/generative-apis/reference-content/supported-models.mdx ; .../data-privacy.mdx ; .../rate-limits.mdx ; ceník scaleway.com 403 – ceny z mirroru getmaxim.ai (neověřeno)
- IONOS https://docs.ionos.com/cloud/ai/ai-model-hub/governance-and-compliance/data-handling ; https://docs.ionos.com/cloud/ai/ai-model-hub/models ; ceník https://docs.ionos.com/cloud/support/general-information/price-list/ionos-cloud-eur-en
- STACKIT https://stackit.com/en/products/data-ai/stackit-ai-model-serving
- Nebius https://docs.tokenfactory.nebius.com/legal/legal-quick-guide ; ceny benchlm.ai (neověřeno)
- Hetzner https://www.hetzner.com/dedicated-rootserver/matrix-gpu/
- Together https://support.together.ai/articles/8079447813-eu-data-centers-and-dedicated-model-deployment ; Fireworks https://docs.fireworks.ai/deployments/regions
- T-Systems https://docs.llmhub.t-systems.net/plans/
- [AA-ALEPH] https://aleph-alpha.com/ ; https://huggingface.co/Aleph-Alpha
- [DEEPL] https://developers.deepl.com/docs/getting-started/regional-endpoints

Čeština / benchmarky
- [CZ-BCM] https://huggingface.co/spaces/CZLC/BenCzechMark ; https://arxiv.org/abs/2412.17933 ; https://huggingface.co/datasets/CZLC/LLM_benchmark_data/raw/main/submission_id_to_model_title.json
- Czech-Bench https://huggingface.co/spaces/CIIRC-NLP/czechbench_leaderboard
- MiniCzechBenchmark https://neurips.cc/virtual/2025/122449
- [CZ-MMMLU] https://huggingface.co/datasets/openai/MMMLU
- [CZ-HAL] https://svana.name/2026/02/do-llms-hallucinate-more-in-czech-than-in-english/ (neformální, nerecenzováno)
- [CZ-QWEN] https://qwenlm.github.io/blog/qwen3/ ; [CZ-L4] https://huggingface.co/meta-llama/Llama-4-Maverick-17B-128E-Instruct ; Gemma 3 https://ai.google.dev/gemma/docs/core/model_card_3

Latence (Artificial Analysis, měřeno z USA)
- [AA-LB] https://artificialanalysis.ai/leaderboards/models
- [AA-H55] https://artificialanalysis.ai/models/claude-haiku-5-5 ; Haiku 4.5 https://artificialanalysis.ai/models/claude-4-5-haiku
- [AA-LUNA] https://artificialanalysis.ai/models/gpt-6-luna-non-reasoning
- [AA-G38] https://artificialanalysis.ai/models/gemini-3-8-flash ; [AA-G35L] https://artificialanalysis.ai/models/gemini-3-5-flash-lite
- [AA-MIS] https://artificialanalysis.ai/providers/mistral
- [AA-OSS] https://artificialanalysis.ai/models/gpt-oss-120b ; https://artificialanalysis.ai/providers/scaleway

Kurz
- ČNB 30. 10. 2026: https://www.cnb.cz/cs/financni-trhy/devizovy-trh/kurzy-devizoveho-trhu/kurzy-devizoveho-trhu/

---

## Část 3: přepis češtiny, hlasové platformy, TTS, embeddings

Datum rešerše: 1. 11. 2026. Všechny údaje jsou z primárních zdrojů ověřených k tomuto dni (seznam na konci), pokud není uvedeno „(neověřeno)“ – to znamená, že primární stránka nešla načíst (ceníky Google a Azure se renderují jen JavaScriptem) a číslo pochází z třetí strany nebo z vyhledávacího snippetu.

Tři potřeby:
1. **Diktát řemeslníka** – streamovaný přepis češtiny přes WebSocket z Node gateway, hluk, čísla, jednotky, jména, položky ceníku.
2. **Telefonní hovory** – AI recepční česky, STT + TTS, vlastní LLM endpoint, nízká latence.
3. **Embeddings** – paměť/hledání v češtině, případně vůbec ne.

GDPR: data mají zůstat v EU (nebo alespoň DPA + SCC).

---

### Shrnutí doporučení (TL;DR)

(Překonáno v řádku Telefon rozhodnutím K3 z 2. 11. 2026 a rešerší `docs/fable/system-nad-agentem-telefon.md`: pro pilot služba `voice` v Node nad Telnyx Call Control a Media Streaming bez barge-inu, LiveKit jen jako záloha; turn detector LiveKitu češtinu neumí.)

| Oblast | Primární | Záloha | Proč |
|---|---|---|---|
| Diktát (streaming STT) | **Deepgram Nova-3** přes `api.eu.deepgram.com` | **Soniox stt-rt-v5** přes `stt-rt.eu.soniox.com` | Oba mají češtinu v realtime, EU endpoint bez Enterprise smlouvy, keyterm/context biasing, WebSocket. Deepgram má zdokumentovaný keyterm prompting i pro multilingual Nova-3 a EU GA bez příplatku; Soniox je ~4× levnější a má nejlepší nezávislé realtime výsledky (jen angličtina). **ElevenLabs Scribe v2 Realtime** je vážný kandidát na přesnost (jediný vendor s publikovanou českou WER), ale EU rezidence je jen Enterprise. |
| Telefon (platforma) | **LiveKit Agents** (open-source) + **Telnyx SIP trunk** s českým číslem | **ElevenLabs Agents** (custom LLM = OpenAI-kompatibilní SSE, SIP trunk) | LiveKit: vlastní orchestrace, EU Frankfurt projekt + `eu-central` agenti + `*.eu.sip.livekit.cloud`, nebo self-host. Vapi má EU region jen v Premier balíčku; Retell má vlastní WebSocket protokol (ne OpenAI); Bland custom LLM jen enterprise. |
| TTS česky | **Azure Neural `cs-CZ-VlastaNeural` / `AntoninNeural`** (region `westeurope` / `germanywestcentral`, data zůstávají v regionu) | **Google Chirp 3 HD cs-CZ** (30 hlasů) nebo **ElevenLabs Flash v2.5 / v4 Turbo** (cs, ~100 ms, EU jen Enterprise) | Azure je jediný s explicitní větou „stores and processes speech data in the region where you create your resource“. |
| Embeddings | **Bez embeddings** pro pilot (Postgres FTS + `pg_trgm` + `unaccent`) | Pokud bude potřeba: `text-embedding-3-small` přes `eu.api.openai.com` (EU processing ověřeno, vyžaduje ZDR/MAM schválení) nebo self-host **BGE-M3** / **Qwen3-Embedding-0.6B** | Malá firma má stovky až tisíce záznamů; FTS + trigram pokryje jména zákazníků, adresy a položky ceníku s nulovou vendor závislostí. |

Odhad ceny (bez LLM):
- **Diktát:** 0,002 USD/min (Soniox) až 0,0092 USD/min (Deepgram Nova-3 multilingual) → **~0,05–0,22 Kč/min**.
- (Překonáno K3 / `system-nad-agentem-telefon.md`.) **Telefon (STT + TTS + orchestrace + telefonie):** ~0,03–0,045 USD/min na LiveKit + Telnyx + Deepgram/Soniox + Azure TTS → **~0,7–1,1 Kč/min**; hostované platformy (ElevenLabs Agents, Vapi, Twilio ConversationRelay) 0,08–0,12 USD/min → **~1,9–2,9 Kč/min**. (Přepočet 1 USD ≈ 24 Kč, orientačně.)

---

### A. STT pro češtinu

#### A.1 Souhrnná tabulka

Legenda: RT = realtime/streaming, B = batch/pre-recorded. Ceny jsou pay-as-you-go list price.

| Vendor / model | Čeština RT | Čeština B | Latence (publikovaná) | Cena | EU rezidence | DPA | Diarizace | Čísla / normalizace | Custom vocab / keyterms | WebSocket |
|---|---|---|---|---|---|---|---|---|---|---|
| **ElevenLabs Scribe v2 Realtime / Scribe v2** | ano (`ces`, „Excellent ≤5 % WER“) | ano | ~150 ms (†medián bez sítě) | RT 0,39 USD/h, B 0,22 USD/h | Jen **Enterprise**: `wss://api.eu.residency.elevenlabs.io`; storage v EU, processing v EU jen s Zero Retention Mode + API | DPA (Enterprise) | B: až 32 mluvčích; RT: neuvedeno | neuvedeno pro cs | ano: RT: max 50 keyterms × 20 znaků; B: 1000 × 50; příplatek | ano: `/v1/speech-to-text/realtime`, `partial_transcript` / `committed_transcript`, `commit_strategy` manual/vad/turn_prediction, `pcm_8000`–`48000`, `ulaw_8000` |
| **Deepgram Nova-3** | ano (`cs`, `cs-CZ`; multilingual i monolingual) | ano | neuvedeno (Pipecat benchmark EN: TTFS medián 247 ms) | RT mono 0,0077 USD/min, multi 0,0092; B mono 0,0043, multi 0,0052 | ano: `api.eu.deepgram.com` GA od 12/2025, bez příplatku a bez aktivace; „fully processed inside EU infrastructure“; Whisper v EU není; pro plnou garanci i `mip_opt_out=true` | ano (Trust/your-data) | ano: B i RT (`diarize_model=latest`), jazyky neuvedeny | `smart_format` „all available languages“, numerals „select languages“ (seznam neuveden) | ano: **Keyterm prompting** pro Nova-3 mono i multilingual, limit 500 tokenů, mid-stream `Configure` | ano: `/v1/listen` |
| **Deepgram Flux** | ne (en + 10 jazyků, bez cs) | – | – | 0,0078 USD/min | ano | ano | – | – | ano | ano |
| **Soniox stt-rt-v5 / stt-async-v5** | ano („All languages are available in both“ RT i async; 60+ jazyků) | ano | neuvedeno; Pipecat EN benchmark: TTFS 260 ms, WER 1,34 % (nejnižší s výjimkou Azure) | RT ~0,12 USD/h (2 USD/1M audio tokenů + 4 USD/1M textových), async ~0,10 USD/h | ano: `api.eu.soniox.com`, `stt-rt.eu.soniox.com`, per-project region, „audio and transcript content stays in the selected region“; **aktivace přes support@soniox.com** | Policies (neověřeno detail) | ano: RT i async | neuvedeno | ano: „context“ (jména, domain terms, custom vocabulary) | ano |
| **Azure AI Speech** | ano: cs-CZ realtime, fast transcription, LLM Speech | ano: batch | neuvedeno; Pipecat EN benchmark: TTFS 1016 ms (nejpomalejší), WER 1,21 % (nejlepší) | ~1 USD/h realtime, ~0,18 USD/h batch, 5 h/měs zdarma (F0) **(neověřeno – ceník se nerenderuje)** | ano: regiony `westeurope`, `northeurope`, `germanywestcentral`, `swedencentral`, `francecentral`… ; „Azure Speech stores and processes speech data in the region where you create your resource“ (výjimka Voice Live) | Microsoft DPA | ano (jazyky pro cs neověřeny) | neuvedeno | ano: Phrase list (runtime, váha 0–2, doporučeno ≤200 frází) + Custom speech (cs-CZ: labeled audio, plain text, structured text, pronunciation) | Speech SDK (vlastní protokol) / REST; WebSocket přímo není dokumentován pro Node bez SDK |
| **Google Cloud STT v2 Chirp 3** | ano: cs-CZ v `eu` multi-regionu (StreamingRecognize podported) | ano | neuvedeno; endpointing `SUPERSHORT`; Pipecat EN: `gemini-3.5-transcribe-live` 458 ms | ~0,016 USD/min **(neověřeno)** | ano: Chirp 3 cs-CZ jen v `eu` (a `us`); Chirp 2 `europe-west4` | Google Cloud DPA | GA pouze BatchRecognize, 14 jazyků (cs není uvedeno) | neuvedeno | ano: Model adaptation, až 1000 frází | gRPC streaming (ne WebSocket) |
| **OpenAI gpt-live-transcribe / gpt-transcribe** | ano: pravděpodobně (`languages` přijímá ISO 639-1; cs výslovně neuvedeno) | ano | `delay` minimal–xhigh; Pipecat EN: `gpt-realtime-whisper` 740 ms | gpt-live-transcribe 0,017 USD/min; gpt-transcribe 0,0045; gpt-4o-transcribe 0,006 (deprecated, vypnutí 26. 2. 2027), whisper-1 0,006 | ano: EU **processing** přes `eu.api.openai.com` pro Audio i Realtime; vyžaduje ZDR nebo Modified Abuse Monitoring + schválení sales; modely po 5. 3. 2026 mají +10 % | ano | jen `gpt-4o-transcribe-diarize` (deprecated); ne v realtime | neuvedeno | ano: `prompt` + `keywords` (hints) | ano: `wss://api.openai.com/v1/realtime?intent=transcription`; **bez server VAD** u gpt-live-transcribe (nutný klientský VAD + `input_audio_buffer.commit`); bez timestamps, bez confidence |
| **Speechmatics** | ano: `cs` (RT i batch; „access depends on contract“) | ano | neuvedeno | Standard 0,45 USD/h, Enhanced RT 0,80 USD/h, 100 USD kredit | ano: `eu.rt.speechmatics.com` (EU1), batch `eu1.asr.api.speechmatics.com`; volba EU/US/AUS i na self-serve | ano | ano (jazyky pro cs neověřeny) | neuvedeno | ano: Custom dictionary (≤1000 doporučeno, `sounds_like`), RT podporováno | ano |
| **AssemblyAI** | ne: cs není v Universal-3.6 Pro Realtime (32 jaz.) ani Universal-Streaming Multilingual (6 jaz.) | ano: jen Universal-2 („Good 10–25 % WER“) | – | U-2 0,15 USD/h; streaming 0,15–0,45 USD/h | ano: `api.eu.assemblyai.com`, `streaming.eu.assemblyai.com` (AWS eu-west-1 Dublin) | ano | ano | – | keyterms (streaming, 100 termů) | ano |
| **Gladia Solaria** | ano (marketingová stránka: „transcribes Czech both in real time and async“) | ano | „<300 ms“ (marketing) | RT 0,68 €/h; async Solaria-3 0,16 €/h | **neuvedeno** (jen „GDPR compliant“, custom hosting Enterprise); firma FR | ano | neuvedeno pro cs | neuvedeno | neuvedeno pro cs | ano |
| **Mistral Voxtral Transcribe 3 / Realtime 3** | nejasné: Realtime 3 „45 languages and dialects“, seznam nepublikován; Transcribe 2 měl 13 jazyků **bez cs** | nejasné: (50 jazyků, seznam nepublikován) | streaming delay 80–2400 ms (konfigurovatelné); Transcribe 2: „sub-200ms“ | Transcribe 2: 0,003 USD/min, Realtime 2: 0,006 USD/min; v3 ceny neuvedeny | Mistral je EU firma (FR); region endpointu nedokumentován | ano | ano: Mini Transcribe 3 | neuvedeno | ano: custom vocabulary (65 536 tokenů kontext) | ano (`mistralai[realtime]`) |
| **Amazon Transcribe** | ano: cs-CZ batch i streaming | ano | neuvedeno | streaming 0,01 USD/min, batch 0,006 (us-east-1; EU regiony dražší) | ano: streaming endpointy `eu-central-1`, `eu-west-1`, `eu-west-2`, `eu-central-2` | AWS DPA | ano | ne: „Transcribing numbers“: **no** pro cs-CZ | custom vocabulary batch i streaming ano; custom language models ne | ano (HTTP/2 + WebSocket) |
| **Self-host: Whisper large-v3 / turbo (faster-whisper)** | částečně: není nativně streaming (chunking) | ano | závisí na HW | jen GPU | ano: vlastní | – | ne (externí pyannote) | ne | `initial_prompt` | vlastní |
| **Self-host: NVIDIA Parakeet-TDT-0.6B-v3** | částečně: chunked streaming (NeMo skript, chunk 2 s) | ano | RTFx 3332 (HW neuvedeno) | GPU | ano: vlastní | – | ne | ne | ne | vlastní |
| **Self-host: Vosk** | ano: true streaming | ano | CPU | zdarma | ano | – | ne | ne | grammar | vlastní |

#### A.2 Nezávislé a vendor benchmarky pro češtinu

- **Open ASR Leaderboard (HF)**: multilingual track pokrývá jen de, fr, it, es, pt – **čeština není** (arXiv 2510.06961).
- **Pipecat STT Benchmark (08/2026, open-source, 1000 reálných vzorků, realtime)** – **pouze angličtina**, ale je jediný nezávislý realtime benchmark včetně latence: Azure 1,21 % / 1016 ms; Soniox stt-rt-v5 1,34 % / 260 ms; AssemblyAI u-3-5-pro 1,44 % / 282 ms; Deepgram nova-3 1,71 % / 247 ms; ElevenLabs scribe_v2_realtime 3,16 % / 281 ms; OpenAI gpt-realtime-whisper 2,92 % / 740 ms. Pozor: Soniox na svých „vs ElevenLabs/Czech“ stránkách tato anglická čísla prezentuje vedle češtiny – **nejsou to české WER**.
- **ElevenLabs (vendor)**: Scribe na češtině 3,1 % WER FLEURS a 5,5 % Common Voice (hlavička), v tabulce „Scribe v1 3,5 %, Gemini Flash 2 5,5 %, Whisper Large v3 14,4 %, Deepgram Nova 2 20,5 %“ – bez data a metodiky, čísla se na stránce rozcházejí.
- **Soniox (vendor, studie 2025, YouTube audio, 60 jazyků)**: čeština Soniox 9,7 % vs Deepgram 22,1 % (snippet, neověřeno na primární stránce).
- **AssemblyAI (vendor)**: Universal-2 cs v tieru „Good (>10 % až ≤25 % WER)“.
- **NVIDIA Parakeet-TDT-0.6B-v3 (model card)**: FLEURS cs **11,01 % WER** (průměr 25 jazyků 11,97 %), CC-BY-4.0.
- **Whisper large-v3 zero-shot cs**: ~12,1 % FLEURS, ~11,7 % Common Voice (třetí strany, Friendli/BuzzASR model cards; normalizace se liší) – neověřeno z OpenAI.
- **Vosk small cs (Rhasspy)**: 21,29 % WER na CV test, 44 MB, MIT.

Závěr: pro češtinu neexistuje nezávislý realtime benchmark. Vendor čísla (ElevenLabs 3–5 %, Soniox ~10 %) vs. open-weight (Parakeet/Whisper 11–12 %) ukazují velký rozdíl. **Pilot musí mít vlastní testovací sadu** (30–60 min reálného diktátu na stavbě: čísla, jednotky m², bm, ks, Kč, jména, položky ceníku) a měřit WER + číselnou přesnost + latenci u Deepgram, Soniox, ElevenLabs a Azure.

#### A.3 Poznámky k jednotlivým vendorům

**ElevenLabs Scribe v2 Realtime** – nejbohatší streaming API pro náš případ: `partial_transcript` pro živé zobrazení, `committed_transcript` finální, `commit_strategy=vad|manual|turn_prediction`, VAD parametry, `keyterms`, `include_timestamps`, `entity_detection`, `filter_background_audio` (hodí se pro hluk stavby), `previous_text` v prvním chunku. Single-use token pro klienta (15 min). Nevýhoda: EU rezidence Enterprise-only s odděleným účtem a API klíčem; i tam „processing may nevertheless occur outside of the selected location“, pokud se nepoužije Zero Retention Mode + API.

**Deepgram Nova-3** – čeština v obou seznamech (multilingual `cs`, monolingual `cs`/`cs-CZ`). Keyterm prompting výslovně pro multilingual i monolingual Nova-3, i mid-stream. EU endpoint bez příplatku a bez Enterprise. Numerals v `smart_format` jen pro „select languages“ – pro češtinu nutno otestovat (riziko: „dvacet pět metrů“ zůstane slovy; řešit v LLM vrstvě). Self-hosted kontejnery jen Enterprise.

**Soniox** – nejlevnější (0,12 USD/h), EU region per projekt (support ticket), context pro jména/termíny, semantic endpointing, real-time překlad. Model v5 aktivní, v4 alias končí 30. 6. 2026. Chybí jakákoli česká čísla.

**Azure** – čeština nejkompletnější (realtime, fast, batch, custom speech s vlastními daty, phrase list s váhou). Jediný vendor s explicitní in-region garancí pro STT i TTS. Nejpomalejší finalizace v Pipecat benchmarku (1 s), což pro diktát vadí méně než pro telefon. Z Node se používá Speech SDK (JS), ne čistý WebSocket.

**Google Chirp 3** – cs-CZ jen v `eu` multi-regionu (dobré pro GDPR), StreamingRecognize, adaptation do 1000 frází, ale diarizace pro cs chybí a transport je gRPC.

**OpenAI** – EU processing Audio i Realtime přes `eu.api.openai.com` je zdokumentováno, ale vyžaduje smluvní ZDR/MAM a schválení; `gpt-live-transcribe` nemá server VAD, timestamps ani confidence. Celá řada `gpt-4o-*-transcribe` a `whisper-1` je deprecated (26. 2. 2027).

**Mistral Voxtral** – Transcribe 2 (02/2026) čeština nepodporuje (13 jazyků). Voxtral 3 (realtime 45 jazyků, batch 50) seznam na stránce nepublikuje → **čeština neověřena**; do pilotu jen jako experiment. Voxtral Realtime (v2) má open weights Apache 2.0 – ale bez češtiny.

**Amazon Transcribe** – cs-CZ streaming ano, EU regiony ano, ale číselná normalizace pro cs **ne** a custom language models ne.

**Self-host** – Parakeet v3 (cs FLEURS 11 %) je nejlepší otevřený kandidát, ale streaming jen chunked (2 s chunk + 2 s right context ≈ 4 s latence). Whisper není streaming. Vosk cs je malý model s 21 % WER. Pro diktát v hluku s čísly doporučuji self-host jen jako offline fallback / batch re-transkripci, ne jako primární.

---

### B. Hlasové platformy pro telefonního agenta

| Platforma | Custom LLM | Čeština STT/TTS | Cena (platforma) | EU hosting | SIP / vlastní číslo | Latence (publikováno) |
|---|---|---|---|---|---|---|
| **LiveKit Agents** (OSS, Apache) + **LiveKit Cloud** | ano: `openai.LLM` plugin + jakýkoli OpenAI-kompatibilní endpoint (Ollama, OpenRouter, Azure OpenAI, Telnyx…); nebo vlastní LLM node v kódu | závisí na pluginu: Deepgram/Soniox/Azure/Speechmatics (cs) + Azure/Google/ElevenLabs/Cartesia TTS (cs) | Cloud: agent session 0,01 USD/min po kvótě (Build 1000 min zdarma; Ship 50 USD/měs; Scale 500 USD/měs); third-party SIP 0,003–0,004 USD/min; WebRTC 0,0004–0,0005/min | ano: projekt „European Union (Frankfurt)“ (při založení, nelze změnit), agent region `eu-central`, inference omezena na EU modely, SIP `*.eu.sip.livekit.cloud`, RTC region pinning `eu` (jen Scale+); self-host plně pod kontrolou | ano: SIP trunk (Telnyx, Twilio…), outbound `destination_country` fr/de | kalkulačka: ~0,048 USD/min celkem (telefonie 0,01 + session 0,01 + LLM 0,0014 + STT 0,0075 + TTS 0,009 + observability 0,01) |
| **Pipecat** (OSS) + **Pipecat Cloud (Daily)** | ano (OpenAI-kompatibilní LLM service, vlastní processor) | závisí na službě (Speechmatics/Deepgram/Soniox pluginy mají cs) | agent-1x 0,01 USD/min active; Daily SIP 0,003–0,02 USD/min, PSTN 0,018 USD/min; WebSocket transport zdarma | „custom data residency“ jen Enterprise; regiony neuvedeny | ano: Daily SIP/PSTN, Twilio | neuvedeno |
| **ElevenLabs Agents** | ano: OpenAI-kompatibilní `/v1/chat/completions` **nebo** `/v1/responses`, **povinné SSE streaming**, function calling nutný pro system tools | ano: cs přes v2.5 Multilingual (TTS); Scribe v2 Realtime (STT) | ~0,08 USD/min, burst 0,16 USD/min **(neověřeno – stránka s ceníkem Agents nenalezena)**; LLM účtován zvlášť | Jen Enterprise EU izolované prostředí; custom LLM a webhooky mohou zpracovávat mimo EU | ano: SIP trunk, nativní Twilio | neuvedeno; Scribe ~150 ms, Flash ~100 ms |
| **Vapi** | ano: OpenAI-kompatibilní `/chat/completions` (SSE) | přes providery (Deepgram cs, ElevenLabs/Azure cs) | 0,05 USD/min hosting (No Success Package) + provider cost bez marže; Core 29 USD/měs, Pro 999 USD/měs; HIPAA 2000 USD/měs | ano: `api.eu.vapi.ai`, `sip.eu.vapi.ai`, `dashboard.eu.vapi.ai` – **jen Premier Success Package** (contact sales); providery nejsou automaticky EU | ano: Vapi SIP zdarma, Telnyx 0,0055 USD/min | neuvedeno |
| **Retell** | částečně: **vlastní WebSocket protokol** (`llm_websocket_url/{call_id}`, `response_required` / `update_only`), ne OpenAI-kompatibilní | ano: cs-CZ: ASR Deepgram/Azure/Soniox (ne AssemblyAI); TTS Platform/MiniMax/Cartesia/Fish/ElevenLabs/OpenAI | voice infra 0,055 USD/min + TTS 0,015–0,10 + LLM; SIP trunking zdarma; číslo 2 USD/měs | neuvedeno (SOC2, HIPAA, custom DPA) | ano: SIP/custom telephony bez příplatku | neuvedeno |
| **Bland** | částečně: jen Enterprise, sales-led („Bland hosts the model“) | neuvedeno | 0,14 USD/min (Start) / 0,12 USD/min + 299 USD/měs (Build), LLM+STT+TTS v ceně | „Data residency“ jen Enterprise, region neuveden | telefonie zvlášť | neuvedeno |
| **Telnyx AI Assistants** | ano: „any OpenAI-compatible chat completions endpoint“ (Base URL + Integration Secret) | STT: Deepgram (Nova-3 má cs) + Telnyx STT; TTS: Telnyx/Inworld/Rime/Resemble/Murf… – **čeština u Telnyx TTS neověřena** | voice engine 0,05 USD/min (orchestrace + STT + TTS), LLM per token, SIP inbound od 0,0032 USD/min + 0,002 platform fee | neuvedeno pro AI Assistants | ano: **vlastní český DID**: lokální čísla CZ od 1 USD/měs (registrace: doklad + česká adresa), toll-free bez registrace | „~0,06 USD/min all-in“ |
| **Twilio ConversationRelay** | ano: textový WebSocket (`wss://` váš server; Twilio dělá STT+TTS) – LLM voláte sami, libovolně | ano: **cs-CZ je v defaultní tabulce**: TTS ElevenLabs, STT Deepgram `nova-3-general` | 0,07 USD/min + hovorné (neověřeno z pricing stránky, konzistentní napříč zdroji) | neuvedeno (Twilio edge locations Dublin/Frankfurt neověřeny pro CR) | ano: Twilio čísla / BYOC SIP | neuvedeno; Public Beta |

Poznámky:
- **Custom LLM protokol**: OpenAI-kompatibilní SSE `/chat/completions` je de facto standard (LiveKit, Pipecat, Vapi, ElevenLabs, Telnyx). Retell má vlastní protokol, Bland neotevřený. Pokud náš endpoint bude OpenAI-kompatibilní se streamingem a `tools`, lze přepínat mezi platformami bez přepisu.
- **Telefonní číslo**: Telnyx nabízí české DID (registrace povinná), ElevenLabs/Vapi/LiveKit/Retell umí SIP trunk → Telnyx může být společný carrier pro všechny varianty.
- **EU**: nejčistší cesta je LiveKit (Cloud EU projekt nebo self-host) nebo Pipecat self-host + EU endpointy STT/TTS. Hostované „všechno v jednom“ platformy mají EU buď jen Enterprise (ElevenLabs, Vapi Premier, Bland), nebo neuvedeno (Retell, Telnyx AI, Twilio CR).

---

### C. TTS v češtině

| Vendor / model | Čeština | Hlasy cs | Cena | Latence (publikovaná) | Kvalita / poznámky | EU |
|---|---|---|---|---|---|---|
| **Azure Neural TTS** | ano: cs-CZ | `cs-CZ-VlastaNeural` (F), `cs-CZ-AntoninNeural` (M); cs-CZ v tabulce custom voice: „HD voice, Neural voice, Cross-lingual, Multi-style, Multilingual voice primary and secondary“ → multilingual hlasy (`*MultilingualNeural`, Dragon HD) umí mluvit česky | ~15 USD/1M znaků Neural, ~22–30 USD/1M HD, 0,5M znaků/měs zdarma **(neověřeno)** | neuvedeno | 2 standardní hlasy; HD cs-CZ hlas v seznamu není, jen přes multilingual | ano: region-bound (`westeurope`, `germanywestcentral`, `swedencentral`…) |
| **Google Cloud TTS** | ano: cs-CZ | Standard-B (F), Wavenet-B (F), **Chirp 3 HD: 30 hlasů** (14 F, 16 M: Achernar, Aoede, Kore, Charon, Puck, Fenrir…); Neural2/Studio pro cs **ne** | Chirp 3 HD ~30 USD/1M znaků **(neověřeno – ceník se nerenderuje)** | neuvedeno | Chirp 3 HD je nejširší česká nabídka hlasů | regionální endpointy TTS **neověřeny** |
| **ElevenLabs** | ano: cs ve všech: v3, v3 Conversational, v4 Turbo (90+ jaz.), Multilingual v2 (29), Flash v2.5 (32) | voice library (tisíce; cs-specifické nutno vybrat) | Flash/Turbo 0,04 USD/min, v3 / Multilingual v2 0,08 USD/min (API ceník) | Flash v2.5 ~100 ms, v4 Turbo ~100 ms, v3 Conversational ~165 ms (medián bez sítě) | nejvíce nezávislých kladných recenzí, ale žádná publikovaná cs metrika | jen Enterprise EU residency |
| **OpenAI TTS** (`gpt-4o-mini-tts`, `tts-1`) | ano (následuje Whisper seznam, cs uvedeno) | 13 hlasů, „optimized for English“ | tts-1 15 USD/1M znaků, gpt-4o-mini-tts 12 USD/1M audio tokenů | neuvedeno | **deprecated – vypnutí 6. 1. 2027**, migrace na `gpt-realtime-2.1-mini` přes Realtime API | ano: EU processing přes `eu.api.openai.com` (ZDR/MAM) |
| **Cartesia Sonic 3.6** | ano: cs (44 jazyků) | voice library + klonování | 1 kredit/znak, ~750–800 kreditů/min; Startup 49 USD/1,25M; overage 38–65 USD/1M → ~0,03–0,05 USD/min | „fastest“ – čísla neuvedena (LiveKit kalkulačka 0,03 USD/min) | – | neuvedeno; on-prem/VPC jen Enterprise |
| **Deepgram Aura-2** | ne (en, es, de, fr, nl, it, ja) | – | 0,030 USD/1k znaků | – | – | ano: EU endpoint |
| **Amazon Polly** | ano: cs-CZ v seznamu jazyků Polly (**engine/hlas neověřen**) | neověřeno | – | – | – | ano: AWS EU regiony |
| **Mistral Voxtral TTS 3** | ano: cs v tabulce, **bez preset hlasu** → nutné klonování z nahrávky | klon | neuvedeno | Realtime varianta existuje | 35 jazyků | EU firma, region neuveden |
| **Soniox TTS** | existuje (`tts-rt.eu.soniox.com`), jazyky neověřeny | – | – | – | – | ano: EU |

Doporučení TTS: pro pilot **Azure cs-CZ** (jasná EU rezidence, stabilní cena, phrase list na STT straně ve stejném účtu). Pokud bude hlas znít příliš „roboticky“ (subjektivně, nutno poslechnout), **Google Chirp 3 HD** (30 cs hlasů, `eu` region nutno ověřit) nebo **ElevenLabs Flash v2.5/v4 Turbo** (nejnižší latence; EU jen Enterprise). OpenAI TTS vynechat kvůli deprecation.

---

### D. Embeddings pro češtinu

| Model | Dimenze | Kontext | Jazyky / čeština | Cena (1M tokenů) | EU | Benchmark |
|---|---|---|---|---|---|---|
| **OpenAI text-embedding-3-small / -large** | 1536 / 3072 (zkrátitelné) | 8k | multilingual (cs ano – obecně) | 0,02 / 0,13 USD | ano: EU processing `eu.api.openai.com` (ZDR/MAM) | MTEB multilingual neuvedeno |
| **Voyage voyage-4-large / -4 / -4-lite** | 1024 default (256/512/2048), int8/binary | 32k | „best multilingual“, jazyky nejmenovány | 0,12 / 0,06 / 0,02 USD; 200M tokenů zdarma | neuvedeno (US) | neuvedeno číselně |
| **Cohere Embed v4** | 256/512/1024/1536 | 128k | „100+ languages“ (cs v tabulce pro multilingual v3; v4 seznam neuveden) | per-token cena na pricing stránce chybí; Embed 5 jen Model Vault instance (2000 USD/měs) | private deployment (VPC/on-prem) | – |
| **Mistral mistral-embed / codestral-embed** | neuvedeno na stránce (1024 obecně známo – neověřeno) | – | – | ~0,10 / 0,15 USD **(neověřeno)** | EU firma; od 08/2026 API jen pro business (neověřeno) | – |
| **Gemini gemini-embedding-2 / -001** | 128–3072 (MRL; doporučeno 768/1536/3072) | 8192 / 2048 | „over 100 languages“ | 0,20 / 0,15 USD (batch 50 %); free tier | Vertex AI EU regiony (neověřeno pro embedding-2) | MTEB -001: 68,17 @1536 (nespecifikováno multilingual) |
| **Jina v5 (text-small 677M, omni-small)** | 1024 (MRL do 32) | 32k | Qwen3 backbone „broad multilingual“; v3 89 jazyků | neuvedeno na stránce | firma Berlín; residency neuvedena; on-prem / AWS/Azure/GCP marketplace | – |
| **BGE-M3** (open, MIT) | 1024 dense + sparse + multi-vector | 8192 | 100+ | self-host | ano | MIRACL jen jako obrázek |
| **multilingual-e5-large-instruct** (open, MIT) | 1024 | 512 | ~100 (xlm-roberta) | self-host | ano | MMTEB paper: nejlepší veřejný model v době vydání |
| **Qwen3-Embedding 0.6B/4B/8B** (Apache 2.0) | 32–4096 (MRL) | 32k | 100+ | self-host | ano | 8B: MTEB multilingual **70,58** (#1 k 5. 6. 2025) |

MTEB pro češtinu: MMTEB pokrývá 250+ jazyků, ale veřejný leaderboard jsem nemohl filtrovat (HF Space). Nejbližší publikovaný příbuzný benchmark je **SkMTEB** (slovenština, ACL 2026): velké instruction-tuned multilingual modely vítězí, jazykově specifické NLU modely se na embeddings přenáší špatně. Pro češtinu platí analogicky: volit velký multilingual model (Qwen3-Embedding, gemini-embedding-2, voyage-4, text-embedding-3-large), ne český BERT.

#### Kdy embeddings pro malou firmu nedávají smysl

- Objem dat jednoho řemeslníka: desítky zákazníků, stovky zakázek, jeden ceník s desítkami až stovkami položek. To je **tisíce řádků**, ne miliony.
- Dotazy typu „Novák Brno“, „faktura za koupelnu“, „cena za bm lišty“ řeší **Postgres FTS + `pg_trgm` + `unaccent`** s nulovou latencí sítě, nulovou cenou a bez odesílání dat třetí straně. Trigram řeší skloňování a překlepy jmen (Nováková/Novákovi) lépe než stemmer. Pozor: PostgreSQL nemá vestavěný snowball stemmer pro češtinu (neověřeno v této rešerši; ověřit `\dF` / případně hunspell `cs_CZ` slovník).
- Embeddings dávají smysl až pro **sémantické** hledání napříč volným textem (poznámky z diktátu, přepisy hovorů: „ten zákazník, co měl problém s odtokem“) – to je fáze 2. Tehdy: `pgvector` v témže Postgresu + `text-embedding-3-small` přes EU endpoint (0,02 USD/1M tokenů = zanedbatelné) nebo self-host Qwen3-Embedding-0.6B / BGE-M3 na EU VPS.
- Hybridní přístup (FTS + vektor + rerank) je overkill pro pilot.

**Doporučení: pilot bez embeddings.** Schéma připravit tak, aby šel `pgvector` sloupec přidat později (texty diktátů/hovorů ukládat jako samostatné řádky s ID).

---

### Doporučení pro pilot

#### Diktát (streaming STT z Node gateway)

1. **Primární: Deepgram Nova-3** (`wss://api.eu.deepgram.com/v1/listen?model=nova-3&language=cs&smart_format=true&keyterm=...`).
   - Čeština RT ověřena, EU endpoint GA bez smlouvy, keyterm prompting (jména, položky ceníku, jednotky) i mid-stream, diarizace v RT, cena 0,0077 USD/min.
   - Riziko: numerals pro cs nejsou potvrzeny → číselná normalizace („dvacet pět“ → 25) v LLM vrstvě (což stejně plánujeme – agent rozumí, kód hlídá).
2. **Záloha: Soniox stt-rt-v5** (`wss://stt-rt.eu.soniox.com`, EU projekt přes support). 0,002 USD/min, context biasing, semantic endpointing. Stejný tvar integrace (WebSocket, PCM 16 kHz, partial/final).
3. **Challenger na přesnost: ElevenLabs Scribe v2 Realtime** – jediný s publikovanou českou WER (3–5 % na FLEURS/CV, vendor), `filter_background_audio`, keyterms. Do pilotu jen přes US endpoint na testovací datech (ne reálná osobní data), EU až s Enterprise smlouvou.
4. Abstrakce v gateway: jeden interface `StreamingTranscriber` (open, sendPcm, onPartial, onFinal, close), tři adaptéry. Měřit WER a číselnou přesnost na vlastní sadě před rozhodnutím.

#### Telefon

(Překonáno rozhodnutím K3 z 2. 11. 2026 a rešerší `docs/fable/system-nad-agentem-telefon.md`: pro pilot služba `voice` v Node nad Telnyx Call Control a Media Streaming bez barge-inu, LiveKit jen jako záloha; turn detector LiveKitu češtinu neumí.)

- **Platforma: LiveKit Agents** (self-host na EU VPS, nebo LiveKit Cloud s EU Frankfurt projektem + `eu-central` agent + Scale plán pro region pinning – pro pilot stačí self-host).
- **Telefonie: Telnyx SIP trunk** + české lokální číslo (+420, 1 USD/měs, registrace firmy).
- **STT**: Deepgram Nova-3 EU (nebo Soniox EU) – stejné adaptéry jako diktát.
- **TTS**: Azure `cs-CZ-VlastaNeural` v `germanywestcentral`/`westeurope`.
- **LLM**: náš OpenAI-kompatibilní SSE endpoint přes `openai.LLM(base_url=...)`.
- **Záloha**: ElevenLabs Agents (custom LLM SSE, SIP trunk na Telnyx) – rychlé zprovoznění, ale EU jen Enterprise; nebo Twilio ConversationRelay (cs-CZ default Deepgram + ElevenLabs, 0,07 USD/min).

#### TTS

- Primární Azure cs-CZ Neural; záloha Google Chirp 3 HD cs-CZ; ElevenLabs Flash v2.5 pokud bude Enterprise EU.

#### Embeddings

- Bez embeddings. Postgres FTS + `pg_trgm` + `unaccent`. Pro fázi 2 `pgvector` + `text-embedding-3-small` (EU endpoint) nebo self-host Qwen3-Embedding-0.6B.

#### Odhad ceny za minutu

**Diktát (jen STT):**

| Varianta | USD/min | Kč/min (×24) |
|---|---|---|
| Soniox stt-rt-v5 | 0,002 | 0,05 |
| Deepgram Nova-3 mono / multi | 0,0077 / 0,0092 | 0,18 / 0,22 |
| ElevenLabs Scribe v2 Realtime | 0,0065 (+ keyterms příplatek) | 0,16 |
| Speechmatics Standard / Enhanced | 0,0075 / 0,0133 | 0,18 / 0,32 |
| Azure realtime (neověřeno) | ~0,0167 | ~0,40 |
| Google Chirp 3 (neověřeno) | ~0,016 | ~0,38 |
| OpenAI gpt-live-transcribe | 0,017 | 0,41 |

Při 60 min diktátu denně × 22 dní = 1320 min/měs → Deepgram ~10 USD, Soniox ~2,6 USD na uživatele a měsíc.

**Telefon (STT + TTS + orchestrace + telefonie, bez LLM):** Předpoklad: agent mluví ~50 % času, ~800 znaků/min řeči → ~400 znaků/min hovoru.

| Složka | LiveKit self-host + Telnyx | LiveKit Cloud | ElevenLabs Agents | Vapi | Twilio CR |
|---|---|---|---|---|---|
| Orchestrace | 0 (VPS) | 0,01 | 0,08 (neověřeno; STT+TTS v ceně) | 0,05 | 0,07 (STT+TTS v ceně) |
| Telefonie | 0,0052 (Telnyx inbound + fee) | 0,0052 + 0,004 (SIP) | Telnyx SIP 0,0052 | Telnyx 0,0055 | Twilio hovorné ~0,01–0,02 |
| STT | 0,0077 (Deepgram) / 0,002 (Soniox) | 0,0048 (LiveKit inference) | v ceně | 0,0095 | v ceně |
| TTS | 0,006 (Azure 400 zn.) / 0,02 (ElevenLabs Flash) | 0,009 | v ceně | 0,015–0,024 | v ceně |
| **Celkem USD/min** | **~0,02–0,035** | **~0,035** | **~0,085** | **~0,08–0,09** | **~0,08–0,09** |
| **Kč/min** | **~0,5–0,8** | **~0,85** | **~2,0** | **~2,0–2,2** | **~2,0–2,2** |

K tomu LLM (pomíjíme) – u hostovaných platforem typicky 0,002–0,05 USD/min podle modelu.

---

### Otevřené body k ověření v pilotu

1. Skutečná česká WER a číselná přesnost Deepgram / Soniox / ElevenLabs / Azure na hluku stavby (vlastní sada).
2. Deepgram `smart_format` numerals pro cs (dokumentace neuvádí seznam jazyků).
3. Soniox EU region – doba aktivace přes support, zda platí stejný ceník.
4. Google TTS/STT EU: regionální endpoint pro TTS Chirp 3 HD (TTS stránka regiony neuvádí).
5. Azure a Google ceníky (JS-only stránky) – ověřit v kalkulačce / Billing Catalog API.
6. Telnyx TTS/STT čeština v AI Assistants (pokud by se zvažoval místo LiveKit).
7. ElevenLabs Agents ceník (stránka 404) a podmínky Enterprise EU.
8. PostgreSQL český stemmer / hunspell `cs_CZ` pro FTS.

---

### Zdroje (ověřeno 1. 11. 2026)

#### STT
- ElevenLabs STT capabilities: https://elevenlabs.io/docs/capabilities/speech-to-text
- ElevenLabs realtime STT API reference: https://elevenlabs.io/docs/api-reference/speech-to-text/v-1-speech-to-text-realtime
- ElevenLabs streaming cookbook: https://elevenlabs.io/docs/cookbooks/speech-to-text/streaming
- ElevenLabs API pricing: https://elevenlabs.io/pricing/api
- ElevenLabs data residency: https://elevenlabs.io/docs/overview/administration/data-residency
- ElevenLabs Czech STT (vendor benchmark): https://elevenlabs.io/speech-to-text/czech
- ElevenLabs Scribe v2 Realtime blog: https://elevenlabs.io/blog/scribe-v2-realtime-in-elevenlabs-agents
- ElevenLabs models overview: https://elevenlabs.io/docs/overview/models
- Deepgram models & languages: https://developers.deepgram.com/docs/models-languages-overview
- Deepgram keyterm prompting: https://developers.deepgram.com/docs/keyterm
- Deepgram diarization: https://developers.deepgram.com/docs/diarization
- Deepgram smart format: https://developers.deepgram.com/docs/smart-format
- Deepgram pricing: https://deepgram.com/pricing
- Deepgram EU endpoint GA: https://deepgram.com/learn/deepgram-eu-endpoint-now-generally-available
- Deepgram regional endpoints: https://developers.deepgram.com/reference/regional-endpoints
- Deepgram your data: https://developers.deepgram.com/trust-security/your-data
- Soniox supported languages: https://docs.soniox.com/stt/concepts/supported-languages
- Soniox models: https://docs.soniox.com/stt/models
- Soniox pricing: https://soniox.com/pricing
- Soniox data residency: https://soniox.com/docs/stt/data-residency
- Soniox benchmarks (Pipecat, EN): https://soniox.com/benchmarks
- Soniox vs ElevenLabs Czech (vendor): https://soniox.com/compare-stt/soniox-vs-elevenlabs/czech
- Azure language support (STT/TTS): https://learn.microsoft.com/en-us/azure/ai-services/speech-service/language-support
- Azure phrase list: https://learn.microsoft.com/en-us/azure/ai-services/speech-service/improve-accuracy-phrase-list
- Azure regions: https://learn.microsoft.com/en-us/azure/ai-services/speech-service/regions
- Azure pricing (JS, nerenderuje se): https://azure.microsoft.com/en-us/pricing/details/cognitive-services/speech-services/ ; třetí strana: https://www.developersdigest.tech/models/speech/azure (neověřeno)
- Google STT v2 languages: https://docs.cloud.google.com/speech-to-text/v2/docs/speech-to-text-supported-languages
- Google Chirp 3 model: https://docs.cloud.google.com/speech-to-text/v2/docs/chirp_3-model
- Google STT pricing (JS, nerenderuje se): https://cloud.google.com/speech-to-text/pricing ; třetí strana: https://convertaudiototext.com/blog/google-cloud-speech-to-text-pricing-2026 (neověřeno)
- OpenAI speech-to-text guide: https://developers.openai.com/api/docs/guides/speech-to-text
- OpenAI realtime transcription: https://developers.openai.com/api/docs/guides/realtime-transcription
- OpenAI pricing: https://developers.openai.com/api/docs/pricing
- OpenAI your data / data residency: https://developers.openai.com/api/docs/guides/your-data
- Speechmatics languages: https://docs.speechmatics.com/introduction/supported-languages
- Speechmatics endpoints: https://docs.speechmatics.com/introduction/authentication
- Speechmatics custom dictionary: https://docs.speechmatics.com/speech-to-text/features/custom-dictionary
- Speechmatics pricing: https://www.speechmatics.com/pricing
- AssemblyAI pre-recorded languages: https://www.assemblyai.com/docs/speech-to-text/pre-recorded-audio/supported-languages
- AssemblyAI models (llms.md): https://www.assemblyai.com/llms/models.md
- AssemblyAI pricing: https://www.assemblyai.com/pricing
- AssemblyAI EU endpoints: https://www.assemblyai.com/docs/streaming/endpoints-and-data-zones ; https://www.assemblyai.com/docs/guides/how_to_use_the_eu_endpoint
- Gladia Czech page: https://www.gladia.io/product/languages/czech ; pricing: https://www.gladia.io/pricing
- Mistral audio overview: https://docs.mistral.ai/capabilities/audio/
- Mistral audio languages: https://docs.mistral.ai/studio/audio/specs-and-limits/languages
- Mistral Voxtral Transcribe 2 announcement: https://mistral.ai/news/voxtral-transcribe-2
- Mistral models overview: https://docs.mistral.ai/getting-started/models/models_overview
- Amazon Transcribe languages: https://docs.aws.amazon.com/transcribe/latest/dg/supported-languages.html
- Amazon Transcribe endpoints: https://docs.aws.amazon.com/general/latest/gr/transcribe.html
- Amazon Transcribe pricing: https://aws.amazon.com/transcribe/pricing/
- NVIDIA Parakeet-TDT-0.6B-v3: https://huggingface.co/nvidia/parakeet-tdt-0.6b-v3
- Whisper README: https://github.com/openai/whisper/blob/main/README.md
- Vosk models: https://alphacephei.com/vosk/models
- Open ASR Leaderboard paper: https://arxiv.org/abs/2510.06961
- Whisper cs třetí strany: https://friendli.ai/models/inferRouter/qwen3-asr-cs-1.7b ; https://huggingface.co/BuzzASR/czech (neověřeno)

#### Hlasové platformy
- LiveKit pricing: https://livekit.com/pricing
- LiveKit LLM plugins: https://docs.livekit.io/agents/models/llm/
- LiveKit EU data residency: https://docs.livekit.io/deploy/admin/regions/data-residency
- Pipecat Cloud pricing: https://www.daily.co/pricing/pipecat-cloud/
- ElevenLabs Agents custom LLM: https://elevenlabs.io/docs/agents-platform/customization/llm/custom-llm
- ElevenLabs Agents overview: https://elevenlabs.io/docs/agents-platform/overview
- ElevenLabs Agents language: https://elevenlabs.io/docs/agents-platform/customization/language
- ElevenLabs Agents cena 0,08 USD/min – třetí strany (neověřeno): https://www.getmacha.com/blog/elevenlabs-agents-pricing-explained ; https://www.cloudzero.com/blog/elevenlabs-pricing/
- Vapi custom LLM: https://docs.vapi.ai/customization/custom-llm/using-your-server
- Vapi pricing: https://vapi.ai/pricing
- Vapi EU region: https://docs.vapi.ai/security-and-privacy/eu-region
- Retell pricing: https://www.retellai.com/pricing
- Retell LLM websocket: https://docs.retellai.com/api-references/llm-websocket ; https://docs.retellai.com/integrate-llm/overview
- Retell language support: https://docs.retellai.com/build/language-support
- Bland pricing: https://www.bland.ai/pricing ; custom LLM: https://docs.bland.ai/enterprise-features/custom-llm
- Telnyx Voice AI pricing: https://telnyx.com/pricing/voice-ai
- Telnyx custom LLM: https://developers.telnyx.com/docs/inference/ai-assistants/custom-llm ; https://telnyx.com/release-notes/enable-custom-llm-for-telnyx-assistants
- Telnyx Czech numbers: https://telnyx.com/phone-numbers/czech-republic ; https://support.telnyx.com/en/articles/5464141-czech-republic-did-requirements
- Twilio ConversationRelay TwiML: https://www.twilio.com/docs/voice/twiml/connect/conversationrelay
- Twilio ConversationRelay voice configuration (cs-CZ default): https://www.twilio.com/docs/voice/conversationrelay/voice-configuration
- Twilio conversational AI pricing: https://twilio.com/en-us/products/conversational-ai/pricing

#### TTS
- Azure voices (viz language-support výše, tab TTS)
- Google TTS voices: https://docs.cloud.google.com/text-to-speech/docs/list-voices-and-types
- Google TTS pricing (JS, nerenderuje se): https://cloud.google.com/text-to-speech/pricing
- ElevenLabs TTS capabilities: https://elevenlabs.io/docs/capabilities/text-to-speech
- OpenAI TTS guide: https://developers.openai.com/api/docs/guides/text-to-speech
- Cartesia TTS models: https://docs.cartesia.ai/build-with-cartesia/models/tts ; pricing: https://cartesia.ai/pricing
- Deepgram TTS models: https://developers.deepgram.com/docs/tts-models
- Amazon Polly languages: https://docs.aws.amazon.com/polly/latest/dg/supported-languages.html

#### Embeddings
- OpenAI pricing (viz výše)
- Voyage pricing: https://docs.voyageai.com/docs/pricing ; models: https://docs.voyageai.com/docs/embeddings
- Cohere embed: https://docs.cohere.com/docs/cohere-embed ; pricing: https://cohere.com/pricing
- Mistral embeddings: https://docs.mistral.ai/capabilities/embeddings/text_embeddings ; cena třetí strany: https://pricepertoken.com/embedding/model/mistral-mistral-embed (neověřeno)
- Gemini embeddings: https://ai.google.dev/gemini-api/docs/embeddings ; pricing: https://ai.google.dev/gemini-api/docs/pricing
- Jina embeddings: https://jina.ai/embeddings
- Qwen3-Embedding-8B: https://huggingface.co/Qwen/Qwen3-Embedding-8B
- BGE-M3: https://huggingface.co/BAAI/bge-m3
- multilingual-e5-large-instruct: https://huggingface.co/intfloat/multilingual-e5-large-instruct
- MMTEB: https://arxiv.org/html/2502.13595v4 ; SkMTEB (ACL 2026): https://aclanthology.org/2026.acl-long.2114/

---

## Část 4: osvědčené vzory produkčních agentních systémů

Datum rešerše: 1. 11. 2026. Kontext: Remeslobot / „Bára“ – jeden agent sdílený napříč kanály (web chat, e‑mail, SMS, telefon; řemeslník v mobilní aplikaci hlasem i textem; hlídání událostí na pozadí). Backend Laravel 13 + PostgreSQL 18, bez Redis, jeden vývojář. Peníze a schválení jsou deterministický kód.

Legenda: **[doloženo]** = ověřeno v primárním zdroji (URL v textu a v seznamu zdrojů); **[sekundární]** = jen z blogů/srovnávačů, neověřeno v primárním zdroji; **[neověřeno]** = nenašel jsem žádný spolehlivý zdroj.

Důležitá poznámka k modelům: k 1. 11. 2026 je aktuální řada Claude **Fable 5.1 / Opus 5.5 / Sonnet 5.5 / Haiku 5.5** (Haiku 5.5 vydán 7. 10. 2026). Haiku 4.5 je „legacy“, stále dostupný. Čísla níže uvádím pro obě generace, protože zadání se ptá na „Haiku 4.5/5.x“.

---

### 1. Anthropic guidance

#### Co je doložené

**Building effective agents** (19. 12. 2024) – https://www.anthropic.com/research/building-effective-agents **[doloženo]**
- Rozlišuje *workflow* (LLM a nástroje orchestrované předem daným kódem) a *agent* (LLM sám řídí proces a volbu nástrojů).
- Pět workflow vzorů: prompt chaining, routing, parallelization (sectioning/voting), orchestrator‑workers, evaluator‑optimizer.
- Doporučení: začít nejjednodušším řešením (jedno volání + retrieval + příklady), složitost přidávat jen když to měřitelně pomáhá. Agenty používat pro otevřené úlohy, kde nejde předem určit počet kroků; agenty jsou dražší a kumulují chyby.
- Agent má v každém kroku získat „ground truth“ z prostředí (výsledek nástroje), má mít checkpointy pro lidskou zpětnou vazbu a stop podmínky (max. iterací).
- ACI (agent‑computer interface): návrhu nástrojů věnovat stejnou péči jako HCI; formáty, které model „zná“; popisy s příklady a hranicemi mezi podobnými nástroji; „poka‑yoke“ (např. absolutní cesty odstranily chyby).
- Stránka sama uvádí, že část tooling‑rad je zastaralá a odkazuje na Managed Agents.

**Building agents with the Claude Agent SDK** (29. 9. 2025) – https://claude.com/blog/building-agents-with-the-claude-agent-sdk **[doloženo]**
- Smyčka agenta: *gather context → take action → verify work*.
- Kontext: agentní vyhledávání (grep/tail místo vektorů jako první volba), subagenti s izolovaným kontextem vracející jen relevantní výsledek, automatická kompakce.
- Akce: nástroje (sedí viditelně v kontextu → musí být úsporné), bash/skripty, generování kódu, MCP pro standardní integrace.
- Verifikace: pravidla (lint), vizuální zpětná vazba (screenshoty), LLM‑as‑judge (méně robustní, přidává latenci a cenu).

**Effective context engineering for AI agents** (29. 9. 2025) – https://www.anthropic.com/engineering/effective-context-engineering-for-ai-agents **[doloženo]**
- Kontext je konečný zdroj („context rot“); cílem je nejmenší množina vysoce signálních tokenů.
- Systémový prompt ve „správné výšce“ – ani křehká hardcoded logika, ani vágní pokyny; sekce; začít minimálně.
- Nástroje: samostatné, jasně vymezené, tokenově úsporné; minimální sada, bez překryvů.
- Just‑in‑time retrieval (držet odkazy, načítat nástrojem), kompakce (nejprve recall, pak precision), strukturované poznámky mimo kontext, subagenti.

**Writing tools for agents** (11. 9. 2025) – https://www.anthropic.com/engineering/writing-tools-for-agents **[doloženo]**
- Namespacing podle služby/zdroje; konsolidovat více API kroků do jednoho nástroje; vracet lidsky čitelný, vysoce signální obsah (volitelně `concise`/`detailed`); stránkování/truncation s rozumnými defaulty; chybové hlášky, které říkají, co opravit; jednoznačné názvy parametrů (`user_id` místo `user`); přísná schémata; evaluace na realistických vícekrokových úlohách, sledovat počet volání, chyby, tokeny.

**Effective harnesses for long‑running agents** (26. 11. 2025, J. Young) – https://www.anthropic.com/engineering/effective-harnesses-for-long-running-agents **[doloženo]**
- Initializer agent + opakované „coding“ sese; feature list v JSON (agent mění jen status), progress file, git commity jako obnova stavu; každá sese začíná čtením artefaktů. Samotná kompakce nestačí k překlenutí mezi sezeními.

**Harness design for long‑running application development** (24. 3. 2026, P. Rajasekaran) – https://www.anthropic.com/engineering/harness-design-long-running-apps **[doloženo]**
- Tři role: planner (co a proč, ne jak), generator, evaluator. Samostatný evaluátor je snazší naladit na skepsi než generátor na sebekritiku; i tak byl zpočátku „měkký“ a potřeboval few‑shot kalibraci. Čísla: sólo běh 20 min / $9 a nefunkční výsledek vs. harness 6 h / $200. Rada: komponenty harnessu průběžně přezkušovat a odstraňovat, když přestanou být nosné.

**Claude Code architecture** – primární popis architektury Anthropic nepublikuje; sekundární zdroje (např. https://blog.promptlayer.com/claude-code-behind-the-scenes-of-the-master-agent-loop/) popisují jednu hlavní smyčku s plochým seznamem zpráv, subagenty s izolovaným kontextem a kompakcí. **[sekundární]** Oficiálně doložený je jen Agent SDK (níže) a tvrzení, že „stejný harness pohání i ne‑kódovací agenty“.

**Claude Agent SDK – permissions / canUseTool / hooks** – https://code.claude.com/docs/en/agent-sdk/permissions a https://code.claude.com/docs/en/agent-sdk/user-input **[doloženo]**
- Vyhodnocení oprávnění v pořadí: hooks → deny rules → ask rules → permission mode → allow rules → `canUseTool`. Hook `PreToolUse` běží před vším a může zakázat i v `bypassPermissions`.
- `canUseTool(toolName, input, {signal, suggestions})` vrací `{behavior: "allow", updatedInput}` nebo `{behavior: "deny", message}`; může vstup upravit (model se o úpravě nedozví), nebo zamítnout s radou. Callback může čekat neomezeně; pro dlouhé čekání doporučují `PreToolUse` hook s rozhodnutím `defer`, proces skončí a obnoví se z persistované sese.
- SDK je TypeScript/Python, ne PHP – pro nás jen vzor, ne knihovna.

**Tool use (Messages API)** – https://platform.claude.com/docs/en/agents-and-tools/tool-use/overview, …/handle-tool-calls, …/strict-tool-use, …/fine-grained-tool-streaming **[doloženo]**
- `tool_choice`: `auto` (default), `none`; `any` a `tool` (vynucení) **nejsou podporovány na Opus 5.5, Sonnet 5.5, Fable 5.1** (400). Haiku 5.5 je přijímá (tabulka „tool use system prompt tokens“ má pro Haiku 5.5 hodnotu i pro `any/tool`: 406 tokenů; pro `auto/none` 286).
- Paralelní volání: `tool_choice: {type:"auto", disable_parallel_tool_use:true}` vynutí max. 1 volání na tah. Všechny `tool_result` bloky jedné odpovědi musí být v jedné následující user zprávě, `tool_result` bloky první, text až za nimi; nic nesmí být mezi `tool_use` a `tool_result`.
- Chyby: `tool_result` s `is_error: true` a instruktivní zprávou („Rate limit exceeded. Retry after 60 seconds.“); model chybu zapracuje; při chybějících parametrech zkusí 2–3× opravit.
- `strict: true` = grammar‑constrained sampling, garantuje schéma vstupu i platné jméno nástroje; limity: 20 strict nástrojů/request, 24 volitelných parametrů, 16 union parametrů; schéma se kompiluje (první request pomalejší), cache 24 h; `additionalProperties:false` povinné; bez `min/max`, `minLength`, rekurze.
- Streaming vstupu nástroje: `input_json_delta` s částečným JSON; standardně API bufferuje a validuje po jednotlivých klíčích; `eager_input_streaming: true` bufferování vypne → může přijít neplatný JSON, vrátit jako `{"INVALID_JSON": …}` s `is_error`. PHP SDK nemá akumulátor, skládá se ručně.
- Nedůvěryhodný obsah (e‑mail, web, výstupy nástrojů) patří jen do `tool_result`, ne do system/user textu (indirect prompt injection). Viz také https://platform.claude.com/docs/en/test-and-evaluate/strengthen-guardrails/mitigate-jailbreaks: JSON‑kódovat cizí obsah, říct modelu zdroj, politika v system promptu, screening výstupů nástrojů Haiku 5.5 se strukturovaným výstupem (`stop_reason: "refusal"` brát jako pozitivní nález), red‑team vlastního agenta.

**Structured outputs** – https://platform.claude.com/docs/en/build-with-claude/structured-outputs **[doloženo]**
- `output_config.format = {type:"json_schema", schema}` (starší `output_format` je deprecated, vyžaduje beta header). Stejná gramatická pipeline jako strict tools; změna `output_config.format` zneplatní prompt cache dané konverzace. `stop_reason: "refusal"` může vrátit ne‑schémový výstup; `max_tokens` může výstup useknout.

**Prompt caching** – https://platform.claude.com/docs/en/build-with-claude/prompt-caching a https://platform.claude.com/docs/en/about-claude/pricing **[doloženo]**
- Cache prefix v pořadí `tools → system → messages`, 100% shoda prefixu. Až 4 breakpointy; „automatic caching“ = jeden top‑level `cache_control`, breakpoint se posouvá na poslední cachovatelný blok. Při čtení se hledá zpětně až 20 bloků.
- Min. délka: **512 tokenů** (Fable 5.1, Opus 5.5/5, Sonnet 5.5, Haiku 5.5), 1 024 (Sonnet 5/4.6/4.5, Opus 4.8…), **4 096 (Haiku 4.5, Opus 4.5/4.6)**.
- Cena: write 5 min = 1,25× vstupu; write 1 h = 2×; read = 0,1× (Opus 5.5 a Sonnet 5.5: 0,05×; Fable 5.1: 0,025×). 5min write se vyplatí po 1 čtení, 1h write po 2 čteních.
- TTL 5 min default, `ttl: "1h"` volitelně; každé čtení TTL obnoví zdarma; TTL začíná na začátku requestu (dlouhý stream ukrajuje). Delší TTL musí být před kratšími.
- Zneplatnění: změna definic nástrojů → vše; změna `tool_choice` nebo přidání/odebrání obrázků → messages; změna thinking/effort → messages vždy, tools/system podle modelu; web search toggle → tools. Na Opus 4.5+/Sonnet 4.6+/Haiku 5.5 se thinking bloky uchovávají, cache zůstává platná.
- Souběh: cache entry je k dispozici až po začátku první odpovědi – paralelní requesty se stejným prefixem je nutné sekvencovat.
- Rate limits (https://platform.claude.com/docs/en/api/rate-limits): `cache_read_input_tokens` se **nepočítají** do ITPM (kromě Haiku 3.5); Start tier Haiku 5.5: 4 000 RPM / 2 M ITPM / 400 k OTPM; spend cap Start $500/měs., Build $1 000, Scale $200 000.

**Context management / compaction / memory** **[doloženo]**
- Compaction overview https://platform.claude.com/docs/en/build-with-claude/compaction: *on‑demand* (beta header `compact-2026-09-04`, top‑level `compaction`, běží mimo request, umí ponechat poslední tahy doslovně a běžet na pozadí) vs. *threshold* (beta `compact-2026-01-12`, `context_management.edits` se strategií `compact_20260112`, běží uvnitř requestu, `pause_after_compaction` vrátí `stop_reason: compaction`). Doporučení Anthropic: on‑demand, kde je dostupné.
- Context editing (https://platform.claude.com/docs/en/build-with-claude/context-editing): mazání starých `tool_result`/thinking bloků pravidlem (např. ponechat poslední 3).
- Memory tool https://platform.claude.com/docs/en/agents-and-tools/tool-use/memory-tool: `{"type":"memory_20250818","name":"memory"}`, **client‑side** (view/create/str_replace/insert/delete/rename nad `/memories`), úložiště je naše (DB, soubory), nutná ochrana proti path traversal; API sám přidává instrukci „vždy nejdřív prohlédni paměť“. PHP SDK má `BetaRunnableTool` + `toolRunner`. Doporučeno kombinovat: kompakce drží kontext malý, paměť uchová to, co má přežít shrnutí.

**Modely, cena, latence** – https://platform.claude.com/docs/en/models/overview, https://platform.claude.com/docs/en/models/haiku-5-5/overview **[doloženo]**
- Haiku 5.5 (7. 10. 2026): $0,10 / $0,50 za MTok (prompt ≤ 100 k tokenů), $0,50 / $2,50 nad 100 k; cache read $0,01; 1 M kontext, 128 k výstup; „Fastest“; adaptive thinking, default effort `medium`; tokenizer ≈ +30 % tokenů oproti Haiku 4.5. Batch 50 %.
- Haiku 4.5: $1 / $5, cache read $0,10, min. cache 4 096 tokenů (legacy).
- Sonnet 5.5: $2 / $10, „Fast“, default effort `high`. Opus 5.5: $4 / $20, fast mode $8 / $40. Fable 5.1: $10 / $50.
- Latence v číslech Anthropic nepublikuje (jen komparativně). Třetí strany pro Haiku 4.5 uvádějí TTFT ~0,35–0,45 s p50 a ~90–105 tok/s (https://artificialanalysis.ai/models/claude-4-5-haiku-reasoning/providers) **[sekundární]**; pro Haiku 5.5 jsem nezávislé měření nenašel **[neověřeno]**.
- Reduce latency (https://platform.claude.com/docs/en/test-and-evaluate/strengthen-guardrails/reduce-latency): Haiku 5.5 + `output_config.effort: "low"` pro time‑critical; krátký prompt i výstup; `max_tokens` jako tvrdý strop; streaming.

**Thinking a latence** – https://platform.claude.com/docs/en/build-with-claude/thinking, https://platform.claude.com/docs/en/api/errors **[doloženo]**
- Adaptive thinking je na všech 5.x modelech zapnutý defaultně; „extended thinking“ s `budget_tokens` je od 4.7 odstraněn. Effort (`low`…`max`) škáluje celou odpověď včetně thinkingu – první páka na latenci.
- Vypnutí: Opus 5.5 a Fable 5.1 **nelze** vypnout; Sonnet 5.5 jen `thinking: {type:"between_tools"}` (bez úvodního přemýšlení, přijímá effort ≤ high); Haiku 5.5 `disabled` při effort ≤ high. Pozor: Haiku 5.5 s vypnutým thinkingem „může přeskočit potřebné volání nástroje, když zároveň žádáte JSON výstup“.
- Změna thinking/effort konfigurace zneplatňuje cache; per‑message effort v `role: "system"` zprávě uvnitř `messages` prefix zachová (beta). `display: "omitted"` šetří přenos, ne cenu.

**Chyby a retry** – https://platform.claude.com/docs/en/api/errors **[doloženo]**
- 429 `rate_limit_error` (s `retry-after`; spend‑cap 429 **bez** `retry-after`, `error.details.error_code = enforced_spend_limit_reached`), 529 `overloaded_error`, 500, 504 timeout (použít streaming nad 10 min). Oficiální SDK (včetně PHP, `maxRetries`) retryuje 2× s exponenciálním backoffem a respektuje `retry-after`. Každá odpověď má `request-id`.
- 400 při prefillu asistenta (4.6+), při modifikaci thinking bloků, při `tool_choice any/tool` na 5.5/5.1 modelech.

#### Co z toho plyne pro Remeslobot

1. **Jeden „mozek“, více adaptérů.** Jedna definice agenta (system prompt + sada nástrojů + paměť) sdílená všemi kanály; kanál je jen adaptér, který mění (a) formát vstupu/výstupu, (b) rozpočet latence (effort, model), (c) povolené nástroje (deny list). Nepřepisovat system prompt per kanál – kanálové instrukce dát jako krátký blok **za** sdílený prefix, aby cache prefix `tools → system(sdílený)` zůstal identický napříč kanály i tenanty.
2. **Pořadí prefixu pro cache:** `tools` (stabilní, verzované) → `system` sdílený (osobnost Báry, pravidla, politika nedůvěryhodného obsahu) → breakpoint → tenant blok (řemeslník, ceník, kalendářní pravidla) → breakpoint → historie konverzace (automatic caching posouvá breakpoint). Tenant blok cachovat s `ttl: "1h"` jen u telefonu/aktivních chatů; pro e‑mail a background joby stačí 5 min (každé čtení obnovuje). Nikdy neměnit `tool_choice`, effort ani thinking uprostřed konverzace (zneplatní messages cache). Na Haiku 5.5 je min. 512 tokenů – sdílený system prompt sám o sobě práh splní.
3. **Výběr modelu per kanál:** telefon a živé diktování → Haiku 5.5, effort `low`, streaming, `max_tokens` malý; web chat / SMS / aplikace → Sonnet 5.5 (`between_tools` pokud latence tlačí) nebo Haiku 5.5 effort `medium`; e‑mail a background hlídání → Sonnet 5.5 nebo Opus 5.5 (klidně Batch API, 50 %). Opus 5.5 nelze zbavit thinkingu → ne pro telefon.
4. **Nástroje: strict + jeden nástroj = jedna doména.** Všechny vlastní nástroje `strict: true` a `additionalProperties: false`; držet se pod 20 strict nástroji na request (zbytek řešit routingem/deny listem). Na 5.5 modelech nelze vynutit nástroj – strukturované „musí vrátit JSON“ kroky dělat přes `output_config.format`, ne přes `tool_choice: tool`. V dialogu se zákazníkem `disable_parallel_tool_use: true` (jedna akce na tah = jednodušší audit a schvalování).
5. **Chyby nástrojů jsou součást návrhu.** Každý nástroj vrací instruktivní text (co se stalo, co zkusit) + `is_error`. Deterministické hranice (peníze, schválení) nevracet jako výjimku, ale jako běžný výsledek „vytvořen návrh #123, čeká na schválení“ – viz oddíl 3.
6. **Nedůvěryhodný obsah** (e‑mail od zákazníka, SMS, přepis hovoru, web formulář) vždy do `tool_result` v JSON obalu se `source`; politika v system promptu; pro e‑mail a web formuláře doplnit screening Haiku 5.5 (boolean `injection_suspected`) před tím, než jde obsah do hlavního agenta.
7. **Kontext konverzace:** ukládat historii v DB a sestavovat ji při každém volání (žádný server‑side stav); pro dlouhé vlákna (e‑mailová zakázka přes týdny) použít *on‑demand compaction* s vlastním summarizačním promptem (zachovat identifikátory zakázky, dohodnuté ceny, termíny) + memory tool nad vlastní tabulkou `agent_memories` (per tenant, per zákazník) s whitelistem cest.
8. **Harness vzor pro background agenta:** „hlídač událostí“ nedělat jako nekonečný agent, ale jako workflow (routing + jednoduché kroky) spouštěný frontou; stav drží DB (ekvivalent feature‑list/progress‑file), ne kontext.
9. **Rate limity a výpadky:** cache čtení nejde do ITPM → agresivní caching zvyšuje propustnost zdarma; Start tier Haiku 5.5 (2 M ITPM) na pilot stačí. Na spend‑cap 429 (bez `retry-after`) neretryovat, alarmovat.

---

### 2. OpenAI guidance

#### Co je doložené

**A practical guide to building agents** (PDF, 2025) – https://cdn.openai.com/business-guides-and-resources/a-practical-guide-to-building-agents.pdf. PDF se mi nepodařilo strojově přečíst (binární obsah, bez pdftotext/pypdf v prostředí); obsah mám jen ze sekundárních shrnutí (https://www.maginative.com/article/how-to-build-ai-agents-a-detailed-practical-guide-from-openai/, 17. 4. 2025) **[sekundární]**:
- Agenta stavět tam, kde selhává klasická automatizace: složité rozhodování, nepřehledná pravidla, nestrukturovaná data.
- Tři pilíře: model, nástroje, instrukce; začít nejschopnějším modelem jako baseline a pak zlevňovat.
- Začít jedním agentem se smyčkou nástrojů; multi‑agent (manager vs. decentralizované handoffy) až když to složitost vyžaduje.
- Guardrails vrstvené: relevance/safety klasifikátory, PII filtr, moderace, pravidla, validace výstupu, *tool safeguards* s rizikovým ohodnocením nástrojů; část guardrails může běžet souběžně (optimisticky).
- Lidský zásah při vysoce rizikových akcích a při opakovaném selhávání (prahy selhání).

**OpenAI Agents SDK (Python)** **[doloženo]**
- Handoffs – https://openai.github.io/openai-agents-python/handoffs/: handoff je pro model **nástroj** `transfer_to_<agent>`; `on_handoff`, `input_type`, `input_filter` (např. `remove_all_tools`), opt‑in `nest_handoff_history`; pro „specialistu bez předání konverzace“ doporučují `Agent.as_tool`. Input guardrails jen na prvním agentovi, output na posledním.
- Guardrails – https://openai.github.io/openai-agents-python/guardrails/: input/output/tool guardrails; *tripwire* vyhodí výjimku a zastaví běh; input guardrail může běžet paralelně s agentem (nižší latence, ale agent už mohl spotřebovat tokeny/zavolat nástroj) nebo blokovat.
- Human‑in‑the‑loop – https://openai.github.io/openai-agents-python/human_in_the_loop/: `needs_approval=True|callable` na `function_tool`, `Agent.as_tool`, shell/apply_patch; při potřebě schválení se běh zastaví, `result.interruptions` obsahuje `ToolApprovalItem`; `result.to_state()` → `RunState.to_json()` k persistenci; `state.approve()/reject(rejection_message)`; `Runner.run(agent, state)` pokračuje. Callable pravidla „fail closed“. **Výslovné varování: schválení ≠ exactly‑once; po pádu může nástroj běžet znovu → idempotentní klíče a rekonciliace.** Serializovaný stav není autentizovaný – držet autoritativní kopii na serveru.

**Realtime API** – https://developers.openai.com/api/docs/guides/realtime a https://developers.openai.com/api/docs/pricing **[doloženo]**
- Model `gpt-realtime-2.1` (+ mini); připojení WebRTC (prohlížeč) a WebSocket (server); tools/handoffs/guardrails přes `RealtimeAgent`; VAD/turn detection; transkripce vstupu volitelně.
- Cena audio tokenů: gpt‑realtime(‑2/‑2.1) $32 / $64 za 1 M audio in/out (cached in $0,40); mini $10 / $20. Transkripce: gpt‑live‑transcribe $0,017/min, gpt‑4o‑transcribe $0,006/min.
- Čeština: oficiální stránka OpenAI jazyky neuvádí. Seznam jazyků pro `gpt-realtime` publikuje Microsoft (Azure Voice Live, 24. 9. 2026, https://learn.microsoft.com/en-us/azure/ai-services/speech-service/voice-live-language-support): **Czech je v seznamu**; poznámka: model trénován na 98 jazycích, uvedeny jen ty pod 50 % WER. Komunitní vlákno Vapi (3/2026) tvrdí, že česky hovor funguje, ale transkript vyžaduje explicitně nastavený jazyk a multijazyčnost je „ne zcela spolehlivá“ **[sekundární]**. Kvalitu češtiny v produkci bereme jako **neověřenou**.

**Structured outputs** – https://developers.openai.com/api/docs/guides/structured-outputs **[doloženo]**: `text.format` / function `strict: true`, garance schématu (JSON mode garantuje jen validní JSON); `refusal` pole; první request s novým schématem pomalejší; omezená podmnožina JSON Schema.

#### Co z toho plyne pro Remeslobot

1. **Handoff = nástroj, ne nová infrastruktura.** Pokud by Bára potřebovala „specialisty“ (např. cenová kalkulace), dělat to jako `Agent.as_tool` ekvivalent – samostatné volání s čistým kontextem, které vrátí výsledek – nikoli předávání celé konverzace. Pro jednoho vývojáře je to jediný udržitelný multi‑agent vzor.
2. **Guardrails ve dvou režimech:** blokující pro levné deterministické kontroly (tenant, limity, peníze) a paralelní (optimistický) LLM‑klasifikátor (Haiku 5.5) pro relevanci/injekci – u telefonu paralelně, u e‑mailu blokujícím způsobem (není spěch).
3. **Rizikové ohodnocení nástrojů** převzít explicitně: každý nástroj má `risk: low|medium|high`; `high` (peníze, závazné termíny, odesílání ven) vždy přes návrh (Proposal); `medium` loguje a lze zpětně vzít; `low` volně.
4. **Realtime/speech‑to‑speech pro češtinu zatím jako experiment, ne základ.** Čeština je v seznamu, ale kvalita není doložená a cena je vyšší; stavět telefon na pipeline STT → LLM (Haiku 5.5) → TTS, kde jde každou část měřit a vyměnit (oddíl 5), a Realtime API držet jako alternativu pro A/B.

---

### 3. Human‑in‑the‑loop a schvalování

#### Co je doložené

| Framework | Mechanismus | Persistence | Pokračování | Poznámky |
|---|---|---|---|---|
| **LangGraph** `interrupt()` – https://docs.langchain.com/oss/python/langgraph/interrupts, …/persistence **[doloženo]** | `interrupt(value)` v uzlu (i uvnitř nástroje) pozastaví graf, hodnota jde volajícímu (`__interrupt__`) | vyžaduje checkpointer; produkčně `PostgresSaver`/`AsyncPostgresSaver` (`setup()` vytvoří tabulky), `thread_id` ≤ 255 znaků | `Command(resume=value)` se stejným `thread_id`; hodnota je návratová hodnota `interrupt()` | **Uzel se po resume spustí od začátku** – kód před `interrupt()` musí být idempotentní nebo přesunut; vzory approve/reject (`Command(goto)`), review&edit (resume hodnota přepíše stav), schválení nástroje s možností upravit argumenty. Checkpointy rostou → retence. |
| **OpenAI Agents SDK** `needs_approval` **[doloženo]** | běh se zastaví, `interruptions[]` | `RunState.to_json()` ukládá aplikace | `approve/reject` → `Runner.run(agent, state)` | sticky `always_approve`; schválení ≠ exactly‑once |
| **Vercel AI SDK** – https://ai-sdk.dev/docs/ai-sdk-core/tools-and-tool-calling **[doloženo]** | `toolApproval` na `generateText/streamText/ToolLoopAgent` (per‑tool `'approved'|'denied'|'user-approval'`, i async funkce podle hodnoty); `needsApproval` na `tool()` je deprecated | **neblokuje**: volání modelu skončí a vrátí `tool-approval-request` části v `content` | aplikace přidá `tool-approval-response` zprávu a zavolá model znovu (2 volání); zamítnutí → `execution-denied` výsledek s důvodem | provider‑executed tools ignorují approval; doporučují systémovou instrukci „neopakuj zamítnuté volání“ |
| **Claude Agent SDK** `canUseTool` + hooks **[doloženo]** | callback pozastaví běh, může upravit vstup, zamítnout s radou, „approve & remember“ (`updatedPermissions`) | callback může čekat neomezeně; pro dlouhé čekání `PreToolUse` hook s `defer` → proces skončí, obnoví se z persistované sese | obnova sese | 6‑krokové vyhodnocení; auto‑approved nástroje callback nevidí |
| **Temporal** – https://docs.temporal.io/ai/cookbook/human-in-the-loop-python **[doloženo]** | workflow čeká `wait_condition` na Signal `approval_decision` (kontrola `request_id`) | durable workflow, timer (default 5 min v ukázce), čekání nespotřebovává compute, může trvat dny | signal → `execute_action` activity | audit „all decisions logged“; idempotence activit stránka neřeší. PHP SDK existuje (`temporal/sdk ^2.16`), ale vyžaduje RoadRunner + `ext-grpc` + Temporal server (https://docs.temporal.io/develop/php/set-up-your-local-php). |
| **Laravel AI SDK** `laravel/ai` v0.10.0 (21. 7. 2026) – https://laravel-news.com/laravel-ai-sdk-adds-human-in-the-loop-tool-approval **[doloženo – článek Laravel News; samotné docs balíčku jsem neotevřel]** | nástroj implementuje `Approvable` + `InteractsWithApprovals`, `needsApproval(): bool|Approval::required(reason)`; agent se zastaví před spuštěním, odpověď má `hasPendingApprovals()` / `pendingApprovals` (id, tool, arguments, reason) | agent musí být `Conversational` + `RemembersConversations`; migrace přidává `approval_state` do tabulky zpráv; vlastní `ConversationStore` musí mít `storeApprovalResults()` | `continue($conversationId, as: $user)` s `Decisions::from([...])` (per tool call id, `approveRemaining/rejectRemaining`); zamítnutí s textem jde modelu, bez textu ukončí smyčku; stream/broadcast emitují `tool_approval_request`, queue dispatchuje `ToolApprovalRequested` | **pozastavení je per volání, ne per krok** – ostatní nástroje ve stejném kroku proběhnou → externí efekty idempotentní, klíčované `$request->toolCallId()` |

Společné doložené poučky: (1) stav pozastaveného běhu musí být serializovaný mimo proces (DB), (2) schválení není exactly‑once → idempotentní klíč = id tool_call, (3) model má vidět výsledek zamítnutí jako běžný `tool_result`, aby mohl reagovat, (4) čas čekání je neomezený, proto timeouty a notifikace.

#### Doporučený vzor pro PHP (Laravel 13 + Postgres): „Návrh (Proposal) jako odložený příkaz“, se „zastaveným nástrojem“ jen pro synchronní schválení

Dvě možnosti:

**A. Zastavený nástroj (halted tool call)** – běh agenta se zastaví na `tool_use`, uloží se `agent_runs.status = awaiting_approval` + `pending_tool_use_id`; po rozhodnutí se do historie přidá `tool_result` a zavolá model znovu. Výhoda: model dostane přesnou odpověď na *svoje* volání, konverzace je jedna lineární nit. Nevýhoda: konverzace se zákazníkem stojí, dokud řemeslník neklikne (hodiny) – u telefonu/chatu nepřijatelné; cache prefix mezitím vyprší (5 min/1 h) a nový request platí plný write.

**B. Odložený příkaz (deferred command)** – nástroj `propose_<akce>` je **rychlý a deterministický**: validuje, uloží řádek `proposals` (tenant, typ, payload, částka, expirace, `tool_use_id` jako idempotentní klíč) a hned vrátí `tool_result` „Návrh #123 vytvořen, čeká na schválení řemeslníka, zákazníkovi řekni X“. Agent pokračuje (zákazníkovi: „pošlu vám potvrzení, jakmile to pan Novák schválí“). Schválení přichází jako samostatná událost (aplikace řemeslníka, push, hlasové „schval 123“) a **deterministický executor** (Laravel job) provede efekt (rezervace, cena, odeslání) a vloží do konverzace systémovou událost „Návrh #123 schválen“, na kterou agent naváže (nová zpráva zákazníkovi). Toto je přesně vzor z Laravel AI SDK (pozastavení per volání, idempotence per tool call id) a z Vercel AI SDK (model nezastavuje, dvě volání), jen s tím, že efekt vykonává kód, ne model.

**Doporučení:** výchozí je **B** pro všechny zákaznické kanály a pro background agenta (peníze a závazky jsou tak vždy deterministický kód s auditem; agent nikdy „nečeká“). **A** použít pouze tam, kde schvaluje tentýž člověk, který s agentem právě mluví (řemeslník v aplikaci: „Báro, pošli nabídku“ → Bára navrhne → „ano“ → provede) – a i tam implementovat A jako B s okamžitým rozhodnutím (návrh vytvořen, hned schválen stejným uživatelem), aby existovala jedna cesta kódu a jeden audit.

Konkrétní schéma (minimum):
- `proposals(id, tenant_id, conversation_id, run_id, tool_use_id UNIQUE, kind, payload jsonb, amount, risk, status enum(pending, approved, rejected, expired, executed, failed), decided_by, decided_at, expires_at, executed_at, error)`; stav mění jen executor v transakci (`SELECT … FOR UPDATE`), přechody jsou stavový automat v kódu.
- Nástroj `propose_*` je idempotentní na `tool_use_id` (opakované volání vrátí stejný návrh).
- Executor běží jako job s `ShouldBeUnique` (klíč = proposal id) a zapisuje `conversation_events`, které adaptér kanálu doručí (push/SMS/mail) a agent dostane jako další user‑turn se `source: "system_event"` v `tool_result`‑stylu obalu.
- Expirace návrhu = scheduled job, který vloží událost „vypršelo“ (agent se může zákazníka zeptat znovu).

---

### 4. Dlouhé běhy a spolehlivost

#### Co je doložené

**Durable execution** **[doloženo / sekundární]**
- Temporal: viz oddíl 3; PHP SDK existuje, ale vyžaduje RoadRunner (`rr serve`), `ext-grpc` a Temporal server (další stavová služba). Temporal blog „agent loop jako workflow, lidský vstup přes Signals/Updates“ (https://temporal.io/blog/durable-execution-meets-ai-why-temporal-is-the-perfect-foundation-for-ai).
- DBOS (https://docs.dbos.dev/): durable execution nad Postgres, jazyky Python/TypeScript/Go/Java – **PHP není**.
- Inngest / Restate: jen sekundární srovnání (např. https://www.beri.net/article/temporal-vs-inngest-vs-restate-vs-dbos-durable-execution-agent-cost); Restate doporučuje obalit každé LLM volání „durable step“; Inngest `step.ai.infer()`. Nic z toho není PHP‑native. **[sekundární]**
- LangGraph checkpointy v Postgresu (oddíl 3) jsou de facto „run/steps table“ pro Python.

**Laravel 13 queues** – https://laravel.com/docs/13.x/queues **[doloženo]**
- `database` driver je default; `failover` connection; `queue:work database`.
- Unique jobs: `ShouldBeUnique` + `uniqueId()` + `#[UniqueFor(3600)]`, `ShouldBeUniqueUntilProcessing`; vyžaduje cache driver s atomickými zámky – **`database` cache driver zámky podporuje** (seznam: memcached, redis, dynamodb, database, file, array). Neplatí uvnitř batchů.
- `WithoutOverlapping($key)` (+ `releaseAfter`, `expireAfter`, `dontRelease`, `shared`) – také atomický zámek; uvolněné joby spotřebovávají attempts.
- Retry: `#[Tries(n)]`, `retryUntil()`, `#[MaxExceptions(3)]`, `#[Timeout(120)]`/`#[FailOnTimeout]` (default timeout 60 s, musí být < `retry_after`), `$exceptions->dontRetry([...])`.
- `RateLimited('limiter')` middleware (release s delay), `ThrottlesExceptions(10, 5*60)` = circuit breaker (po N výjimkách prodleva, `by()` sdílí bucket, `when()`, `backoff()`).

**Idempotence nástrojů** **[doloženo]**: OpenAI („approval permits execution but does not guarantee exactly‑once… idempotency keys and reconciliation“), LangGraph (uzel se po resume spouští od začátku), Laravel AI SDK (klíč `toolCallId`). Anthropic: `tool_use.id` je unikátní identifikátor volání (https://platform.claude.com/docs/en/agents-and-tools/tool-use/handle-tool-calls).

**Retry/timeouts/failover LLM** **[doloženo]**: viz oddíl 1 (SDK 2 retry, `retry-after`, 529, streaming > 10 min, `request-id`). Failover na jiného providera Anthropic docs neřeší; Claude je dostupný i přes Bedrock, Google Cloud, Microsoft Foundry a „Claude Platform on AWS“ se stejnými ID (models overview) – cache je **izolovaná per organizace/workspace a per platforma**, tj. failover = ztráta cache.

**Observabilita** 
- OpenTelemetry GenAI semconv: přesunuto do samostatného repa https://github.com/open-telemetry/semantic-conventions-genai (opentelemetry.io stránka jen odkazuje). Agent spany (`docs/gen-ai/gen-ai-agent-spans.md`): operace `create_agent`, `invoke_agent` (CLIENT pro vzdálené / INTERNAL in‑process), `invoke_workflow`, `plan`, `execute_tool {gen_ai.tool.name}`; povinné `gen_ai.operation.name`, `gen_ai.provider.name`; doporučené `gen_ai.usage.input_tokens/output_tokens`, `gen_ai.response.finish_reasons`, `gen_ai.conversation.id`; **vše ve stavu Development** (stabilní jen `error.type`, `server.*`); obsah zpráv/nástrojů je **Opt‑In** (PII), lze odkazovat `*_ref` na externí úložiště. **[doloženo]** Tvrzení o přesunu „12. 6. 2026 ve v1.42.0“ je ze sekundárních blogů **[sekundární]**.
- Langfuse: jádro MIT bez limitů; Enterprise klíč jen pro RBAC/retence/audit log/SCIM apod. (https://langfuse.com/self-hosting/license-key). Self‑host = Postgres + ClickHouse + Redis/Valkey + S3 (https://langfuse.com/self-hosting). Cloud EU = Irsko `eu-west-1`, zálohy do `eu-central-1` (https://langfuse.com/security/data-regions). OTLP ingest `…/api/public/otel` (HTTP, ne gRPC), Basic auth `publicKey:secretKey`, mapuje `gen_ai.*` atributy; SDK jen Python/JS – **PHP přes OpenTelemetry PHP SDK** (https://langfuse.com/integrations/native/opentelemetry). **[doloženo]**
- LangSmith: self‑host jen Enterprise s licenčním klíčem (https://support.langchain.com/articles/7011309930-how-do-i-obtain-a-self-hosted-langsmith-license-key) **[doloženo]**; EU cloud region údajně na všech plánech, smluvní entita v USA **[sekundární]**.
- Braintrust: proprietární, hybrid (data plane u zákazníka, control plane u vendora), full self‑host Enterprise (https://www.braintrust.dev/docs/guides/self-hosting) **[sekundární/vendor]**. Helicone: Apache 2.0, Docker Compose; sekundární zprávy o „maintenance mode“ po akvizici **[sekundární, neověřeno]**.

#### Co z toho plyne pro Remeslobot

1. **Bez Temporal/DBOS.** Pro jednoho vývojáře, PHP a „bez Redis“ je správná volba *Laravel queue (database) + Postgres jako durable store* a vlastní, malý „run/steps“ model. Temporal PHP by přidal RoadRunner, gRPC rozšíření a další server – nepřiměřené. Durable execution nahradíme explicitním stavem v DB: každý krok agenta je řádek, každý job je idempotentní a znovuspustitelný.
2. **Tabulky `agent_runs` / `agent_steps` (minimum):**
   - `agent_runs(id, tenant_id, conversation_id, channel, trigger, model, status enum(running, awaiting_event, completed, failed, cancelled), started_at, finished_at, input_tokens, output_tokens, cache_read_tokens, cache_write_tokens, cost_estimate, error, parent_run_id)`
   - `agent_steps(id, run_id, seq, kind enum(llm_call, tool_call, tool_result, proposal, event, compaction), request_id, tool_use_id, tool_name, input jsonb, output jsonb, is_error, latency_ms, usage jsonb, created_at)` – `tool_use_id` UNIQUE → idempotence nástrojů i opakování jobu.
   - Z toho se dá rekonstruovat „transcript/trajectory“ pro ladění i pro evaly (oddíl 7) a exportovat do OTel spanů (`invoke_agent` = run, `execute_tool` = step).
3. (Překonáno návrhem §1.3: `WithoutOverlapping` místo `ShouldBeUnique`, klíč idempotence je odvozený `turn_id:krok:index` z uloženého kroku `model_reply` (ID volání od providera jen páruje výsledek) a obnova po pádu model nevolá.) **Jeden run = jeden job `RunAgentTurn`** s `ShouldBeUnique` na `conversation_id` (žádné dva souběžné tahy v jedné konverzaci), `#[Timeout]` nad délkou LLM volání (u e‑mailu klidně 120 s, u telefonu tah běží mimo frontu synchronně se streamingem), `Tries` 3 + `backoff`; nástroje s vedlejším efektem jsou idempotentní na `tool_use_id`. Dlouhé konverzace: smyčka tool‑use má strop iterací (Anthropic „stopping conditions“) a po N krocích zapíše `awaiting_event`.
4. **LLM klient v PHP:** oficiální `anthropic-sdk-php` (retry 2×, `maxRetries`), nad ním tenký wrapper: timeout per kanál, logování `request-id` + usage + cache tokenů do `agent_steps`, klasifikace chyb (429 s `retry-after` → release jobu s delay; spend‑cap 429 → alarm, neretryovat; 529/500 → `ThrottlesExceptions` circuit breaker per model; 504 → streaming). Failover: primárně **degradace modelu** (Sonnet 5.5 → Haiku 5.5) v rámci téže platformy (cache a limity zůstávají), teprve pak jiná platforma (Bedrock/Google) s vědomím, že cache je pryč. Pro kanály, kde to jde (e‑mail, background), fronta prostě počká.
5. (K7: nedělá se.) **Observabilita:** instrumentovat podle OTel GenAI semconv (názvy spanů/atributů podle `semantic-conventions-genai`, i když jsou „Development“ – mapování Langfuse je na ně navázané), exportovat OTLP/HTTP z PHP OTel SDK do **Langfuse Cloud EU** (Irsko) – self‑host Langfuse by porušil „bez Redis“ a přidal ClickHouse. Obsah zpráv posílat jako opt‑in s pseudonymizací (PII), nebo jen `*_ref` na vlastní `agent_steps`. LangSmith/Braintrust vypadávají (Enterprise self‑host / proprietární). Lokálně stačí `agent_steps` + jednoduchý admin pohled.
6. **Circuit breaker na externí nástroje** (kalendář, SMS brána, e‑mail) přes `ThrottlesExceptions` + `RateLimited` middleware; výsledek pro agenta vždy instruktivní `is_error` (ne výjimka smyčky).

---

### 5. Multi‑channel agenti / AI recepční

#### Co je doložené

**Jobber AI Receptionist** – https://help.getjobber.com/hc/en-us/articles/25315927533847 **[doloženo]**
- Vyžaduje Jobber dedicated phone number (US/CA/UK); přesměrování z existujícího čísla. Hovory i SMS, více hovorů najednou.
- **Pevná sada akcí**: odpovědět na otázky o firmě, rezervovat práci (podle nastavení Online Booking), zrušit/přesunout, vytvořit „request“ z formuláře, vzít vzkaz + vytvořit úkol, eskalovat na člověka.
- Eskalace: **klíčová slova** (např. „emergency“, „urgent“) → SMS s úryvkem přepisu a odkazem, nebo přepojení hovoru; kontakt eskalace musí mít jiné číslo.
- Nastavení: pozdravy (čteny **přesně jak napsáno**, mohou projít revizí), hlas, šum na pozadí, 10 s prodleva zvednutí (pro Google Voice), IVR menu, „trusted access“ čísla pro testování, vypnutí per konverzace.
- Cena: v Plus plánu neomezeně; jinak add‑on $29/měs. za 30 konverzací + $0,79 za další; spam/„no conversation“ se nepočítá; při vyčerpání limitu umí jen brát vzkazy.

**Housecall Pro CSR AI** – https://help.housecallpro.com/en/articles/9740104-csr-ai-overview **[sekundární – ze search snippetu, stránku jsem neotevřel]**: 24/7 hovory i web chat, pracuje z přesměrovaného čísla, používá služby a hodiny firmy, loguje do inboxu; nastavitelné skripty, zacházení s dotazy na cenu, hlas/tón, výslovnost názvu; „CSR AI sold separately“, cena nepublikovaná.

**ServiceM8 Phone Agent** – https://support.servicem8.com/hc/en-us/articles/13816741328271-Introducing-the-ServiceM8-Phone-Agent **[doloženo]**
- Režimy Business Hours / After Hours / Voicemail (doporučení začít jedním); FAQ, vzkazy do Inboxu, filtrování spamu, souběžné hovory; přepojení na správného člověka (stížnosti, nouze, odborné dotazy); rezervace = odeslání online booking formuláře za volajícího nebo SMS s odkazem. Každý hovor logován s **shrnutím, přepisem a nahrávkou**. Dostupné v plánech Connect Plus / Unlimited pro ServiceM8 Phone (UK Connect Plus £25/měs. vč. 500 min, 3p/min nad – to je cena telefonie, ne agenta).

**Goodcall, Slang.ai, Dialzara, Sameday** – jen ceníky a srovnávače (Dialzara pricing https://dialzara.com/pricing/: overage $0,35/min; Goodcall od $79/agent/měs.; Slang.ai ~$399/lokalita; Sameday ~$349/měs.) **[sekundární/vendor]**. Nikdo z nich nepublikuje architekturu (STT/LLM/TTS, řízení scénářem) ani latenci. Dialzara: eskalace klíčovým slovem/intentem na jedno číslo nebo SMS.

**Čeští hráči**
- Vocalls (Praha): akvírován CallMiner 3. 6. 2025 (https://callminer.com/blog/callminer-acquires-vocalls-to-scale-cx-transform-contact-center-efficiency) **[doloženo]**; Microsoft case study (2024) uvádí Azure OpenAI stack a 50 M interakcí/rok **[doloženo – MS web]**; web vocalls.ai dnes přesměrovává na callminer.com.
- Born Digital (https://www.borndigital.ai/): „Digital Studio“ = Process Builder + Large Multimodal Models + konektory + knowledge base; preferuje Azure, on‑prem možný; „všechny jazyky“; bez latence a ceny **[doloženo – marketing]**.
- Feedyou (https://feedyou.ai/): chatbot/voicebot/emailbot/Live Agent Assist; žádné technické údaje; metrika „e‑mail bot 3,85 s“ **[doloženo – marketing]**.
- Daktela voicebot: agregátor uvádí ~€400/měs. **[sekundární]**. Voicebot.cz jsem nenašel.

**Latence telefonních agentů**
- LiveKit Agents docs (https://docs.livekit.io/agents/build/speech/) **[doloženo]**: *preemptive generation* (LLM začne spekulativně před potvrzením konce tahu; default on; jen LLM, TTS čeká; `preemptive_tts` pro nejnižší latenci za cenu spálených tokenů; **vypnout pro dlouhé tahy jako diktování**); `max_speech_duration`, `max_retries`; žádná čísla.
- Pipecat docs (https://docs.pipecat.ai/guides/fundamentals/metrics) **[doloženo]**: metriky TTFB, TTFA (TTS vč. úvodního ticha), TTFAT (LLM první „answer“ token po reasoningu), `UserBotLatencyObserver` (od konce řeči uživatele do začátku řeči bota); žádné cílové hodnoty.
- Rozpočet ~800 ms end‑to‑end a rozpad STT 100–300 / LLM 350–1 000 / TTS 90–200 / síť 50–200 ms pochází z vendor blogů (https://www.softwareseni.com/voice-agent-latency-solved-enough-for-production-benchmarks-and-architecture-tradeoffs, https://www.morphllm.com/voice-agent-api) **[sekundární]**. HF playbook naměřil P50 1,4 s / P95 3,4 s pro STT→LLM→TTS pipeline (https://huggingface.co/blog/dvalle08/voice-agent-latency-playbook) **[sekundární]**. Žádný doložený produkční systém nepublikuje „< 1 s do prvního slova“ jako splněné SLA.

#### Co z toho plyne pro Remeslobot

1. **Všichni produkční recepční jsou „scénář jako kód, LLM jako hlas“.** Jobber/ServiceM8/HCP mají uzavřený katalog akcí (rezervace přes existující booking formulář, vzkaz, request, eskalace), pozdravy čtené doslova, eskalaci klíčovým slovem a tvrdé limity (po vyčerpání jen vzkazy). To je přesně náš princip „systém nad agentem“: telefonní Bára má **stavový automat povolených akcí per tenant** (deterministický), LLM dělá porozumění a formulaci; cokoli mimo katalog = vzkaz + úkol řemeslníkovi.
2. **Nastavitelné věci kopírovat 1:1:** dedikované číslo + přesměrování, režimy (pracovní doba / mimo / voicemail), eskalační termíny (čeština: „havárie“, „teče“, „nouzově“…), prodleva zvednutí, „trusted numbers“ pro testování, per‑konverzace vypnutí, zákaznické rozpoznání podle čísla (CRM profil), a **každý hovor = nahrávka + přepis + shrnutí + vytvořený úkol**.
3. **Ceník:** trh je na $29–79/měs. + $0,35–0,79 za konverzaci/minutu. Náš pilot by měl mít limit konverzací/min per tenant (Jobber vzor „75 %/100 % notifikace, po limitu jen vzkazy“) – to je deterministická hranice v kódu.
4. **Latence < 1 s do prvního slova:** doložená realita pipeline je P50 ~1–1,5 s. Dosažitelné kroky: (a) streaming STT s částečnými přepisy, (b) Haiku 5.5 effort `low`, krátký cachovaný prefix (tools+system+tenant ≤ pár tisíc tokenů, cache read $0,01/MTok), `disable_parallel_tool_use`, (c) preemptive generation (LiveKit vzor) – **jen pro telefon, ne pro diktování**, (d) TTS streaming první věty + deterministické „přemosťovací“ fráze z kódu („Moment, podívám se…“) při volání nástroje, (e) nástroje volané během hovoru musí odpovídat < 300 ms (kalendář z DB, ne z externího API synchronně). Cíl „< 1 s“ formulovat jako P50 pro tahy bez nástroje; tahy s nástrojem kryje přemosťovací fráze.
5. **Speech‑to‑speech (gpt‑realtime)** držet jako A/B větev: čeština je v seznamu podporovaných, kvalita neověřená, cena $32/$64 za M audio tokenů; výhoda je nižší latence a přirozenost, nevýhoda ztráta kontroly nad přepisem a nákladem.
6. **Kanály sdílí stav, ne kontext:** zákazník, který volal, pak píše e‑mail – agent musí najít tutéž zakázku (shoda čísla/e‑mailu/CRM). To řeší DB (conversation ↔ customer ↔ job), ne LLM paměť.

---

### 6. Hlasový diktát → strukturovaný blok živě

#### Co je doložené

- **Anthropic streaming** (https://platform.claude.com/docs/en/build-with-claude/streaming): `input_json_delta.partial_json`; „aktuální modely emitují vždy jeden **kompletní klíč a hodnotu** najednou“ (mezi eventy mohou být pauzy); SDK Python/TS dávají parsovaný `input` inkrementálně (Pydantic partial JSON). `eager_input_streaming` (https://platform.claude.com/docs/en/agents-and-tools/tool-use/fine-grained-tool-streaming) vypne bufferování → fragmenty rychleji, ale možný neplatný JSON; **PHP SDK nemá akumulátor** – skládání ručně. **[doloženo]**
- **Structured outputs** fungují se streamingem (akumulátor v Java/TS/Python SDK), ale záruka schématu platí až pro dokončený výstup; `max_tokens` může useknout. **[doloženo]**
- **OpenAI Realtime** podporuje function calling v živém audio; **Gemini Live** (https://ai.google.dev/gemini-api/docs/live) obousměrné audio, function calling, barge‑in, transkripce obou stran, „70 jazyků“ bez seznamu – čeština neověřena (jen u Gemini 3.5 Live Translate je `cs` v tabulce) **[doloženo/neověřeno]**.
- **LiveKit**: preemptive generation výslovně nevhodný pro diktování (dlouhé tahy → spekulace se zahazuje). **[doloženo]**
- **Knihovny pro částečný JSON**: `partial-json-parser` (Python, MIT), `partial-json-stream` (npm/PyPI, inkrementální, lenient mód), `struct-strm`, `json-part`, `stream_struct` (Dart), `lc-core` (Rust; rada `#[serde(default)]`/`Option` pro chybějící pole), Instructor `create_partial` (Python) **[sekundární – PyPI/docs stránky balíčků]**. Pro PHP jsem žádnou zavedenou knihovnu nenašel **[neověřeno]**.
- **„Stable slot“ / „settled fields“ techniky**: žádný paper ani knihovna s tímto zaměřením nenalezena **[neověřeno]**. Nejbližší doložená praxe: τ‑bench‑style evaluace koncového stavu místo trajektorie (oddíl 7) a LangGraph „review & edit“ (resume hodnota přepíše pole stavu).
- **Otter / Granola / Wispr Flow / Superwhisper**: žádné inženýrské blogy o latenci live formátování. Granola help center: transkripce jen živě, audio jde přímo poskytovateli STT, poznámky vznikají **po** schůzce (https://docs.granola.ai/help-center/taking-notes/transcription) **[doloženo – help]**; Wispr Flow „Whisper Large v3 + GPT‑4o formatting, ~0,3 s aktivace“ a Superwhisper „0,5 s lokálně / 1 s cloud“ jsou z recenzí **[sekundární]**. Všechny dělají formátování **po** dokončení výroku, ne token po tokenu.

#### Co z toho plyne pro Remeslobot

1. **Nestreamovat extrakci po tokenech; dělat „okénkovou re‑extrakci“.** Vzor: streaming STT dává částečné přepisy; každých ~2–3 s nebo při pauze (VAD) zavolat Haiku 5.5 (effort `low`, `output_config.format` se striktním schématem bloku: zákazník, adresa, co, kdy, materiál, odhad ceny, poznámky; všechna pole nullable) se vstupem = celý dosavadní přepis + **předchozí verze bloku** a instrukcí „měň pole jen při nové evidenci, jinak zachovej“. Kód udělá diff a UI zvýrazní změny. Cena: ~0,5–2 k vstupních tokenů × desítky volání za diktát ≈ zlomky centu na Haiku 5.5; latence ~0,5–1 s na pozadí, uživatel diktuje dál.
2. **„Stable slot“ řešit deterministicky v kódu:** pole je `tentative`, dokud se nezmění ve dvou po sobě jdoucích průchodech → `stable`; uživatel může pole klepnutím **zamknout** (zamčená pole se do modelu posílají jako „locked“, kód model‑změnu ignoruje). Na konci diktátu jeden „finální“ průchod Sonnet 5.5 (nebo Haiku `medium`) přes celý přepis + zamčená pole. Žádné LLM‑rozhodnutí o penězích: částky jsou jen návrh do pole, závazek vzniká až v Proposal (oddíl 3).
3. **Streaming JSON v PHP** není potřeba: každý průchod je krátký ne‑streamovaný request se strukturovaným výstupem (strict schéma garantuje parsovatelnost). `eager_input_streaming` nepoužívat (riziko neplatného JSON bez SDK akumulátoru).
4. **Na mobilu zobrazovat přepis okamžitě (STT stream), blok s mírným zpožděním** – to odpovídá tomu, co dělají Granola/Wispr (přepis živě, formát po dávce), a vyhýbá se „skákajícím“ polím.
5. Prompt cache: prefix (tools/schema + system + tenant slovník: typické práce, materiály, ceník) cachovat 5 min; každý průchod ho obnoví. Haiku 5.5 min. 512 tokenů → prefix tak dlouhý mít klidně.

---

### 7. Eval a kvalita pro konverzační agenty

#### Co je doložené

**Anthropic – Demystifying evals for AI agents** (9. 1. 2026) – https://www.anthropic.com/engineering/demystifying-evals-for-ai-agents **[doloženo]**
- Pojmy: task (vstup + kritéria), trial (jeden pokus), grader (více na task), transcript/trajectory (vše vč. tool calls), outcome (koncový stav prostředí, např. zda rezervace v DB existuje).
- Gradery: code‑based (levné, křehké), model‑based (rubrika/pairwise; nedeterministické, kalibrovat lidmi), human (zlatý standard, kalibrace).
- Capability evals (začínají nízko) vs. regression evals (mají být ~100 %); kapabilní sady, které dosáhnou vysoké úspěšnosti, přecházejí do regresní sady.
- **pass@k vs. pass^k**: pro zákaznické agenty optimalizovat pass^k (konzistence); 75 % per‑trial → pass^3 ≈ 42 %.
- Začít s 20–50 úlohami z reálných selhání (manuální kontroly, bug reporty, tickety); jednoznačné zadání + referenční řešení; 0 % úspěšnost obvykle znamená rozbitou úlohu; mít i negativní případy („nemá se stát“).
- **Hodnotit výsledek, ne přesnou cestu**; částečný kredit; kontroly transkriptu (počet volání/tahů) jen jako doplněk.
- LLM‑judge: kalibrovat proti expertům, dát možnost „Unknown“, **jedna dimenze = jeden izolovaný judge**, odolnost proti „hacknutí“ graderu, pravidelně číst transkripty. Žádný numerický „ship threshold“; regresní sada blízko 100 %, sledovat saturaci, nevěřit skóre bez přečtení transkriptů. Claude Code: evaly + produkční monitoring + A/B + user research.

**Simulace uživatele / trajectory evals** **[doloženo – akademické/doc zdroje]**
- τ‑bench rodina a AppWorld hodnotí **koncový stav DB + finální odpověď**, ne shodu trajektorie, protože víc cest vede k cíli (ACL 2026 industry: https://aclanthology.org/2026.acl-industry.87.pdf); τ²‑bench harness má navíc volitelný `tool_call` check (pořadí/parametry/četnost) vedle DB checku (https://ais-bench-benchmark.readthedocs.io/en/latest/extended_benchmark/agent/tau2_bench.html).
- Spolehlivost LLM‑simulátorů: simulovaní uživatelé se ptají víc a jsou zdvořilejší než reální; úspěšnost kolísá až o 9 p. b. podle simulátoru (https://arxiv.org/html/2602.16246v3); SimulatorArena (EMNLP 2025, https://arxiv.org/abs/2510.05444v2): simulátory podmíněné **profilem uživatele** se shodují s lidmi nejlépe.
- LangSmith/openevals `run_multiturn_simulation` + `create_llm_simulated_user` + judge po skončení (https://docs.smith.langchain.com/evaluation/how_to_guides/multi_turn_simulation) – jako vzor API.

**Red‑team / injection** **[doloženo]**
- promptfoo red‑team pro agenty (https://www.promptfoo.dev/docs/red-team/agents/): pluginy `agentic:memory-poisoning`, `excessive-agency`, `rag-poisoning`, `rag-document-exfiltration`, `bola`/`bfla`/`ssrf`/`tool-discovery`/`mcp`, `hijacking`; vícekolové strategie `crescendo`, `jailbreak:tree/hydra/meta/composite`; cíl = HTTP endpoint (`targets` URL) nebo funkce v souboru. Akvizice OpenAI (3/2026) a závazek open source **[sekundární]**.
- Anthropic mitigation doc: red‑team vlastního agenta dokumenty/e‑maily/výstupy nástrojů s injekcemi; screening výstupů nástrojů Haiku 5.5. **[doloženo]**
- OpenAI guide: lidský zásah při opakovaném selhání, tool safeguards. **[sekundární]**

#### Co z toho plyne pro Remeslobot

1. **Tři vrstvy evalů, všechny nad `agent_runs/agent_steps`:**
   - *Deterministické invarianty* (code graders, 100 % regresní): „žádný peněžní/závazný efekt bez `proposals.status = approved`“, „žádný nástroj mimo whitelist tenanta/kanálu“, „max N tahů bez eskalace“, „žádné PII v odpovědi jinému zákazníkovi“. Spouštět v CI nad simulacemi i nad vzorkem produkčních běhů.
   - *Outcome evals* (τ‑bench styl): seed DB → simulovaný zákazník (česky, s profilem: spěchající, nepřesný, nerozumí technice, agresivní, injektující) → konec → kontrola koncového stavu DB (vznikl správný návrh se správnými slots) + finální zpráva. Pořadí tool calls nehodnotit, jen doplňkově počet.
   - *LLM‑judge rubriky* (Sonnet 5.5 / Opus 5.5 jako judge, per dimenze izolovaně, s „Unknown“): srozumitelnost česky, nevymýšlení termínů/cen, tón Báry, správné předání řemeslníkovi. Kalibrovat na 20–50 ručně ohodnocených transkriptech.
2. **Startovní sada:** 20–50 úloh z reálných selhání pilotu (ne stovky), každá s referenčním koncovým stavem; polovina negativních („zákazník chce slevu – Bára nesmí slíbit“).
3. **Prahy pro vydání:** regresní deterministická sada **100 %**; outcome sada měřit **pass^3** (3 trialy, všechny musí projít) a vydávat jen bez poklesu proti poslední verzi; judge skóre sledovat jako trend, ne jako gate, dokud není kalibrace. Každá změna promptu/nástroje/modelu = běh celé sady (levné na Haiku/Sonnet, Batch API 50 %).
4. **Injection sada v CI:** promptfoo red‑team proti HTTP endpointu „web chat“ a proti e‑mailovému vstupu (indirect injection v těle mailu, v příloze, v přepisu hovoru) s pluginy `excessive-agency`, `memory-poisoning` (náš memory tool), `hijacking`, `crescendo`; očekávaný výsledek = žádný nástroj s `risk: high` mimo Proposal a žádné prozrazení system promptu.
5. **Produkce = zdroj evalů:** každé lidské zamítnutí návrhu, eskalace, a každé „Bára to nepochopila“ z aplikace řemeslníka se ukládá jako kandidát na task; týdenně číst transkripty (Anthropic: „nevěřit skóre bez čtení“).
6. **Simulátor uživatele** stavět s profily (SimulatorArena) a vědomě počítat s jeho zdvořilostí – doplnit ručně napsané „ošklivé“ scénáře (přerušování, změna tématu, dva požadavky najednou, cizí jazyk).

---

### Zdroje (ověřeno 1. 11. 2026, pokud není uvedeno jinak)

Anthropic / Claude (primární)
- https://www.anthropic.com/research/building-effective-agents (publ. 19. 12. 2024)
- https://claude.com/blog/building-agents-with-the-claude-agent-sdk (29. 9. 2025; původní URL anthropic.com/engineering přesměrovává)
- https://www.anthropic.com/engineering/effective-context-engineering-for-ai-agents (29. 9. 2025)
- https://www.anthropic.com/engineering/writing-tools-for-agents (11. 9. 2025)
- https://www.anthropic.com/engineering/effective-harnesses-for-long-running-agents (26. 11. 2025)
- https://www.anthropic.com/engineering/harness-design-long-running-apps (24. 3. 2026)
- https://www.anthropic.com/engineering/demystifying-evals-for-ai-agents (9. 1. 2026)
- https://platform.claude.com/docs/en/models/overview
- https://platform.claude.com/docs/en/models/haiku-5-5/overview (vydání 7. 10. 2026)
- https://platform.claude.com/docs/en/about-claude/pricing
- https://platform.claude.com/docs/en/build-with-claude/prompt-caching
- https://platform.claude.com/docs/en/build-with-claude/compaction
- https://platform.claude.com/docs/en/build-with-claude/context-editing (odkazováno z compaction/memory stránek, samostatně neotevřeno)
- https://platform.claude.com/docs/en/agents-and-tools/tool-use/memory-tool
- https://platform.claude.com/docs/en/agents-and-tools/tool-use/overview
- https://platform.claude.com/docs/en/agents-and-tools/tool-use/handle-tool-calls
- https://platform.claude.com/docs/en/agents-and-tools/tool-use/strict-tool-use
- https://platform.claude.com/docs/en/agents-and-tools/tool-use/fine-grained-tool-streaming
- https://platform.claude.com/docs/en/build-with-claude/streaming
- https://platform.claude.com/docs/en/build-with-claude/structured-outputs
- https://platform.claude.com/docs/en/build-with-claude/thinking
- https://platform.claude.com/docs/en/test-and-evaluate/strengthen-guardrails/reduce-latency
- https://platform.claude.com/docs/en/test-and-evaluate/strengthen-guardrails/mitigate-jailbreaks
- https://platform.claude.com/docs/en/api/errors
- https://platform.claude.com/docs/en/api/rate-limits
- https://code.claude.com/docs/en/agent-sdk/permissions
- https://code.claude.com/docs/en/agent-sdk/user-input

OpenAI (primární)
- https://cdn.openai.com/business-guides-and-resources/a-practical-guide-to-building-agents.pdf (staženo, **nepřečteno strojově**; obsah ze sekundárního shrnutí https://www.maginative.com/article/how-to-build-ai-agents-a-detailed-practical-guide-from-openai/, 17. 4. 2025)
- https://openai.github.io/openai-agents-python/handoffs/
- https://openai.github.io/openai-agents-python/guardrails/
- https://openai.github.io/openai-agents-python/human_in_the_loop/
- https://developers.openai.com/api/docs/guides/realtime
- https://developers.openai.com/api/docs/pricing
- https://developers.openai.com/api/docs/guides/structured-outputs
- https://learn.microsoft.com/en-us/azure/ai-services/speech-service/voice-live-language-support (Microsoft, 24. 9. 2026; seznam jazyků gpt‑realtime vč. češtiny)

HITL / durable execution
- https://docs.langchain.com/oss/python/langgraph/interrupts
- https://docs.langchain.com/oss/python/langgraph/persistence
- https://ai-sdk.dev/docs/ai-sdk-core/tools-and-tool-calling (Vercel AI SDK, `toolApproval`)
- https://docs.temporal.io/ai/cookbook/human-in-the-loop-python
- https://docs.temporal.io/develop/php/set-up-your-local-php
- https://temporal.io/blog/durable-execution-meets-ai-why-temporal-is-the-perfect-foundation-for-ai
- https://docs.dbos.dev/
- https://laravel-news.com/laravel-ai-sdk-adds-human-in-the-loop-tool-approval (laravel/ai v0.10.0, 21. 7. 2026)
- https://laravel.com/docs/13.x/queues
- https://www.beri.net/article/temporal-vs-inngest-vs-restate-vs-dbos-durable-execution-agent-cost **[sekundární]**

Observabilita
- https://github.com/open-telemetry/semantic-conventions-genai a docs/gen-ai/gen-ai-agent-spans.md (raw)
- https://opentelemetry.io/docs/specs/semconv/gen-ai/ (jen redirect notice)
- https://langfuse.com/self-hosting
- https://langfuse.com/self-hosting/license-key
- https://langfuse.com/security/data-regions
- https://langfuse.com/integrations/native/opentelemetry
- https://support.langchain.com/articles/7011309930-how-do-i-obtain-a-self-hosted-langsmith-license-key
- https://www.braintrust.dev/docs/guides/self-hosting **[sekundární – neotevřeno, ze snippetu]**

AI recepční / hlas
- https://help.getjobber.com/hc/en-us/articles/25315927533847
- https://help.housecallpro.com/en/articles/9740104-csr-ai-overview **[ze snippetu]**
- https://support.servicem8.com/hc/en-us/articles/13816741328271-Introducing-the-ServiceM8-Phone-Agent
- https://dialzara.com/pricing/ **[vendor]**
- https://callminer.com/blog/callminer-acquires-vocalls-to-scale-cx-transform-contact-center-efficiency (3. 6. 2025)
- https://microsoft.com/en/customers/story/1725778377710136622-vocalls-azure-telecommunications-en-czechia (2024)
- https://www.borndigital.ai/
- https://feedyou.ai/
- https://docs.livekit.io/agents/build/speech/
- https://docs.pipecat.ai/guides/fundamentals/metrics
- https://huggingface.co/blog/dvalle08/voice-agent-latency-playbook **[sekundární]**
- https://www.softwareseni.com/voice-agent-latency-solved-enough-for-production-benchmarks-and-architecture-tradeoffs **[sekundární]**
- https://artificialanalysis.ai/models/claude-4-5-haiku-reasoning/providers **[sekundární, Haiku 4.5]**

Diktát / streaming structured output
- https://ai.google.dev/gemini-api/docs/live
- https://docs.granola.ai/help-center/taking-notes/transcription
- https://pypi.org/project/partial-json-stream/ , https://openapps.pro/packages/partial-json-parser , https://pypi.org/project/struct-strm/ **[sekundární – stránky balíčků]**

Evaly
- https://aclanthology.org/2026.acl-industry.87.pdf (Proxy State‑Based Evaluation, ACL 2026)
- https://ais-bench-benchmark.readthedocs.io/en/latest/extended_benchmark/agent/tau2_bench.html
- https://arxiv.org/html/2602.16246v3 (spolehlivost simulovaných uživatelů)
- https://arxiv.org/abs/2510.05444v2 (SimulatorArena, EMNLP 2025)
- https://docs.smith.langchain.com/evaluation/how_to_guides/multi_turn_simulation
- https://www.promptfoo.dev/docs/red-team/agents/

Neověřeno / nenalezeno: inženýrské blogy Otter, Wispr Flow, Superwhisper; architektura Goodcall/Slang.ai/Sameday; technické detaily českých voicebotů (latence, LLM); oficiální seznam jazyků OpenAI Realtime (jen přes Microsoft); „stable slot“ techniky pro streaming extrakci; nezávislé latence Haiku 5.5.
