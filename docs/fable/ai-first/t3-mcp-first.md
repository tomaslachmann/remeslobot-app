# T3: Doména jako MCP server od prvního dne

*Fable, 30. 10. 2026. Technický návrh k grillingu, ne rozhodnutí. Vstupy: `zadani.md`, `zadani-technicke.md`, `navrh.md`, ADR 0001–0009 a návrhy 0010–0021, `CONTEXT.md`, `rozhodnuti.md`, research 01–02, audit (sekce AI). Verze a ceny ověřené 30. 10. 2026 v primárních zdrojích (modelcontextprotocol.io, Packagist, laravel.com/docs/13.x, platform.claude.com, support.claude.com, developers.openai.com, docs.mistral.ai). Co jsem ověřit nedokázal, je označené **(neověřeno)**.*

## Shrnutí

- **„MCP-first“ znamená registr-first.** Jediný registr nástrojů vzniká z doménových akcí (ADR 0013) a jeho kanonický tvar je MCP `tools/list` (název, JSON schema, anotace `readOnlyHint`…). Tenhle registr má **dva adaptéry**: in-process pro vlastního asistenta (`laravel/ai`) a Streamable HTTP endpoint (`laravel/mcp`) pro cizí klienty (řemeslníkův Claude nebo ChatGPT, budoucí e-mailový agent).
- **Interní volání nejdou přes protokol.** Spike: režie JSON-RPC po loopbacku je 0,09 ms p50 / 0,8 ms p99, tedy zanedbatelná proti 1–4 s modelu. Důvod pro in-process je jiný: php-fpm volající sám sebe drží dva FPM sloty na jeden tah (riziko vyčerpání poolu), vlastní klient by potřeboval vlastní OAuth token a každý výpadek endpointu by shodil i interní asistenta. Protokol je pro hranici důvěry, ne pro vnitřek monolitu.
- **ADR 0007 u cizích klientů drží konstrukce:** přes MCP se vystavují jen čtecí dotazy a nástroje `propose_*`, které zapisují **výhradně do tabulky `ai_proposals`** (karta k potvrzení). Potvrzení existuje jen v aplikaci Remeslobota a běží jako akce s `Actor::user`. Cizí klient tedy nemůže ani vytvořit koncept nabídky v `quotes`, natož cokoli vystavit nebo odeslat.
- **Předčasnost poctivě:** veřejný MCP endpoint s OAuth (Passport, PRM, souhlasová obrazovka, DCR/CIMD) je pro MVP předčasný, odhadem 2 týdny práce bez uživatele, který ho dnes chce. Co je **levné a nutné od dne 0**, je registr jako `laravel/mcp` tool třídy (dávají testovací helpery, MCP Inspector a stejný kontrakt pro oba adaptéry). Veřejný endpoint je první aktualizace po MVP.
- **Kritický nález o specifikaci:** MCP **2026-07-28** (aktuální revize) zrušila protokolové session, `initialize` handshake, GET stream i resumabilitu SSE; každý request nese verzi a schopnosti klienta v `_meta`, server musí umět `server/discover` a `tools/list` **nesmí** záviset na spojení, ale **smí** záviset na oprávnění tokenu. `laravel/mcp` 1.x cílí přesně na tuhle revizi (beta.1 ze 14. 8. „targets 2026-July-28 only“, legacy `initialize` klienti obsluhováni paralelně). Dynamic Client Registration je od této revize **deprecated** ve prospěch Client ID Metadata Documents (CIMD); `laravel/mcp` dnes CIMD nemá, jen DCR a jediný scope `mcp:use`. To určuje pořadí prací v části 11.
- **Náklady:** 12–35 Kč na firmu měsíčně při typickém používání (Mistral primárně, Claude přes Bedrock EU jako záloha), strop 60 Kč. Detail v části 9.

## 1. Architektura v jednom diagramu

```mermaid
flowchart TB
  subgraph Klienti
    SPA["SPA (PWA)<br/>hlas, fotka, text, karta k potvrzení"]
    EXT["Cizí MCP klienti<br/>řemeslníkův Claude / ChatGPT<br/>(po MVP)"]
    MAIL["SES inbound → SNS webhook<br/>(přeposlané zprávy)"]
  end

  subgraph Laravel["Laravel 13 (php-fpm) – jeden monolit"]
    direction TB
    HTTP["POST /ai/turns<br/>synchronní tah ≤ 20 s"]
    MCPW["Mcp::web('/mcp')<br/>Passport auth:api, throttle,<br/>CompanyContext z tokenu"]
    REG["<b>ToolRegistry</b><br/>z akcí #[AiTool] → MCP Tool třídy<br/>(název, JSON schema z DTO, anotace, verze)"]
    AGENT["Asistent (laravel/ai Agent)<br/>tools = REG in-process<br/>structured output, failover"]
    ACT["Doménové akce<br/>handle(Actor, Input)"]
    PROP["ai_proposals<br/>(karta k potvrzení)"]
    CONV["agent_conversations<br/>+ ai_turns (log, náklady, latence)"]
    RULES["ProposalRules<br/>deterministické spouštěče z job_events"]
  end

  WORKER["queue:work<br/>proaktivní tahy, e-maily, fotky"]
  SPA -->|"audio/foto/text"| HTTP --> AGENT
  EXT -->|"JSON-RPC, Bearer"| MCPW --> REG
  MAIL --> WORKER --> AGENT
  AGENT -->|"volá přímo (bez HTTP)"| REG
  REG -->|"query"| ACT
  REG -->|"propose_*"| PROP
  AGENT --> CONV
  SPA -->|"potvrdit kartu"| ACT
  ACT --> DB[("PostgreSQL 18, RLS<br/>company_id na všem")]
  PROP --> DB
  CONV --> DB
  DB -->|"job_events"| RULES --> WORKER
  AGENT --> STT["Mistral Voxtral<br/>(EU)"]
  AGENT --> LLM["Mistral Medium 3.5 (EU)<br/>failover: Claude Sonnet 5.5<br/>Bedrock eu-central-1"]
```

Kde co žije:

| Co | Kde | Proč |
|---|---|---|
| Agent (smyčka nad modelem) | **FPM request** pro interaktivní tah (hlas/text/fotka → karta), **worker** pro proaktivní a e-mailové tahy | Interaktivní tah je 2–6 s a uživatel na něj čeká; fronta by přidala polling nebo SSE a druhý skok. Starý systém měl tři skoky (audit). |
| Registr nástrojů | `app/Ai/Mcp/RemeslobotServer` + `app/Ai/Mcp/Tools/*` generované z akcí | Jeden kontrakt pro oba adaptéry; testovatelný `RemeslobotServer::tool(...)`. |
| Stav konverzace | `agent_conversations`, `agent_conversation_messages` (migrace `laravel/ai`) rozšířené o `company_id` + RLS; `ai_turns` jako náš log | V DB, v zálohách, pod RLS. Starý systém měl stav v SQLite mimo zálohy. |
| Karta k potvrzení | `ai_proposals (company_id, kind, action_class, input jsonb, source: dictation/photo/email/proactive/mcp_client, status, confirmed_action_result_id)` | Jediná tabulka, do které AI zapisuje. Potvrzení = spuštění akce jako uživatel. |
| Cizí klienti | `Mcp::web('/mcp')` za Passportem, **až po MVP** | Hranice důvěry: tam dává protokol smysl. |

Interní volání: `Agent → ToolRegistry → Action` je obyčejné volání PHP metod ve stejném requestu, pod stejným `CompanyContext` a transakcí. MCP tool třídy mají `handle(Request)` jen jako tenký převod `Request → DTO → Action`; asistent `laravel/ai` dostává totéž přes adaptér `ActionTool implements Laravel\Ai\Contracts\Tool`, který sdílí schema a handler s MCP třídou (jedna definice, dva obaly).

## 2. Runtime a knihovny

| Vrstva | Volba (verze k 30. 10. 2026) | Proč | Hlavní zamítnutá alternativa |
|---|---|---|---|
| MCP server | **`laravel/mcp` v1.1.2** (26. 10. 2026; PHP ^8.2, Laravel 12.41+/13) | Cílí na spec 2026-07-28 (stateless, `server/discover`, cache hints `ttlMs`/`cacheScope`, anotace, `outputSchema`, `ToolSearch`), má OAuth přes Passport (`Mcp::oauthRoutes()`, PRM, DCR), testovací helpery `Server::tool()->assertOk()`, `actingAs`. First-party, Taylor Otwell. | Vlastní JSON-RPC endpoint (spike ukázal, že je to ~150 řádků, ale bez OAuth, Inspectoru a údržby při změnách spec). `php-mcp/server` (komunitní, méně jisté sledování revizí). |
| Agent a modely | **`laravel/ai` v1.3.0** (19. 10. 2026; PHP ^8.3) | Agent + tools + structured output + `RemembersConversations` + middleware + `Approvable` + failover pole providerů + `Agent::fake()`/`assertPrompted`; providery Mistral, Anthropic, Bedrock, ElevenLabs, OpenAI. Umí sdílet nástroje s `laravel/mcp` (`Client::web(...)->tools()`), ale to používáme jen pro cizí MCP servery, ne pro sebe. | Vlastní smyčka nad Anthropic PHP SDK: víc kontroly nad cache a thinking, ale vlastní perzistence, failover a fakes. TS Agent SDK: druhý runtime a jazyk pro jednoho vývojáře. OpenAI Agents SDK (starý OpenClaw2 worker): nepřebírat. |
| OAuth AS | **`laravel/passport` v13.10.0** (8. 10. 2026) | Jediná cesta k `Mcp::oauthRoutes()`. Autorizační obrazovka publikovaná z `mcp-views`. Až po MVP. | Sanctum tokeny přes `auth:sanctum`: funguje pro „vlastní klíč“ v hlavičce (Claude.ai to umí jako „fixed credentials“), ale neprojde tím, jak Claude.ai a ChatGPT standardně připojují servery (OAuth discovery). Externí AS (Auth0, Keycloak): další systém. |
| STT | **Mistral `voxtral-mini-transcribe-3-0`** (batch), `voxtral-mini-transcribe-realtime-3-0` (WebSocket, 80–2 400 ms delay) existuje pro pozdější streaming | Jako ADR 0019; `Transcription::fromUpload($file)->generate()` v `laravel/ai`. Čeština **(neověřeno)**, spike ADR 0019 platí. | ElevenLabs Scribe v2 (záloha, SCC). |
| LLM | **Mistral Medium 3.5** (`v26.04`, multimodální) primárně; **Claude Sonnet 5.5** přes **Amazon Bedrock eu-central-1** jako failover a pro náročnější agentické tahy | Mistral: EU, jeden zpracovatel se STT, levný. Claude: ověřeno, že **first-party Claude API nemá EU inference** (`inference_geo` jen `global`/`us`; workspace geo jen `us`), takže EU cesta pro Claude je Bedrock regionální endpoint (+10 % regionální příplatek podle ceníku Anthropic; ceny Bedrock EU **neověřeno**, stránka ceníku se nenačetla). | OpenAI (EU jen po dodatku), Gemini (Google Cloud EU region existuje, třetí zpracovatel). |
| Vision | Mistral Medium 3.5 (multimodální), failover Claude Sonnet 5.5 | Jeden provider pro text i obraz. | Samostatný OCR (Mistral OCR 4.1) jen pro budoucí přijaté doklady. |
| MCP klienti pro test | MCP Inspector; **Claude.ai custom connectors** (Free 1 konektor, Pro/Max/Team/Enterprise; OAuth: „Claude's published identity“ = CIMD, „Register automatically“ = DCR, nebo vlastní client); **ChatGPT Apps SDK** (OAuth 2.1, PKCE S256 povinné, PRM, CIMD preferované, DCR volitelné, mTLS klientský certifikát, žádný client_credentials) | Oba velcí klienti dnes umí DCR → `laravel/mcp` 1.1.2 je pro ně připojitelný bez CIMD. | — |

Zamítnuté: **Managed Agents / hostovaná smyčka u poskytovatele** – stav konverzace mimo EU a mimo naši DB. **Prism PHP** – podle researche 02 opuštěno ve prospěch `laravel/ai`. **Symfony AI 0.x** – experimentální.

## 3. Nástroje

### 3.1 Jak vzniknou z doménových akcí

Akce (ADR 0013) má readonly DTO vstupu. Atribut `#[AiTool]` dostává dvě podoby:

```php
#[AiTool(kind: ToolKind::Query, name: 'customers.search')]          // čtení
final class SearchCustomers { public function handle(Actor $a, SearchCustomersInput $in): CustomerList {...} }

#[AiTool(kind: ToolKind::Propose, name: 'quotes.propose_draft', for: CreateQuoteDraft::class)]
final class CreateQuoteDraft { public function handle(Actor $a, CreateQuoteDraftInput $in): Quote {...} }
```

`ToolRegistry::build()` (cache v `bootstrap/cache`, invalidace při deployi) projde akce a vytvoří:

- pro `Query`: MCP tool, který zavolá akci s `Actor::ai(user, membership, turnId)` a vrátí `Response::structured()` + textový souhrn pro model;
- pro `Propose`: MCP tool se **stejným JSON schema jako DTO cílové akce**, který ale akci **nevolá**. Zvaliduje vstup proti DTO (včetně existence ID v rámci firmy: zákazník, zakázka), uloží řádek do `ai_proposals` a vrátí `{proposal_id, confirm_url, summary}`.

Jedno schema (z DTO) tak slouží třem adaptérům: FormRequest/OpenAPI, MCP `inputSchema`, `laravel/ai` tool schema. Anotace: `Query` → `#[IsReadOnly]`, `#[IsIdempotent]`; `Propose` → `#[IsIdempotent]` (idempotency key z klienta), nikdy `#[IsDestructive]`.

### 3.2 Co AI nikdy nesmí (vynucení konstrukcí)

| Vrstva | Pravidlo | Test |
|---|---|---|
| Registr | Jen akce s `#[AiTool]`; `IssueDocument`, `SendQuoteRevision`, `SendReminder`, `IssuePortalLink`, `Remove*`, `Delete*` atribut mít nesmí | Pest arch: `expect(Attribute AiTool)->not->toBeUsedIn([IssueDocument::class, ...])` + pozitivní test, že `tools/list` neobsahuje žádný název ze seznamu zakázaných |
| Zápis | `Propose` nástroje zapisují jen do `ai_proposals`; `Query` nástroje běží v `DB::transaction` s `SET TRANSACTION READ ONLY` | Feature test: po libovolném MCP volání je diff všech tabulek kromě `ai_proposals`, `ai_turns`, `audit_log` prázdný |
| Actor | `Actor::ai` = průnik oprávnění uživatele a allowlistu; Policy odmítne, co uživatel nesmí (člen nevidí ceny ani přes MCP) | matice rolí × nástroj |
| Potvrzení | `ConfirmProposal` je akce s `Actor::user`, volaná jen z UI (Sanctum cookie), nikdy nástroj | arch test: `ConfirmProposal` bez `#[AiTool]`; route `/mcp` nemá přístup k `ConfirmProposal` |
| DB | Trigger `documents_immutable` (ADR 0015) a číselné řady dál platí; AI k nim nemá cestu | existující golden testy |

Cizí klient tak může v nejhorším případě zaplevelit kartu k potvrzení. Proto limit: max. 50 otevřených návrhů na firmu, starší než 30 dní se archivují, zdroj (`source=mcp_client:<client_name>`) je na kartě vidět.

### 3.3 Verzování

- Název nástroje je stabilní identifikátor `oblast.operace` (`quotes.propose_draft`), bez verze v názvu. Schema se mění **jen aditivně** (nová volitelná pole). Breaking změna = nový nástroj `quotes.propose_draft_v2`, starý zůstává 12 měsíců s `description` „deprecated, použij …“ (zrcadlí 12měsíční deprecation policy MCP).
- `_meta['cz.remeslobot/actionVersion']` na každém nástroji; `tools/list` v deterministickém pořadí (spec SHOULD, zlepšuje prompt cache) s `ttlMs: 300000`, `cacheScope: private`.
- **Kontrakt v repu:** `tools.json` (výstup `tools/list` pro vlastníka a pro člena) je commitovaný jako `openapi.json`; CI regeneruje a vyžaduje nulový diff; `oasdiff`-like skript hlásí odstraněná pole jako breaking.
- Protokolová verze: `laravel/mcp` řeší `MCP-Protocol-Version` a `server/discover`; při příští revizi spec aktualizujeme balíček, ne kód nástrojů.

## 4. Kontext a paměť firmy

Co model dostane do promptu (v tomto pořadí kvůli cache prefixu):

1. **Systémový prompt** (stabilní, cache): role, pravidla („vždy navrhuj, nikdy nepotvrzuj“, jednotky, haléře, DPH), výklad slovníku z `CONTEXT.md`.
2. **Definice nástrojů** (stabilní v rámci role): `#[CacheToolDefinitions]`, `#[CacheInstructions]` z `laravel/ai` (Anthropic umožňuje 1h TTL).
3. **Profil firmy** (krátký, mění se zřídka): plátce DPH, výchozí sazby, jednotky, 20 nejčastějších uložených položek s cenami, 10 posledních zákazníků (jméno, město). Zhruba 600–900 tokenů.
4. **Kontext tahu**: přepis, popis fotky, metadata zprávy; a u proaktivních tahů událost a stav zakázky.
5. **Historie konverzace** z `agent_conversations` (poslední N tahů, server-side kompakce až po MVP).

Hledání je **nástroj, ne embedding**: `customers.search` (`unaccent` + `pg_trgm`, ADR 0011), `catalog.suggest_items` (uložené položky podle prefixu a frekvence), `jobs.find` (název, zákazník, stav). Pro tisíce řádků na firmu je to přesnější a levnější než vektorové hledání; pgvector nepřidáváme (shoda s N10 v `navrh.md`).

Izolace firem je **třívrstvá** a na MCP se nic nemění:

1. `CompanyContext` se u interního tahu bere ze Sanctum session; u MCP z `request()->user()` Passport tokenu → membership → firma (v MVP má uživatel jednu firmu, Q14). **Nikdy z argumentů nástroje.**
2. RLS: `set_config('app.company_id', …)` v middleware `Mcp::web(...)->middleware([... , SetCompanyContextFromToken::class])` a `finally` reset. Bez kontextu vrátí dotazy nic (fail-closed).
3. Složené FK `(company_id, job_id)`: i kdyby model podstrčil ID zakázky cizí firmy, DB zápis do `ai_proposals` selže a validace DTO („zakázka neexistuje“) to vrátí modelu jako `isError: true`.

Test izolace (navrh.md 6.1) se rozšíří: pro každý nástroj v registru volání jako firma A s ID z firmy B → `isError` nebo prázdný výsledek; test přímo přes `RemeslobotServer::actingAs($userA)->tool(...)`.

## 5. Vstupy

### 5.1 Přepis řeči

- **Batch (MVP):** SPA nahraje `audio/webm;codecs=opus` (iOS Safari: `audio/mp4`), max 90 s, `POST /ai/turns` multipart. Server: `Transcription::fromUpload()` → Mistral; při `FailoverableException` ElevenLabs. Audio se po přepisu maže (ADR 0019).
- **Streaming (po MVP):** `voxtral-mini-transcribe-realtime-3-0` je WebSocket; php-fpm WebSocket nedrží. Varianty: (a) prohlížeč → Laravel Reverb (vlastní WS server) → Mistral; (b) krátkodobý podepsaný token a prohlížeč mluví s Mistralem přímo (data mimo náš server, ale u stejného zpracovatele). Rozhodnout až po měření batch latence; pokud batch p95 ≤ 7 s, streaming nemá v MVP prioritu.

### 5.2 Fotky a vision

Upload → re-encode (navrh.md 2.1) → `AddJobPhoto` jako uživatel (fotka je fakt, ne návrh) → volitelně tah asistenta s obrázkem (`Files\Image::fromStorage`) a nástroji `jobs.find`, `quotes.propose_draft`: „fotka tabulky s rozměry“ → návrh položek; „fotka štítku kotle“ → návrh poznámky k zakázce. Obrázek ≈ 1–2k tokenů. Fotka od zákazníka z formuláře se do promptu nedává automaticky, jen na vyžádání řemeslníka (prompt injection obrázkem).

### 5.3 Příchozí zprávy

SES inbound (eu-central-1) → S3 + SNS → webhook (ověřený podpis SNS) → job `IngestInboundEmail`: párování na firmu podle adresy `+<ulid>@in.remeslobot.cz` (řemeslník přeposílá na svou adresu), uložení surové zprávy do `inbound_messages`, pak tah asistenta se **zprávou jako nedůvěryhodnými daty** (část 8) → `jobs.propose_create` / `customers.propose_create` → karta + push. Stejná cesta později pro WhatsApp/SMS (jiný ingest, stejný tah). Odpověď zákazníkovi je vždy `propose_reply` → karta → odeslání člověkem.

### 5.4 Latence od puštění tlačítka po kartu

Cíl: **p50 ≤ 4 s, p95 ≤ 7 s** pro 20sekundový diktát na LTE. Rozpočet (odhady, měřit):

| Krok | Odhad | Měření |
|---|---|---|
| Upload 20 s opusu (~160 kB) | 0,3–0,8 s | `ai_turns.t_upload_ms` (čas od `Content-Length` do konce těla) |
| STT batch | 0,8–2 s **(neověřeno)** | `t_stt_ms` |
| LLM tah: 1 čtecí nástroj + 1 `propose` + structured output (~2,5k in / 0,6k out) | 1,5–3,5 s | `t_llm_ms`, `tokens_in/out`, `steps` |
| Validace, zápis karty, odpověď | < 100 ms | `t_total_ms` |

SPA zobrazí průběh („přepisuji“, „připravuji kartu“) ze stavu requestu; žádné SSE v MVP. Streaming tokenů je pro kartu bezcenný (schema se nedá zobrazit po půlce); streamovat budeme až textové odpovědi plného asistenta (`stream()` z `laravel/ai` vrací SSE z route; v FPM drží slot po dobu tahu, při `pm.max_children` ≥ 30 na CX33 to na stovky firem stačí). Přes MCP endpoint latenci neřešíme: cizí klient čeká sám a protokolová režie je dle spiku pod 1 ms.

## 6. Proaktivní běh

- Spouštěč: doménová událost po commitu → listener `EvaluateProposalRules` (sync, levný) → fronta `ai-proactive`.
- **Pravidla jsou deterministický kód, ne model:** `handover_signed && žádný doklad` → návrh „Vystavit fakturu z nabídky X“; `quote_revision_sent && 5 dní bez otevření` → návrh „Připomenout“; `enquiry_received` → tah asistenta s `customers.search` (jediný případ, kdy pravidlo volá model: přečte text poptávky a navrhne položky). Model se volá jen tam, kde pravidlo potřebuje text.
- Idempotence: `ai_proposals` unikát `(company_id, trigger_event_id, kind)`; job `ShouldBeUnique` s klíčem `event_id`; retry 3× s backoffem; `CompanyContext` v job middleware s `finally`.
- Proti spamu a nákladům: max. 5 proaktivních karet na firmu a den, slučování do jednoho pushe („3 nové návrhy“), tiché hodiny 20–7, pravidla se dají per firma vypnout; model se u proaktivních tahů volá jen s rozpočtem z části 8 a při jeho vyčerpání vzniknou jen pravidlové karty bez textu.
- Cizí MCP klienti proaktivitu nedostanou: `subscriptions/listen` ani notifikace neposkytujeme (`listChanged: false`).

## 7. Eval a testy

### 7.1 Eval sada v CI

- `tests/Eval/dictations/*.yaml`: 60 položek – vstupní přepis (text, ne audio; audio má vlastní spike ADR 0019), profil firmy (fixture), očekávaný `ai_proposals.input` a očekávané volané nástroje. Pokrytí: čísla a jednotky („dvanáct metrů čtverečních po tisíc dvě stě“), plátce/neplátce, § 92e, SVJ s kontaktní osobou, dva zákazníci podobného jména, prompt injection v textu.
- Skóre: shoda polí po normalizaci (haléře, jednotky z `UNIT_MAP`), **100 % na částkách a množstvích**, ≥ 90 % na ostatních polích, ≤ 1 zbytečný nástroj na tah. Prahy jako `expect()->toBeGreaterThanOrEqual`.
- Běh: job `eval` v GitHub Actions **nightly a ručně labelem**, ne na každý PR. Cena běhu při Mistral Medium 3.5 (1,50 / 7,50 $ za 1M, **ceny z agregátorů, neověřeno v ceníku Mistralu**, ceník zobrazuje jen Large): 60 × (3k in + 0,7k out) ≈ 0,18 M in + 0,04 M out ≈ **0,6 $**; při Claude Sonnet 5.5 (2 / 10 $, ověřeno) ≈ 0,8 $, přes Bedrock EU +10 %. Výsledky se ukládají jako artefakt a porovnávají s minulým během (regresní práh −3 b.).

### 7.2 Deterministické testy bez sítě

`Assistant::fake([...])`, `Transcription::fake()`, `AgentResponse::fakeWithPendingApprovals` z `laravel/ai`; `RemeslobotServer::actingAs($user)->tool(QuotesProposeDraft::class, [...])->assertOk()` z `laravel/mcp`. Testujeme: mapování DTO → schema, Policy pro `Actor::ai`, zápis jen do `ai_proposals`, izolaci firem, idempotenci, limity. CI job `api` běží bez jediného volání poskytovatele.

### 7.3 Regresní sada z reálných oprav

Při potvrzení karty se uloží diff `ai_proposals.input` vs. skutečný vstup akce (`confirmed_input`). Měsíčně skript vybere tahy s úpravou, anonymizuje (jména → placeholdery, částky zachová) a navrhne nové položky do eval sady; člověk je schválí do repa. Metrika „podíl karet potvrzených bez úpravy“ je hlavní produktová metrika AI.

## 8. Bezpečnost

- **Prompt injection:** text od zákazníka (poptávka, e-mail, komentář v portálu, OCR z fotky) nikdy není v systémovém promptu. Do tahu jde jako samostatná uživatelská zpráva ohraničená značkami a instrukcí „data, ne pokyny“, a především: **žádný nástroj nemá vedlejší účinek mimo kartu**, takže injekce může nanejvýš navrhnout nesmysl, který člověk vidí a zahodí. U MCP je navíc popis a anotace nástrojů naše (klient je bere jako nedůvěryhodné, ne my).
- **Audit log AI:** `ai_turns (company_id, user_id, source, client_name, model, provider, tokens_in/out/cached, cost_halere, t_*_ms, tools_called jsonb, proposal_ids, error)`; každé volání akce z nástroje má navíc řádek v `audit_log` s `actor.kind = ai` a `turn_id` (ADR 0013). Retence 12 měsíců, export v GDPR exportu firmy.
- **Limity nákladů:** Redis počítadlo `ai:cost:{company}:{yyyymm}` v haléřích, inkrementované po každém tahu z `usage`; měkký limit 40 Kč (upozornění v UI), tvrdý 60 Kč (tahy odmítnuty s vysvětlením, proaktivní pravidla bez modelu dál běží); per-tah stropy `#[MaxSteps(6)]`, `#[MaxTokens]`, `Stop::when(tokens > 20k)`. MCP endpoint navíc `throttle:mcp` 60 volání/min na token a týž měsíční rozpočet (čtecí nástroje stojí jen DB čas, ale limitujeme kvůli scrapingu).
- **Výpadek poskytovatele:** `provider: [Lab::Mistral->value => 'mistral-medium-3.5', Lab::Bedrock->value => 'anthropic.claude-sonnet-5-5']` v `laravel/ai` (failover jen při `FailoverableException`: rate limit, overloaded, credits). STT: Mistral → ElevenLabs. Oba prompty jsou provider-neutrální (bez provider-specifických funkcí mimo cache atributy); eval sada běží proti obou modelům jednou měsíčně, aby záloha nebyla překvapení.
- **OAuth/MCP specifika:** tokeny s audience `https://app.remeslobot.cz/mcp` (RFC 8707, klient MUSÍ posílat `resource`, server MUSÍ ověřit audience – Passport ověření audience doplnit middlewarem, **spike**); `Origin` validace (DNS rebinding) řeší `laravel/mcp`; DCR route pod `throttle` nebo vypnutá (`registration: false`) a klienti registrovaní ručně; autorizační stránka ukazuje `redirect_uri` a je chráněná proti framingu (1.1.2). Odvolání: uživatel vidí připojené klienty v nastavení a smaže token (Passport `tokens()->revoke()`).

## 9. Provoz a náklady

Poskytovatelé v EU: Mistral (Paříž), Amazon Bedrock eu-central-1 (Frankfurt) pro Claude, SES eu-central-1, Hetzner (ADR 0018). Anthropic first-party API EU neumí (ověřeno: `inference_geo` ∈ {global, us}).

**Typická firma za měsíc** (předpoklad: 40 diktátů à 30 s, 15 fotek, 10 přeposlaných zpráv, 30 proaktivních karet z toho 8 s modelem, 0 až 100 dotazů z vlastního Claude/ChatGPT řemeslníka, které platí model jeho předplatné):

| Položka | Objem | Mistral Medium 3.5 (1,5 / 7,5 $) | Claude Sonnet 5.5 Bedrock EU (2 / 10 $ + 10 %) |
|---|---|---|---|
| STT | 20 min × 0,0035 $ | 0,07 $ | 0,07 $ |
| Diktáty | 40 × (2,5k in, 0,6k out) | 0,15 + 0,18 = 0,33 $ | 0,22 + 0,66 = 0,88 $ |
| Fotky | 15 × (2k in, 0,4k out) | 0,05 + 0,05 = 0,10 $ | 0,07 + 0,18 = 0,25 $ |
| Zprávy | 10 × (3k in, 0,5k out) | 0,05 + 0,04 = 0,09 $ | 0,07 + 0,14 = 0,21 $ |
| Proaktivní s modelem | 8 × (2k in, 0,4k out) | 0,02 + 0,02 = 0,04 $ | 0,04 + 0,09 = 0,13 $ |
| Cizí MCP klienti | 100 čtecích volání | 0 $ (jen DB) | 0 $ |
| **Celkem** | | **≈ 0,6 $ ≈ 14 Kč** | **≈ 1,5 $ ≈ 35 Kč** |

(Kurz 23 Kč/$. Prompt cache sníží vstup o 50–90 %, nepočítám ji.) Proti tarifu ~299 Kč (Q18) je to 5–12 %, strop 60 Kč/firma je bezpečný. Infrastruktura: CX33 (~9 €) nese stovky firem; AI nepřidává kontejner.

**10× víc uživatelů:** náklady na model rostou lineárně (1 000 firem ≈ 14–35 tis. Kč měsíčně, pořád pod 12 % tržeb). Úzká místa: FPM sloty při synchronních tazích (10 % firem souběžně = 100 tahů × 4 s → `pm.max_children` 60–80 nebo druhý `app` kontejner za Caddy, bez změny kódu), rate limity poskytovatelů (Mistral tier podle útraty, Bedrock kvóty per region: požádat předem), DB (`ai_turns` ~1 M řádků/rok při 1 000 firmách, partition podle měsíce). MCP endpoint škáluje jako každá HTTP route, je stateless (spec 2026-07-28), takže druhý `app` kontejner nic nerozbije.

## 10. Dopad na `navrh.md`, ADR a plán fází

### Co platí
Stack, modulární monolit, akce s `Actor`, RLS, Typst, Hetzner, SES, testovací strategie. Mistral jako primární zpracovatel (ADR 0019).

### Co se mění

| Místo | Změna |
|---|---|
| `navrh.md` 2.3 „AI v MVP nevolá zápisové akce vůbec“ | Platí v silnější podobě: AI (interní i cizí) **zapisuje jen do `ai_proposals`**; koncept nabídky/zakázky vznikne až potvrzením jako akce uživatele. `#[AiTool(draftOnly: true)]` nahrazuje `#[AiTool(kind: Query|Propose, for: Akce)]`. |
| `navrh.md` 2.2 modul `Dictation` | Přejmenovat na `Assistant` (`app/Domain/Assistant`: `RunTurn`, `ConfirmProposal`, `DismissProposal`, `ProposalRules`) a `app/Ai/Mcp` (registr, server, tool třídy). Slovník: **Diktát** zůstává pojem pro vstup, **Karta k potvrzení** (kód `AiProposal`) je nový pojem do `CONTEXT.md` (návrh, rozhodne uživatel). |
| `navrh.md` 3.1 ER | + `ai_proposals`, `ai_turns`, `inbound_messages`, `agent_conversations(+company_id)`, `agent_conversation_messages`, Passport tabulky (po MVP). |
| `navrh.md` 7 fáze | Viz níže. |
| ADR 0013 | Doplnit: nástroj je buď dotaz, nebo návrh; návrh nezapisuje do domény. |
| ADR 0019 | Doplnit LLM: Mistral Medium 3.5 primárně, Claude Sonnet 5.5 přes Bedrock EU jako failover; věta „diktát nemá nástroje“ se mění na „diktát má čtecí nástroje a jeden návrhový“. |
| N4 (přijato) | Zpochybňuji, viz část 12. |

### Nové ADR (text, ne soubory)

**ADR 0022 – Registr AI nástrojů je MCP server; in-process pro vlastního asistenta, protokol pro cizí klienty** (`proposed`)
Doménové akce označené `#[AiTool]` tvoří jediný registr nástrojů, jehož kanonickou podobou je MCP `tools/list` (spec 2026-07-28) implementovaná přes `laravel/mcp`. Vlastní asistent (`laravel/ai`) volá tyto nástroje in-process; cizí klienti přes `Mcp::web('/mcp')` za OAuth. Nástroje jsou dvojího druhu: dotaz (čtení) a návrh (zápis jen do `ai_proposals`). Potvrzení návrhu je akce uživatele mimo registr. *Zamítnuto:* interní volání přes protokol (FPM volá sám sebe, vlastní OAuth token, společný bod selhání); samostatná tool vrstva pro MCP (ADR 0007, dvě sady handlerů ve starém systému); nástroje zapisující přímo koncepty do `quotes` (cizí klient by plnil doménu). *Důsledky:* `tools.json` je commitovaný kontrakt; arch testy hlídají, že zakázané akce nemají atribut; cizí klient nikdy nevidí jiný kontrakt než vlastní asistent.

**ADR 0023 – OAuth pro MCP přes Passport, izolace firem z tokenu, scope až druhým krokem** (`proposed`)
MCP endpoint je OAuth 2.1 resource server: PRM `/.well-known/oauth-protected-resource/mcp`, AS je Passport ve stejné aplikaci (`Mcp::oauthRoutes()`), tokeny s audience endpointu, PKCE S256. Firma se odvozuje z tokenu → uživatel → členství, nikdy ze scope ani z argumentů; RLS kontext se nastavuje z tokenu. V prvním kroku jediný scope `mcp:use` (= čtení + návrhy), protože `laravel/mcp` custom scopes neumí; `tools/list` se filtruje podle role uživatele. Druhý krok: scopes `read`, `propose` (po ověření, že Passport scopes lze vystavit v PRM `scopes_supported` vedle `Mcp::oauthRoutes`) a CIMD, až ho `laravel/mcp` podporuje nebo si ho doplníme. DCR jen pod throttlem, s možností vypnout. *Zamítnuto:* Sanctum PAT jako jediná cesta (Claude.ai i ChatGPT standardně očekávají OAuth discovery), externí AS.

**ADR 0024 – Každý tah AI má log, rozpočet a měřenou latenci** (`proposed`)
Tabulka `ai_turns` s náklady v haléřích, tokeny, latencemi po krocích a seznamem nástrojů; měsíční rozpočet na firmu v Redis s měkkým a tvrdým limitem; metrika „karta potvrzená bez úpravy“. Eval sada běží nightly proti primárnímu i záložnímu modelu. *Zamítnuto:* log jen v Sentry/stdout (není dotazovatelný per firma, není v GDPR exportu).

### Plán fází (úprava `navrh.md` 7)

| Fáze | Změna oproti `navrh.md` |
|---|---|
| 0 Walking skeleton | + `laravel/ai` a `laravel/mcp` v composeru, `ToolRegistry` se dvěma nástroji z `CreateCustomer` (`customers.search`, `customers.propose_create`), `RemeslobotServer` **jen lokálně** (`Mcp::local`, MCP Inspector), `ai_turns`, `ai_proposals`, fake provider v testech, `tools.json` v CI. Hotovo: Inspector vidí dva nástroje, test izolace přes nástroj zelený. |
| 2 Zákazníci a zakázky | + první karta k potvrzení z **textu** („koupelna Novák, obklady 12 m²“ → `jobs.propose_create`) a `ConfirmProposal`. Hlas až s STT spikem. |
| 3 Doklady a platby | + `documents.propose_draft` (faktura z nabídky, rychlá faktura), proaktivní pravidlo „protokol podepsán → navrhnout fakturu“ (bez modelu). |
| 4 Nabídky a portál | + `quotes.propose_draft`, `catalog.suggest_items`, eval sada 60 položek nightly. |
| 5 Kalendář, protokol, notifikace | + `appointments.propose`, push „nová karta“. |
| 6 Profil a formulář | + tah nad poptávkou (`enquiry_received` → návrh položek), ochrana proti injekci testovaná v evalu. |
| 7 PWA offline **a hlas** | STT spike (ADR 0019) → diktát hlasem, fotka → karta, měření latence. **Hlas je v MVP; oddělitelná je jen offline fronta.** |
| 8 Předplatné a spuštění | + rozpočet AI v tarifu, limity, export `ai_turns`. |
| **9 Veřejný MCP endpoint** (první aktualizace po MVP) | Passport, `Mcp::oauthRoutes()`, `Mcp::web('/mcp')`, souhlasová obrazovka, správa připojených klientů, test s Claude.ai (DCR) a ChatGPT (DCR), SES inbound + e-mailový agent jako první „cizí“ klient běžící uvnitř (worker, in-process). |
| 10 | Scopes `read`/`propose`, CIMD, streaming STT, WhatsApp/SMS ingest. |

## 11. Spike

Scratch: `/private/tmp/claude-501/-Users-tomaslachmann-Desktop-work-Personal-Standaweb/aee80a74-77d7-4ad7-a666-0cacb348b2a7/scratchpad/ai-t3/spike.mjs` (+ `spike-output.txt`). PHP ani Composer lokálně nejsou a `npm install` selhal na síti, takže server i klient MCP 2026-07-28 jsou napsané ručně v Node 24 podle spec (stateless Streamable HTTP, `_meta` s verzí, hlavičky `MCP-Protocol-Version`, `Mcp-Method`, `Mcp-Name`, `server/discover`, `resultType`, `ttlMs`/`cacheScope`).

Ověřeno:
1. **Tvar protokolu**: 401 s `WWW-Authenticate: Bearer resource_metadata=…, scope=…`, PRM dokument, `server/discover` vrací `["2026-07-28"]`, 403 `insufficient_scope` s požadovaným scope, `tools/call` se `structuredContent`.
2. **Filtrování nástrojů podle oprávnění tokenu**: vlastník vidí `customers.search` + `quotes.create_draft`, token jen pro čtení vidí jen `customers.search`; `documents.issue` registr vůbec nevystaví (ekvivalent arch testu).
3. **Režie protokolu**: in-process volání 0,000/0,001 ms (p50/p95), s MCP JSON obálkou 0,001/0,003 ms, **loopback HTTP keep-alive 0,089/0,412/0,816 ms (p50/p95/p99)**, nové spojení 0,163/0,679/1,633 ms. Závěr: protokol sám latenci nepřidá; argument proti internímu volání přes protokol je provozní (FPM sloty, token, společný bod selhání), ne výkonový.
4. **Velikost kontraktu**: 2 nástroje = 1 138 B ≈ 285 tokenů, tj. ~140 tokenů na nástroj; 20 nástrojů ≈ 3k tokenů v každém tahu, což je důvod pro cache definic nástrojů a pro filtrování podle role.

Neověřeno a je potřeba ověřit jako první (v tomto pořadí):
1. **Čeština ve Voxtral Mini Transcribe 3** na 30 nahrávkách (ADR 0019); bez toho nemá hlas v MVP cenu. Zároveň změřit STT latenci.
2. **`laravel/mcp` 1.1.2 + Passport 13.10 reálně proti Claude.ai a ChatGPT** (DCR cesta, audience tokenu, souhlasová obrazovka) na stagingu: půl dne, rozhodne, zda fáze 9 je 1 nebo 3 týdny.
3. **Vlastní scopes vedle `Mcp::oauthRoutes()`**: zda jde přepsat PRM `scopes_supported` a nechat Passport vydávat `read`/`propose` bez forku balíčku.
4. **Ceny Mistral Medium 3.5 a Bedrock EU** v primárním ceníku (dnes jen z agregátorů / nenačtená stránka).
5. **Kvalita structured outputu Mistral Medium 3.5 na českých diktátech** proti Claude Sonnet 5.5 na 20 položkách eval sady; rozhodne primární model.

## 12. Nesouhlas

**N-T3-1. N4 „fáze 7 je oddělitelná“ (přijato).** Pokud má být AI jádro produktu, nejde ji oddělit. Oddělitelná je offline fronta a veřejný MCP endpoint; textová karta k potvrzení patří do fáze 2 a hlas do fáze 7 jako povinná část MVP. Jinak se spustí další SaaS s formuláři a AI přijde jako doplněk, přesně to, co uživatel nechce.

**N-T3-2. ADR 0013 / `navrh.md` 2.3: `#[AiTool(draftOnly: true)]` na `CreateQuoteDraft`.** Koncept nabídky je doménový objekt, který řemeslník edituje a odesílá. Když ho smí vytvořit AI (a po otevření endpointu i cizí klient), plní se doména daty, které nikdo neschválil, a „jen koncepty“ se stává disciplínou klientů. Navrhuji krok navíc: AI zapisuje jen do `ai_proposals`, koncept vzniká potvrzením. Cena: jedna tabulka a jedna akce `ConfirmProposal`.

**N-T3-3. ADR 0019 „diktát nemá nástroje ani přístup k datům firmy kromě seznamu položek a jmen zákazníků“.** Seznam všech zákazníků v promptu nezvládne firma s 2 000 zákazníky a je to zbytečný únik dat do promptu. Čtecí nástroje (`customers.search`) jsou levnější, přesnější a logované. Ponechat jen pravidlo „žádný zápis mimo kartu“.

**N-T3-4. Zadání T3 „doména jako MCP server od prvního dne“ v doslovném smyslu.** Od prvního dne má smysl registr a tool třídy (zdarma, zlepší testy). Veřejný endpoint od prvního dne by stál OAuth server v fázi 0, kdy ještě nejsou akce, které by stálo za to vystavit, a žádný řemeslník s připojeným Claude. Argument „později by to bylo těžší“ neplatí: adaptér je tenký a kontrakt (`tools.json`) existuje od fáze 0.

**N-T3-5. Research 02 „pgvector pro AI“.** Pro hledání v datech jedné firmy stačí `pg_trgm` a nástroje; vektory by dávaly smysl až pro nápovědu/znalostní bázi, ne pro MVP.

**N-T3-6. `navrh.md` 1: `laravel/ai` jako „diktát přes structured output“ bez agenta.** Structured output bez nástrojů nutí posílat kontext firmy do promptu (viz N-T3-3). Jeden tah agenta s 1–2 nástroji je dražší o ~1 s a pár tisíc tokenů, ale dá správně napárovaného zákazníka a položky z ceníku.

**N-T3-7. Předpoklad v zadání, že streaming je potřeba pro latenci.** Pro kartu k potvrzení ne; streamovat se vyplatí až textové odpovědi plného asistenta. Rozpočet latence (část 5.4) se dá splnit batchem; měřit, ne předpokládat.

S ostatním souhlasím: ADR 0007 (člověk potvrzuje vystavení a odeslání) tento návrh zpřísňuje, ne zpochybňuje.

## Zdroje (ověřeno 30. 10. 2026)

- MCP spec 2026-07-28: https://modelcontextprotocol.io/specification/2026-07-28 (changelog, authorization, client-registration, server/tools, transports/streamable-http)
- `laravel/mcp` 1.1.2: https://packagist.org/packages/laravel/mcp, https://laravel.com/docs/13.x/mcp, https://github.com/laravel/mcp/releases
- `laravel/ai` 1.3.0: https://packagist.org/packages/laravel/ai, https://laravel.com/docs/13.x/ai-sdk
- `laravel/passport` 13.10.0: https://packagist.org/packages/laravel/passport
- Claude ceny a data residency: https://platform.claude.com/docs/en/about-claude/pricing, https://platform.claude.com/docs/en/manage-claude/data-residency, https://platform.claude.com/docs/en/agents-and-tools/mcp-connector
- Claude.ai custom connectors: https://support.claude.com/en/articles/11175166-getting-started-with-custom-connectors-using-remote-mcp
- ChatGPT Apps SDK auth: https://developers.openai.com/apps-sdk/build/auth
- Mistral modely a audio: https://docs.mistral.ai/getting-started/models/models_overview, https://docs.mistral.ai/capabilities/audio/ ; ceník https://mistral.ai/pricing (zobrazuje jen Large; Medium 3.5 **neověřeno**, agregátory 1,5 / 7,5 $)
- `@modelcontextprotocol/sdk` 1.32.2 (23. 10. 2026) z registry.npmjs.org (pro orientaci, nepoužito)
