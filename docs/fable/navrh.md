# Návrh technického řešení relaunche Remeslobota

*Fable, 30. 10. 2026. Návrh k dalšímu grillingu, ne rozhodnutí. Vstupy: `docs/grilling/rozhodnuti.md`, `CONTEXT.md`, `docs/adr/0001–0009`, `docs/research/01–02`, `audit/remeslobot-audit.html` a starý kód (jen čten). Verze a fakta jsou ověřené 30. 10. 2026 v primárních zdrojích (php.net, Packagist, npm registry, laravel.com, postgresql.org, webkit.org, dokumentace poskytovatelů, oficiální XSD ISDOC 6.0.2). Nové volby jsou jako ADR ve stavu `proposed` v `docs/fable/adr-navrhy/` (číslování navazuje od 0010).*

## Shrnutí

- **Stack z researche v jádru potvrzuji:** Laravel 13 na PHP 8.5 FPM za Caddy, PostgreSQL 18, React SPA jako PWA s klientem generovaným z OpenAPI, pnpm monorepo. Přidávám RLS jako povinnou druhou vrstvu izolace, Typst pro PDF/A-3 s vloženým ISDOC, Mistral pro diktát a Hetzner + SES v EU.
- **Architektura:** modulární monolit po oblastech z CONTEXT.md. Jediný vstup pro zápis je **doménová akce** s `Actor` (uživatel, portál, AI, systém). Z akcí se odvozuje HTTP API i AI nástroje. Díky tomu ADR 0007 drží konstrukce, ne disciplína.
- **Starý kód:** ISDOC export je proti XSD nevalidní a SPD (QR) se rozbije hvězdičkou ve zprávě. Přebírám znalost formátů, IBAN algoritmus a ARES mapování, ne implementace.
- **Hlavní nesouhlas:** peníze nepatří do lineárního stavu zakázky (N1) a magic link pro přihlášení řemeslníka v iOS PWA nefunguje (N2). Celkem 10 bodů v části 9.

## 1. Stack

| Oblast | Volba (verze k 30. 10. 2026) | Proč | Hlavní zamítnutá alternativa |
|---|---|---|---|
| Jazyk a framework | **Laravel 13** (v13.39.0; security do 17. 3. 2028) — ADR 0010 | Fronty, scheduler, mail, notifikace, storage, Policies, Cashier, Sanctum, Socialite a `laravel/ai` jsou first-party. Pro jednoho vývojáře s agenty je to nejméně vlastního infrastrukturního kódu. | **TypeScript full-stack** (Hono + Drizzle + BullMQ + Better Auth): jeden jazyk a sdílená schémata, ale 8–10 nezávislých knihoven místo jednoho frameworku a bez ekvivalentu Cashieru. |
| PHP a SAPI | **PHP 8.5.12** (security do 31. 12. 2029), oficiální `php:8.5-fpm` s pinovaným digestem, **php-fpm za Caddy 2.11** | 8.5.12 opravuje CVE-2026-109618/109619. FPM odděluje PHP od web serveru a nedrží stav mezi requesty, což je u multi-tenant aplikace podstatné. | FrankenPHP (worker mode): perzistentní stav a v říjnu 2026 vlastní série CVE o úniku stavu mezi requesty. mod_php: nejhorší izolace. |
| DB | **PostgreSQL 18.6** (EOL 11/2030), RLS, `unaccent` + `pg_trgm`, ICU kolace `cs-x-icu` — ADR 0011 | RLS jako pojistka izolace firem, transakční DDL, JSONB pro snapshoty dokladů, triggery pro neměnnost. 19 je zatím RC, upgrade v 2027. | MariaDB: bez RLS a transakčního DDL. |
| Cache, fronta | **Redis** (fronta, cache, rate limit); Horizon až s více workery | Laravel standard, jeden kontejner. | Fronta v Postgresu (`database` driver): jednodušší, ale rate limiting a locky stejně chtějí Redis. |
| Frontend | **React 19.3 + Vite 8 + React Router 8 + TanStack Query 5**, shadcn nad **`@base-ui/react` 1.9**, Tailwind 4.3 — ADR 0012 | Offline režim v terénu a API potřebné stejně pro portál, formulář a AI. Jedna knihovna primitiv (dnes jsou dvě). | Inertia v3: méně kódu, ale bez offline. |
| Kontrakt API | **Scramble 0.13** → commitovaný `openapi.json` → **openapi-typescript 7 + openapi-fetch** v `packages/api-client`; CI vyžaduje nulový diff | Zdroj pravdy je kód. Typy chrání skutečně (dnes 94× ruční přetypování). | Spec-first YAML (dnešní stav): dvě pravdy a mělké typy. |
| Veřejný profil | **Blade** server-side v Laravelu | SEO a rychlost bez JS. | Prerender SPA. |
| Widget | **Vanilla loader (< 15 kB) + iframe**, základ ze `remeslobot-widget.js` | Izolace CSS a CSP; stávající loader je dobrý. | React bundle na cizích webech. |
| PWA a offline | **vite-plugin-pwa 2** (Workbox), `persistQueryClient` do IndexedDB, outbox se 3 typy zápisů a idempotency klíčem — ADR 0020 | Q22 v nejmenší podobě, která drží. Background Sync v Safari neexistuje, fronta se odesílá při otevření. | Plný offline (CRDT): náklad převýší přínos. |
| Auth | **Sanctum SPA cookie**, **Google** (Socialite), **6místný kód e-mailem**, volitelné heslo; Apple po MVP — ADR 0017 | Kód funguje v iOS PWA, odkaz ne (oddělené úložiště od Safari). | Magic link (Q33) a Sign in with Apple v MVP (viz N2). |
| Portál | Náhodný token (hash v DB) vázaný na zakázku a příjemce, oddělená session, kód pro citlivé akce — ADR 0021 | Jde zneplatnit, nesdílí session s firmou (starý systém sdílel). | Podepsané URL Laravelu: nejdou jednotlivě zneplatnit. |
| Doklady | Server-side `IsdocWriter` (ISDOC 6.0.2), `SpaydBuilder`, **Typst 0.15** → PDF/A-3b s vloženým ISDOC, artefakt vzniká jednou při vystavení — ADR 0015, 0016 | Doklad je neměnný artefakt nezávislý na klientovi; PDF/A pro 10letou archivaci. | Gotenberg (Chromium): těžký kontejner a výstup závislý na verzi prohlížeče. pdf-lib souřadnicemi (dnes). |
| E-maily | **Amazon SES eu-central-1**, odesílání „Firma přes Remeslobot“ s reply-to | Zpracování v EU, vestavěný driver, 0,10 $/1 000 e-mailů, inbound pro budoucího e-mailového agenta. | Postmark: jen USA, bez plánu na EU. (Mailgun EU je rovnocenná záloha.) |
| Push | **Web Push s VAPID** (`laravel-notification-channels/webpush`) | Bez třetí strany; iOS od 16.4 jen pro aplikaci přidanou na plochu. | Firebase Cloud Messaging: další zpracovatel bez přínosu pro web. |
| AI diktát | **Mistral**: `voxtral-mini-transcribe-3` + LLM se structured output přes `laravel/ai` 1.3, záloha **ElevenLabs Scribe v2** — ADR 0019 | EU hosting standardně, jeden zpracovatel pro oba kroky. Čeština u Voxtral 3 není výslovně v dokumentaci, proto spike na 30 nahrávkách. | OpenAI: EU rezidence jen po schválení a dodatku; jinak SCC. |
| Antispam formuláře | **Cloudflare Turnstile** (zdarma), honeypot, rate limit | Q29. Cloudflare je zpracovatel. | hCaptcha: horší UX. |
| Billing | **Laravel Cashier 16** (Stripe Billing) | Q18; trial, roční cena, webhooky. | Vlastní integrace. |
| Hosting | **Hetzner Cloud** (Norimberk/Falkenstein, CX33 ~9 €/měs.), Hetzner Object Storage, zálohy pgBackRest do jiné lokality — ADR 0018 | EU, levné, předvídatelné; docker compose stačí. | Laravel Cloud (Frankfurt, managed Postgres): méně provozu, ale vyšší cena a americký provozovatel. |
| CI/CD | **GitHub Actions** s path filtry, GHCR image s digestem, Trivy, Renovate, deploy pull + migrace + health check | Viz část 6. | Build na serveru (dnes `:latest`). |
| Kvalita | **Pest 5.3** (vyžaduje PHP ≥ 8.4), Larastan 3 (PHPStan 2), Pint, Rector; Vitest 5, Playwright 1.64, ESLint | — | PHPUnit samotný. |
| Nástroje | **pnpm 12** workspaces bez Turborepa, Node 26 LTS, `mise.toml` | Tři JS balíčky orchestrátor nepotřebují. | Turborepo/Nx. |
| Observabilita | Sentry (EU region) pro chyby BE i FE, Laravel log do stdout, uptime check | Starý systém chyby nikam nelogoval. | Vlastní `ErrorDao`. |

Poznámka k researchi: CVE-2026-115560, které research uvádí podle NCSC-NL, v registru MITRE neexistuje (`CVE_RECORD_DNE`) a NVD ho nezná. Pro rozhodnutí to nic nemění, ale v dokumentech bych ho neopakoval.

## 2. Architektura

### 2.1 Tvar systému

Jeden deployovatelný backend (modulární monolit) a jedna SPA. Žádné mikroslužby, žádné interní HTTP skoky „app → app“ (starý asistent měl na jeden tah tři).

```mermaid
flowchart LR
  subgraph Klienti
    APP["SPA app.remeslobot.cz<br/>řemeslník (PWA)"]
    PORTAL["SPA /p/… portál<br/>zákazník"]
    PROFIL["Blade remeslobot.cz/&lt;firma&gt;<br/>profil + formulář"]
    WIDGET["loader.js + iframe<br/>na webu řemeslníka"]
  end
  CADDY["Caddy<br/>TLS, statika, php_fastcgi"]
  APP & PORTAL & PROFIL & WIDGET --> CADDY
  STRIPE["Stripe webhooky"] --> CADDY
  CADDY --> FPM["Laravel (php-fpm)"]
  FPM --> PG[("PostgreSQL 18<br/>RLS")]
  FPM --> REDIS[("Redis<br/>fronta, cache, rate limit")]
  FPM --> S3[("Object Storage<br/>fotky, PDF, ISDOC")]
  WORKER["queue:work<br/>stejný image"] --> PG & REDIS & S3
  WORKER --> TYPST["typst CLI<br/>v image"]
  WORKER --> MAIL["E-mail API (EU)"]
  WORKER --> PUSH["Web Push (VAPID)"]
  WORKER --> AI["STT + LLM (EU)"]
  WORKER --> ARES["ARES REST"]
  SCHED["schedule:work"] --> REDIS
```

Kontejnery na produkci: `caddy`, `app` (FPM), `worker`, `scheduler`, `postgres`, `redis`. ClamAV ze starého stacku nepřebírám do MVP: uploady jsou jen obrázky od přihlášených uživatelů a od zákazníků z formuláře; místo antiviru je striktní whitelist typů, přepočet obrázku (re-encode do WebP/JPEG, čímž se zahodí cokoli vloženého) a limity velikosti. Pokud se později přidají PDF přílohy od zákazníků, ClamAV se vrátí jako samostatný job.

### 2.2 Moduly podle oblastí z CONTEXT.md

Každý modul je adresář `app/Domain/<Modul>` s modely, akcemi, dotazy, policy, událostmi a enumy. Moduly se navzájem volají jen přes akce a dotazy (ne přes cizí modely přímo pro zápis); architektonický test to hlídá (`arch()->expect('App\Domain\Documents')->not->toUse('App\Domain\Jobs\Models')` s výjimkou čtení přes veřejné dotazy).

| Modul | Pojmy (CONTEXT.md) | Hlavní akce | Hranice |
|---|---|---|---|
| `Companies` | Firma, Uživatel, Členství, Vlastník, Člen | `RegisterCompany`, `InviteMember`, `UpdateCompanySettings` | Jediný modul, který zná `users`. Ostatní dostávají `Actor`. |
| `Subscriptions` | Předplatné, Zkušební období | `StartTrial`, `HandleStripeWebhook` | Cashier jen tady. Ven poskytuje `SubscriptionGate::canWrite(company)`. |
| `Customers` | Zákazník, Odběratel (jen tvorba snapshotu) | `CreateCustomer`, `LookupAres`, `MatchCustomer` | ARES klient je tady. |
| `Jobs` | Zakázka, Stav, Ztraceno/Zrušeno, Důvod, Zdroj, Přiřazení, Místo realizace, Kontaktní osoba, Termín, Předávací protokol, fotky, poznámky | `CreateJob`, `AcceptEnquiry`, `RejectEnquiry`, `OverrideJobStatus`, `ScheduleAppointment`, `SignHandoverProtocol`, `AddJobNote`, `AddJobPhoto` | Vlastní `job_events` a `JobStatusPolicy`. Ostatní moduly mu posílají doménové události. |
| `Quotes` | Nabídka, Revize, Schválení, Vícepráce | `CreateQuoteDraft`, `SendQuoteRevision`, `ApproveQuoteRevision`, `RejectQuote` | Revize je neměnná od odeslání. |
| `Documents` | Doklad, Koncept, Vystavení, Faktura, Zálohová, Daňový doklad k platbě, Dobropis, Číselná řada, Plátce DPH, Přenesená daňová povinnost | `CreateDocumentDraft`, `IssueDocument`, `IssueCreditNote`, `AttachDocumentToJob`, `RenderDocumentArtifacts` | Čistá logika `DocumentTotals`, `IsdocWriter`, `SpaydBuilder`. |
| `Payments` | Platba, Upomínka | `RecordPayment`, `RemovePayment`, `SendReminder` | Platba ovlivní jen odvozený stav úhrady dokladu; při úhradě zálohy u plátce vyvolá `IssueDocument(PaymentTaxDocument)`. |
| `Catalog` | Položka, Uložená položka | `SaveItem`, dotaz `SuggestItems` | Položky samotné patří nabídce/dokladu. |
| `Portal` | Portál, Odkaz do portálu | `IssuePortalLink`, `RevokePortalLink`, `VerifyPortalCode` | Žádná vlastní data kromě odkazů a kódů; vše ostatní přes akce jiných modulů s `Actor::portal`. |
| `PublicProfile` | Profil, Poptávkový formulář | `PublishProfile`, `SubmitEnquiry` | `SubmitEnquiry` volá `Customers::MatchCustomer` a `Jobs::CreateJob(source=profile/widget)`. |
| `Dictation` | Diktát | `TranscribeDictation`, `DraftFromDictation` | Jen adaptér nad akcemi jiných modulů (ADR 0007). |
| `Notifications` | — | — | Posluchači událostí → e-mail / web push / in-app. Šablony textů. |
| `Calendar` | (Termín je v `Jobs`) | dotaz `CalendarFeed`, iCal export | Jen čtecí projekce. |

Kalendář není samostatná doména: termín je vždy k zakázce, takže žije v `Jobs` a `Calendar` je jen čtecí pohled a iCal feed (token v URL, jednosměrně).

### 2.3 Doménové akce volatelné z UI i z AI (ADR 0007 → návrh ADR 0013)

```mermaid
flowchart LR
  HTTP["Controller<br/>(FormRequest → DTO)"] --> A
  PORT["Portál controller"] --> A
  OUT["Offline outbox<br/>(idempotency key)"] --> HTTP
  AI["AI nástroj<br/>#[AiTool] adaptér"] --> A
  A["Akce<br/>handle(Actor, Input): Result"]
  A --> POL["Policy<br/>(Actor × zdroj)"]
  A --> TX["DB transakce"]
  TX --> M["Modely + job_events + audit_log"]
  A --> EV["Doménové události<br/>(po commitu)"]
  EV --> N["Notifikace, render PDF,<br/>přepočet stavu úhrady"]
```

- `Actor` je hodnotový objekt: `user(User, Membership)`, `portal(PortalLink)`, `ai(User, Membership, DictationId)`, `system(Company)`. AI actor má **průnik** oprávnění uživatele a allowlistu AI (jen akce s `#[AiTool(draftOnly: true)]` a čtecí dotazy).
- Vstup akce je readonly DTO s atributy validace; z téhož DTO se generuje JSON schema pro AI nástroj a (přes FormRequest) OpenAPI. Jeden popis vstupu, tři použití.
- Každá akce vrací výsledek, zapisuje audit log (`actor`, akce, vstup bez citlivých polí, výsledek) a nese volitelný `idempotencyKey` (tabulka `idempotency_keys` s výsledkem, TTL 7 dní).
- Diktát v MVP: `TranscribeDictation` (audio → text) → `DraftFromDictation` (text → structured output s JSON schema návrhu nabídky/zakázky) → **náhled v UI** → uživatel potvrdí → UI zavolá `CreateQuoteDraft`/`CreateJob` stejně jako ruční formulář. AI v MVP tedy nevolá zápisové akce vůbec, jen vrací návrh vstupu. Plný asistent (fáze po MVP) dostane nástroje z registru.

### 2.4 Oprávnění

Jedno místo: Policy třídy volané z akce (`$this->authorize($actor, 'issue', $document)`), ne kontroly v controllerech.

| Actor | Vidí | Smí |
|---|---|---|
| Vlastník | vše ve firmě | vše |
| Člen | zakázky, kde má `JobAssignment`, a jejich termíny, fotky, poznámky, protokol | poznámky, fotky, termíny svých zakázek, podpis protokolu u zákazníka, ruční změnu stavu svých zakázek. Ne nabídky s cenami, doklady, platby, nastavení, předplatné. |
| Portál | jen zakázku a příjemce z `PortalLink` | zobrazit, schválit/odmítnout revizi (s kódem), podepsat protokol (s kódem), poslat zprávu/fotku |
| AI | průnik s uživatelem, jen allowlist | koncepty, čtení |
| System | jedna firma v `CompanyContext` | joby (upomínky, expirace trialu) |

Filtrování seznamů pro člena řeší dotazový scope `visibleTo(Actor)` na `Job`, a protože RLS řeší jen firmu, je to aplikační vrstva s vlastním testem matice oprávnění (tabulkový test: role × akce × očekávaný výsledek).

Režim jen pro čtení po konci trialu (Q41): middleware `EnsureCompanyCanWrite` před každou zápisovou akcí kromě allowlistu (export, platba předplatného, smazání účtu). `SubmitEnquiry` z profilu se přijme vždy, ale zakázka dostane příznak `hidden_until_paid`; S6 (skrytí formuláře po 7 dnech) je výpočet v Blade šabloně profilu.

### 2.5 Stav zakázky z událostí (ADR 0002 → návrh ADR 0014)

Tabulka `job_events` (append-only): `type`, `payload`, `actor`, `occurred_at`. Typy, které mění stav:

| Událost | Navržený stav |
|---|---|
| `job_created` (ručně) | poptávka nebo domluveno (podle volby ve formuláři) |
| `enquiry_received` (profil/widget) | poptávka |
| `quote_revision_sent` | nabídnuto |
| `quote_revision_approved` | domluveno |
| `quote_rejected` (všechny nabídky zakázky odmítnuté) | ztraceno (důvod `customer_rejected`) |
| `appointment_started` nebo první fotka/poznámka v den termínu | probíhá |
| `handover_signed` | dokončeno |
| `status_overridden` | libovolný (včetně ztraceno/zrušeno s `CloseReason`) |

`JobStatusPolicy::next(current, event)` je čistá funkce: automatický přechod platí jen dopředu podle pořadí `enquiry < quoted < agreed < in_progress < completed` a nikdy z `lost`/`cancelled`. `jobs.status` je cache výsledku, přepočítaná v téže transakci jako událost. Stav úhrady (`jobs.billing_state`) je samostatný sloupec přepočítaný po vystavení dokladu, platbě a dobropisu podle S3 („všechny vystavené doklady plně uhrazené“), viz nesouhlas N1.

## 3. Datový model

### 3.1 ER diagram (MVP)

```mermaid
erDiagram
  users ||--o{ memberships : ""
  companies ||--o{ memberships : ""
  companies ||--o| subscriptions : ""
  companies ||--o| public_profiles : ""
  companies ||--o{ customers : ""
  companies ||--o{ number_series : ""
  companies ||--o{ saved_items : ""
  customers ||--o{ jobs : ""
  jobs ||--o{ job_events : ""
  jobs ||--o{ job_assignments : ""
  memberships ||--o{ job_assignments : ""
  jobs ||--o{ appointments : ""
  memberships ||--o{ appointments : "pracovník"
  jobs ||--o{ job_notes : ""
  jobs ||--o{ attachments : "fotky"
  jobs ||--o| handover_protocols : ""
  jobs ||--o{ quotes : ""
  quotes ||--o{ quote_revisions : ""
  quote_revisions ||--o{ line_items : ""
  quote_revisions ||--o| quote_approvals : ""
  jobs |o--o{ documents : "volitelně"
  customers ||--o{ documents : ""
  number_series ||--o{ documents : ""
  documents ||--o{ document_lines : ""
  documents ||--o{ document_vat_summaries : ""
  documents |o--o{ documents : "dobropis / vyúčtování zálohy"
  documents ||--o{ payment_allocations : ""
  payments ||--o{ payment_allocations : ""
  documents ||--o{ reminders : ""
  documents ||--o{ document_artifacts : "PDF, ISDOC"
  jobs ||--o{ portal_links : ""
  portal_links ||--o{ portal_codes : ""
  jobs ||--o| job_contacts : ""
  companies ||--o{ audit_log : ""
  companies ||--o{ dictations : ""
```

Poznámky ke klíčovým tabulkám:

- `users` (bez `company_id`), `memberships (user_id, company_id, role)` – M:N podle Q14, unikát `(user_id)` v MVP vynucuje „uživatel v jedné firmě“ a jde jednoduše zrušit.
- `companies`: IČO, DIČ, `vat_payer`, bankovní účet (číslo + kód banky, IBAN počítaný), logo, barva, `locale`, `trial_ends_at`, `read_only_since`.
- `customers`: `kind` (osoba/firma/SVJ), jméno, IČO, DIČ, fakturační adresa, e-mail, telefon (E.164), `normalized_email`, `normalized_phone` pro párování, `search_vector`.
- `jobs`: `customer_id`, `title`, `status`, `billing_state`, `source`, `close_reason_code`, `close_reason_note`, `job_site` (adresa jako sloupce), `hidden_until_paid`.
- `job_contacts`: kontaktní osoba zakázky (S5).
- `appointments`: `job_id`, `membership_id`, `during tstzrange` s GiST indexem. Kolize termínů jednoho pracovníka UI jen zobrazí jako varování; `EXCLUDE` constraint záměrně ne, protože řemeslník dvě věci v jednom čase plánuje vědomě (zaměření cestou na jinou zakázku).
- `attachments`: obsahově adresované úložiště (sha256), `kind` (photo, signature, logo), EXIF čas, rozměry.
- `line_items`: patří revizi nabídky; `document_lines` patří dokladu. Dvě tabulky, protože doklad je neměnný a nesmí sdílet řádky s nabídkou.

### 3.2 Neměnnost a číslování dokladů (ADR 0003 → návrh ADR 0015)

- `documents`: `type` (invoice, advance_invoice, payment_tax_document, credit_note), `status` (draft, issued), `series_id`, `number`, `uuid`, `issued_at`, `taxable_supply_date` (DUZP), `due_date`, `variable_symbol`, `supplier_snapshot jsonb`, `buyer_snapshot jsonb`, `vat_regime`, `totals` (sloupce v haléřích), `related_document_id` (dobropis → faktura, daňový doklad → zálohová, faktura → odečtené zálohy přes `document_deductions`), `job_id` (jediný měnitelný sloupec po vystavení).
- `number_series (company_id, document_type, year, format, next_value)`; přidělení pod `SELECT … FOR UPDATE` v transakci vystavení. Unikát `(company_id, series_id, number)`.
- Trigger `documents_immutable` odmítne `UPDATE` obsahových sloupců a jakýkoli `DELETE` u vystaveného dokladu; totéž pro `document_lines` a `document_vat_summaries`. Aplikační role nemá právo trigger vypnout.
- Artefakty (`document_artifacts`: kind, storage key, sha256, renderer version) se vygenerují jednou po vystavení. Opakované stažení vrací stejný soubor. Pokud se změní šablona, staré doklady se nepřegenerují.
- Uchování 10 let: smazání firmy (Q41, GDPR) maže osobní data zákazníků mimo doklady, vystavené doklady a jejich artefakty se archivují do konce lhůty (právní titul: zákonná povinnost řemeslníka; v podmínkách popsat). Viz otevřená otázka O3.

### 3.3 Platby (ADR 0004)

- `payments (company_id, amount, received_on, source: manual|bank, bank_reference, note)` a `payment_allocations (payment_id, document_id, amount)`. Jedna platba může pokrýt víc dokladů (bankovní párování později), jeden doklad víc plateb.
- `documents.paid_amount` a `payment_state` (unpaid, partial, paid, overpaid) jsou odvozené sloupce přepočítané akcí v téže transakci.
- Platba zálohové faktury u plátce DPH vyvolá vystavení `PaymentTaxDocument` (Q16). Konečná faktura odečte zálohy přes `document_deductions` (ISDOC `TaxedDeposits`/`NonTaxedDeposits`).
- Odebrání platby je povolené (překlep), protože platba není doklad; zapíše se do audit logu. Pokud už vznikl daňový doklad k platbě, odebrání vyžaduje dobropis k němu (akce to nabídne).

### 3.4 Revize nabídek (ADR 0006)

- `quotes (job_id, title, status: draft|sent|approved|rejected|superseded, current_revision_id)`.
- `quote_revisions (quote_id, revision_no, status: draft|sent, sent_at, valid_until, totals, note)`; řádky v `line_items`. Revize je editovatelná, dokud není odeslaná; odesláním se zamkne (trigger jako u dokladů). Úprava odeslané nabídky = nová revize ve stavu draft zkopírovaná z poslední.
- `quote_approvals (quote_revision_id, decision: approved|rejected, comment, signer_name, verified_via, ip, user_agent, decided_at)`. Unikát na `quote_revision_id`; portál smí schválit jen `current_revision_id`, jinak 409 „nabídka se mezitím změnila“.
- Varianty (druhá vlna) půjdou jako `quote_revision_options` bez změny tohoto modelu.

### 3.5 Multi-tenancy (návrh ADR 0011)

- Každá tabulka s daty firmy má `company_id` (i podřízené jako `line_items`, kvůli RLS bez joinů). Složené cizí klíče `(company_id, job_id) → jobs(company_id, id)` znemožní odkaz napříč firmami už v DB.
- RLS politika na všech firemních tabulkách; aplikační role bez `BYPASSRLS`.
- ID: `bigint` identity interně, ven `ulid` (veřejná ID v URL a API), aby nešlo odhadovat počty a sekvence.

## 4. Struktura monorepa

```
remeslobot/
├─ apps/
│  ├─ api/              # Laravel 13 (composer). Blade: profil, e-maily. Typst šablony dokladů.
│  │  ├─ app/Domain/<Modul>/{Actions,Queries,Models,Policies,Events,Enums,Data}
│  │  ├─ app/Http/{Controllers,Requests,Resources}   # tenké adaptéry
│  │  ├─ app/Ai/                                      # registr nástrojů, prompty diktátu
│  │  ├─ resources/typst/                            # šablona dokladu a protokolu
│  │  ├─ openapi.json                                # generované, commitované
│  │  └─ tests/{Unit,Feature,Arch,Golden}
│  ├─ app/              # Vite + React SPA (aplikace + portál), PWA
│  ├─ widget/           # loader.js (< 15 kB) + iframe stránka formuláře
│  └─ web/              # marketingový web (Q37), přesun po MVP
├─ packages/
│  ├─ api-client/       # generované typy + openapi-fetch klient + query klíče
│  ├─ ui/               # shadcn nad @base-ui/react, Tailwind preset, ikony
│  ├─ i18n/             # zdrojové texty cs (ICU MessageFormat), sdílené app + widget
│  └─ config/           # tsconfig, eslint, prettier
├─ infra/               # Dockerfile, compose (dev, prod), Caddyfile, zálohy, wizard
├─ docs/                # CONTEXT.md, adr/, research/
├─ AGENTS.md            # příkazy, konvence, mapa modulů
└─ pnpm-workspace.yaml, package.json, mise.toml, .github/
```

Hranice:
- `apps/app` smí importovat `packages/*`, nikdy `apps/api` ani `apps/widget`.
- `packages/api-client` je jediné místo, kde žijí typy API. Je generovaný (`pnpm gen:api` = `php artisan scramble:export` → `openapi-typescript`), ručně se v něm píší jen query klíče a malé helpery. CI regeneruje a vyžaduje nulový diff.
- `packages/ui` nesmí znát doménu (žádné „InvoiceCard“); doménové komponenty patří do `apps/app/src/features/<modul>`.
- E-mailové texty jsou v Laravelu (lang/cs), UI texty v `packages/i18n`. Q19 „i18n od začátku“ = žádný text natvrdo v komponentách (lint pravidlo), ale v MVP jen jeden jazyk.
- pnpm workspaces bez Turborepa. Composer jen v `apps/api`. Verze nástrojů v `mise.toml` (PHP 8.5, Node 26 LTS, pnpm 12).

## 5. Co převzít ze starého kódu

Ověřoval jsem spikem 30. 10. 2026 ve scratch adresáři (kód zkopírovaný a spuštěný Node 24 s fixture dokladem; ARES dotazem na živé API). Starý backend jsem spustit nemohl (lokálně chybí PHP a Docker neběží), takže u PHP kódu jde o čtení a ověření chování proti živé službě.

| Co | Kde | Výsledek ověření | Verdikt |
|---|---|---|---|
| Výpočet CZ IBAN z čísla účtu | `standa-web/src/utils/invoicePdf.ts` `toCzIban` (a kopie v `backend/backend/scripts/pdf-renderer/render.js`) | **Funguje.** `19-2000145399/0800` → `CZ6508000000192000145399` (shoda s příkladem ČNB). | Převzít algoritmus do PHP (`Iban::fromCzAccount`) + testy. |
| SPD řetězec pro QR platbu | `invoicePdf.ts` `buildSpdString` | **Chyba.** Zpráva s `*` (`Faktura 2026*001`) rozbije formát, protože se `*` nekóduje na `%2A`. MSG se nezkracuje na 60 znaků, X-VS se nevaliduje (max 10 číslic). Chybí `RN` (jméno příjemce). | Převzít strukturu, přepsat s escapováním a limity podle qr-platba.cz; golden test. |
| ISDOC export | `standa-web/src/utils/invoiceIsdoc.ts` | **Nevalidní proti XSD ISDOC 6.0.2.** XML je well-formed, ale: `Note` je za `LocalCurrencyCode` (schema má opačné pořadí), chybí povinné `CurrRate` a `RefCurrRate`, `PostalAddress` nemá povinné `BuildingNumber` a `Country/Name`. UUID se generuje znovu při každém exportu. Neumí § 92e (`LocalReverseCharge`), zálohy (`TaxedDeposits`), typy dokladu 2/4/5, DUZP odlišné od data vystavení. Částky počítá z floatu shora po řádcích. Generuje se v prohlížeči. | **Nepřebírat kód, jen mapování jednotek** (`UNIT_MAP`: ks→C62, m²→MTK, hod→HUR…). Napsat `IsdocWriter` v PHP nad snapshotem, test validací proti oficiálnímu XSD 6.0.2 (vendorovat z github.com/isdoc/schema). |
| ARES lookup | `backend/backend/src/service/AresService.php` | **Funguje.** Endpoint `ares.gov.cz/ekonomicke-subjekty-v-be/rest/ekonomicke-subjekty/{ico}` vrací pro 27082440 všechna pole, která služba čte; spisová značka se najde v `dalsiUdaje` (zdroj `vr`). Kontrola checksumu IČO je správná. Drobnosti: zahazuje `cisloOrientacniPismeno`, část obce a městský obvod („Praha“ místo „Praha 7“), PSČ přichází jako číslo. Nevyužívá `seznamRegistraci.stavZdrojeDph`, ze kterého jde předvyplnit „plátce DPH“ při onboardingu. | Převzít logiku (checksum, mapování adresy, spisová značka) do Laravel HTTP klienta, doplnit písmeno, obvod a DPH; cache odpovědi 24 h. Limit MF: omezení při > 500 dotazech/min. |
| Validace IČO na klientu | `standa-web/src/utils/validateIco.ts` | Čteno, stejný algoritmus jako PHP. | Převzít do `apps/app` (okamžitá validace formuláře). |
| PDF dokladu | `invoicePdf.ts`, `quotePdf.ts`, `scripts/pdf-renderer/render.js` | Dvě kopie kreslení souřadnicemi přes pdf-lib (FE a Node služba). Funguje, ale layout je natvrdo a částky se formátují zaokrouhlením na koruny (`formatMoney` v `render.js` dělá `Math.round`, tedy haléře na PDF chybí). | **Nepřebírat.** Nová Typst šablona. Převzít jen fonty (Inter) a pořadí bloků jako vzor. |
| Widget loader | `standa-web/public/remeslobot-widget.js` (107 ř.) | Čteno: Shadow DOM, iframe, kontrola `event.origin`, výška přes postMessage. | Převzít jako základ `apps/widget/loader.js`, doplnit Turnstile v iframe a fotky. |
| Texty nápovědy | `knowledge-base/cs/*`, `standa-web/src/docs/features/*.md` | Obsah popisuje starý model (sklad, AI kredity, kalkulace). | Převzít jako surovinu pro nápovědu a onboarding, přepsat podle CONTEXT.md po MVP. |
| E-mailové šablony | `backend/backend/src/templates/emailTemplates.php` | Funkční HTML layout s preheaderem a dark mode meta. | Převzít layout do Blade komponenty `x-mail.layout`, texty přepsat. |
| Turnstile ověření | backend (podle auditu korektní důvěra proxy) | Nečteno do hloubky. | Laravel má balíčky; napsat znovu (30 řádků) s testem. |

Shrnutí: nejcennější je **znalost formátů** (mapování jednotek, IBAN, struktura ISDOC/SPD, mapování ARES), ne kód. Tvrzení auditu „ISDOC faktury s QR platbou“ jako hodnotná funkce platí jen pro funkci, ne pro implementaci: ISDOC by import v účetním softwaru se striktní validací pravděpodobně odmítl.

## 6. Testovací strategie a CI

### 6.1 Vrstvy

| Vrstva | Nástroj | Co | TDD |
|---|---|---|---|
| Čistá logika | Pest unit | `DocumentTotals`, `JobStatusPolicy`, `SpaydBuilder`, `Iban`, `NumberFormat`, `CustomerMatcher`, `IcoValidator` | **Ano, vždy test první.** Tabulkové testy. |
| Golden | Pest | Sada ~15 dokladů (plátce, neplátce, § 92e, záloha + daňový doklad + vyúčtování, dobropis, haléřové zaokrouhlení) → očekávané totals, ISDOC (validace XSD + snapshot), SPD řetězec, text extrahovaný z PDF | Ano, sadu ověří účetní (O1) před fází 3. |
| Akce | Pest feature s Postgres | každá akce: úspěch, oprávnění (matice rolí), idempotence, události, audit | Ano. |
| Izolace firem | Pest feature | generovaný test: pro každý endpoint a akci pokus o přístup k ID jiné firmy → 404; RLS test přímým SQL bez kontextu → 0 řádků | Povinný, rozšiřuje se automaticky ze seznamu rout. |
| Architektura | Pest arch | modely s `company_id` mají trait, tabulky mají RLS, controllery nevolají modely přímo, `#[AiTool]` jen na draft akcích, žádné `env()` mimo config, žádné `DB::raw` s interpolací | — |
| Kontrakt | CI job | regenerace `openapi.json` a klienta, nulový diff; `oasdiff` breaking change hlášení na PR | — |
| Frontend | Vitest + Testing Library | hooky, formuláře, outbox (fake IndexedDB), formátování | Ano pro outbox a výpočty náhledu. |
| E2E | Playwright | 6 klíčových toků: onboarding → první faktura; poptávka z widgetu → zakázka; nabídka → portál → schválení s kódem; záloha → platba → daňový doklad → faktura s odečtem; offline poznámka → sync; člen nevidí finance | Píše se s ticketem toku. |
| Statická analýza | Larastan (max), Pint, ESLint, `tsc -b`, size-limit (widget) | — | — |

### 6.2 CI (GitHub Actions)

- `api` (při změně `apps/api/**`): composer cache → Pint check → Larastan → Pest `--parallel` se službami `postgres:18` a `redis` → arch testy.
- `web` (při změně `apps/app|widget/**`, `packages/**`): pnpm cache → `tsc -b` → ESLint → Vitest → build → size-limit.
- `contract` (při změně API nebo klienta): regenerace + diff + oasdiff.
- `e2e` (na PR s labelem `e2e` a vždy na `main`): `docker compose -f infra/compose.ci.yml up` → Playwright.
- `image` (na `main`): build, Trivy scan (fail na kritické CVE), push do GHCR s tagem `sha-*` a digestem.
- `deploy` (ruční `workflow_dispatch` nebo tag): SSH na server, `docker compose pull` konkrétního digestu, `php artisan migrate --force` jako jednorázový kontejner, health check, při selhání návrat na předchozí digest.
- Renovate: PHP base image a patch verze s automerge po zelené CI; ostatní týdně v jednom PR.
- Branch protection: povinné `api`, `web`, `contract`; merguje uživatel (Q5).

Pravidlo pro tickety: každé AC s logikou má test napsaný před implementací; PR bez testu u akce nebo čisté funkce neprojde review skillem. UI-only ticket (layout) test nepotřebuje, ale musí projít e2e, pokud se dotkne klíčového toku.

## 7. Plán fází až po MVP

Každá fáze = GitHub milník. Odhad je pro jednoho vývojáře s agenty a slouží jen k řazení.

| Fáze | Milník | Obsah | Hotovo, když |
|---|---|---|---|
| 0 | **Walking skeleton v EU** | monorepo, mise, Laravel 13 + Pest + Larastan, SPA s generovaným klientem, Postgres s RLS a `CompanyContext`, registrace e-mailem (kód), jedna akce `CreateCustomer` přes celý řetězec (UI → API → akce → DB → seznam), CI všech jobů, Docker image, Hetzner server přes wizard, Caddy TLS, zálohy DB do Object Storage s testem obnovy, Sentry/log, `AGENTS.md` | na `app.<staging-doména>` jde zaregistrovat, založit zákazníka a vidět ho; CI zelená; obnova zálohy vyzkoušená |
| 1 | **Firma, lidé, přihlášení** | onboarding s ARES (IČO → firma, plátce DPH), Google přihlášení, e-mail kód, členství a pozvánka člena, matice oprávnění, audit log, nastavení firmy (logo, barva, účet), i18n kostra | vlastník pozve člena; člen vidí jen přiřazené (zatím prázdné) zakázky |
| 2 | **Zákazníci a zakázky** | zákazníci (ARES, hledání s diakritikou), zakázky se stavy a `job_events`, ruční přepis, ztraceno/zrušeno s důvodem, místo realizace, kontaktní osoba, přiřazení, poznámky, fotky (upload, re-encode), timeline | `JobStatusPolicy` pokrytá tabulkovým testem; zakázka „koupelna Novák“ projde stavy ručně |
| 3 | **Doklady a platby** | `DocumentTotals`, číselné řady, koncept → vystavení, faktura, zálohová, daňový doklad k platbě, dobropis, § 92e, `IsdocWriter`, `SpaydBuilder`, Typst PDF/A-3 s ISDOC, platby a alokace, stav úhrady, rychlá faktura bez zakázky a dodatečné přiřazení, duplikace, uložené položky, upomínka, export ISDOC/CSV pro účetní | golden sada ověřená účetní je zelená; ISDOC validní proti XSD; QR načte bankovní aplikace (ruční test ve 3 bankách) |
| 4 | **Nabídky a portál** | nabídky s revizemi, odeslání e-mailem (Firma přes Remeslobot, reply-to), portál s odkazem, otevření → notifikace, schválení s kódem, odmítnutí s komentářem, vícepráce, faktura z nabídky | e2e „nabídka → schválení → faktura“ zelené |
| 5 | **Kalendář, protokol, notifikace** | termíny s pracovníkem, týden/den pohled, iCal export, předávací protokol s podpisem prstem (canvas → PNG → Typst PDF), web push (VAPID), e-mailové notifikace, in-app přehled | podpis protokolu v portálu dokončí zakázku; push dorazí na Android i iOS (instalovaná PWA) |
| 6 | **Profil a formulář** | veřejný profil (Blade, SEO), poptávkový formulář na profilu, odkazu, QR a ve widgetu, Turnstile, fotky od zákazníka, párování zákazníka, přijmout/odmítnout poptávku | poptávka z widgetu na cizí stránce vytvoří zakázku a push |
| 7 | **PWA offline a diktát** | instalovatelná PWA, cache „dnešek“, outbox (poznámka, foto, stav), diktát (STT + structured output → náhled → potvrzení), AI log a limit nákladů na firmu | offline poznámka se po návratu signálu odešle jednou; diktát „koupelna Novák, obklady 12 m², 1 200 Kč za metr“ vytvoří koncept nabídky |
| 8 | **Předplatné a spuštění** | Stripe Billing (Cashier) s měsíční a roční cenou, trial 14 dní, režim jen pro čtení, S6, export dat firmy, smazání firmy, obchodní podmínky a zpracovatelská smlouva, onboarding < 5 min měřený, monitoring, produkční doména | **MVP**: cizí řemeslník projde onboarding až k zaplacené faktuře a zaplatí předplatné |

Pořadí 3 před 4 je záměrné: doklady jsou nejvíc legislativní a mají největší riziko chyby; nabídky na ně staví (`DocumentTotals`, položky). Fáze 7 je oddělitelná: pokud fáze 0–6 přesáhnou plán, MVP se spustí bez ní a fáze 7 přijde jako první aktualizace (N4, přijato).

## 8. Rizika a otevřené otázky

### Rizika

| Riziko | Dopad | Zmírnění |
|---|---|---|
| Legislativa dokladů (§ 92e, zálohy, daňový doklad k platbě, zaokrouhlení) | chybné doklady = ztráta důvěry, oprava jen dobropisem | golden sada ověřená účetní před fází 3; ISDOC XSD validace v CI |
| Rozsah MVP pro jednoho vývojáře | MVP se protáhne | fáze 7 oddělitelná; každá fáze nasazená na staging |
| iOS PWA: přihlášení, push a úložiště | uživatel na iPhonu se nepřihlásí v instalované aplikaci nebo nedostává push | přihlášení kódem místo odkazu (N2); onboarding vysvětlí „Přidat na plochu“ pro push |
| Scramble 0.x | ztráta generování specifikace | commitovaná spec; nouzově ruční údržba |
| RLS + Laravel | zapomenutý reset kontextu ve workeru | job middleware s `finally`, test „job bez kontextu nevidí nic“ |
| AI náklady a prompt injection | útraty, únik dat | diktát nemá nástroje (jen structured output), měsíční limit na firmu, log; obsah z formuláře nikdy nejde do promptu s daty firmy |
| Spam přes veřejný formulář | zahlcení řemeslníka | Turnstile, rate limit na IP a firmu, honeypot, limit fotek |
| Laravel 14 upgrade v 2027 | práce navíc | Rector/Shift, upgrade do Q2 2027 |
| Jediný server | výpadek | zálohy každou hodinu (WAL archivace přes pgBackRest nebo `pg_dump` + Object Storage), obnova do 2 h dokumentovaná a vyzkoušená; HA až podle zákazníků |

### Otevřené otázky

- **O1** Kdo ověří golden sadu dokladů (účetní/daňový poradce) a kdy? Bez toho nezačít fázi 3.
- **O2** Daňový doklad k přijaté platbě v režimu § 92e: vzniká povinnost a jak vypadá? Ověřit s účetní.
- **O3** Smazání firmy vs. 10letá archivace dokladů: kdo je správce archivu po smazání účtu? Navrhuji: před smazáním povinný export, pak smazat vše; povinnost archivace nese řemeslník. Rozhodne právník.
- **O4** Předplatné Remeslobotu: kdo vystavuje daňové doklady za předplatné (Stripe Invoicing, nebo Remeslobot vlastní fakturací jako „firma 0“)? Doporučuji vlastní fakturaci: dogfooding a české náležitosti.
- **O5** Doména pro staging a pro e-maily (SPF, DKIM, DMARC na `remeslobot.cz`).
- **O6** Podpis prstem na protokolu: stačí jako „prostý elektronický podpis“? Pro MVP ano, s uloženým kontextem (čas, IP, kód).
- **O7** Limit AI nákladů na firmu v ceně tarifu (např. 60 min diktátu měsíčně)?
- **O8** SMS kanál pro odkaz do portálu a kód (Q31 říká později, ale kód k citlivým akcím u zákazníka bez e-mailu potřebuje SMS). V MVP jen e-mail, nebo zákazník bez e-mailu podepisuje jen na místě?

## 9. Nesouhlas

Body seřazené podle dopadu. U každého je, s čím nesouhlasím, proč a co navrhuji místo toho.

**N1. Peníze nepatří do lineárního stavu zakázky** (Q13, Q39, S3, ADR 0002, CONTEXT.md „Stav zakázky“). *Přijato uživatelem 30. 10. 2026.*
Stav „poptávka → … → dokončeno → vyfakturováno → zaplaceno“ míchá dvě nezávislé osy. Zálohová faktura (Q16) se vystavuje a platí před prací: podle S3 by zakázka se zaplacenou zálohou byla „zaplacená“ dřív, než začala, nebo by vystavení zálohy přeskočilo „probíhá“. Vícepráce (S2) po zaplacení zakázku vrací zpět a přechod dozadu odporuje automatice „jen dopředu“. Návrh: workflow končí „dokončeno“ (plus ztraceno/zrušeno) a **stav úhrady** (nic / k úhradě / po splatnosti / uhrazeno) je samostatná odvozená osa. UI ji může ukázat jedním štítkem. → ADR 0014.

**N2. Magic link pro přihlášení řemeslníka a Apple v MVP** (Q33). *Přijato uživatelem 30. 10. 2026.*
Na iOS má aplikace přidaná na plochu jiné úložiště než Safari. Odkaz z e-mailu se otevře v Safari a přihlásí Safari, ne PWA, kterou persona (OSVČ na mobilu) používá. Navrhuji 6místný kód e-mailem (funguje všude a stejný mechanismus slouží portálu). Sign in with Apple pro web vyžaduje placený Developer Program, nemá ho vestavěný Socialite a relay e-maily komplikují pozvánky. Pravidlo App Store 4.8 se na web nevztahuje. Odložit k nativní aplikaci. → ADR 0017.

**N3. Automatické párování zákazníka z veřejného formuláře** (Q38).
Formulář vyplňuje kdokoli. Když se zakázka podle zadaného e-mailu nebo telefonu automaticky přiřadí existujícímu zákazníkovi, cizí člověk může podstrčit poptávku pod jiného zákazníka a při přijetí může dostat odkaz do portálu na jeho jméno. Shoda telefonu navíc bývá sdílená (rodina, firma). Návrh: automaticky přiřadit jen při přesné shodě normalizovaného e-mailu a **nikdy nepřepisovat** údaje existujícího zákazníka daty z formuláře. Shoda jen telefonu nebo jména = návrh „možná je to Jan Novák“, který řemeslník potvrdí při přijetí poptávky. Údaje z formuláře se uloží na zakázku, ne na zákazníka.

**N4. Rozsah MVP** (Q10, Q22, Q24). *Přijato uživatelem 30. 10. 2026: fáze 7 (offline fronta a diktát) je oddělitelná a pokud fáze 0–6 přesáhnou plán, MVP se spustí bez ní.*
MVP obsahuje 9 velkých celků a k tomu offline frontu a AI diktát. Ty dva jsou nejdražší a nejméně jisté (iOS úložiště, čeština v STT). Nenavrhuji je vyřadit, ale v plánu jsou až ve fázi 7 a jsou oddělitelné. Pokud fáze 0–6 přesáhnou plán, doporučuji spustit bez nich a dodat je jako první aktualizaci. Rozhodnutí o tomto spínači by mělo padnout v grillingu teď, ne pod tlakem.

**N5. Premisa ADR 0001, že ISDOC a QR jsou „ověřené kusy“ k převzetí.**
Spike ukázal, že ISDOC export je proti XSD 6.0.2 nevalidní (pořadí `Note`, chybí povinné `CurrRate`, `RefCurrRate`, `BuildingNumber`, `Country/Name`), UUID se mění s každým exportem a neumí § 92e ani zálohy. SPD se rozbije `*` ve zprávě a nehlídá délky. PDF zaokrouhluje částky na koruny. Generuje se v prohlížeči. Převzít jde algoritmus IBAN, mapování jednotek a ARES mapování; implementace dokladů vznikne znovu na serveru s testy proti XSD. ADR 0001 bych upravil na „přebíráme ověřené znalosti a jen ty kusy kódu, které projdou testem“ (v praxi IBAN a ARES).

**N6. Smazání po 12 měsících nečinnosti vs. 10letá archivace** (Q41 a výchozí předpoklad „uchování 10 let“).
Obojí současně platit nemůže. Pokud Remeslobot doklady smaže, řemeslník přijde o archiv, který musí ze zákona držet. Pokud je drží, není to smazání a musíme mít právní titul. Návrh: povinnost archivace nese řemeslník; před smazáním (na žádost i po nečinnosti) dostane opakovaně export (PDF + ISDOC + CSV) a upozornění, a teprve pak se maže vše. Potvrdit s právníkem (O3).

**N7. Revize: zákazník vidí „poslední“ revizi** (ADR 0006, CONTEXT.md „Revize“).
Formulace „každá úprava odeslané nabídky vytvoří novou revizi a zákazník vidí vždy tu poslední“ by znamenala, že rozpracovaná úprava je hned vidět v portálu. Navrhuji upřesnit: úprava vytvoří novou revizi jako **koncept**, zákazník vidí **poslední odeslanou** a schválit jde jen aktuální odeslanou (jinak 409). Je to upřesnění, ale mění to model (`status` revize).

**N8. Člen a „čas“** (Q14 vs. Q10).
Q14 dává členovi „čas“, Q10 ale řadí „čas a náklady“ až do pozdější vlny. V návrhu čas v MVP není. Potřebuje rozhodnutí, aby z toho nevznikl ticket navíc.

**N9. SMS později, ale kód pro citlivé akce v portálu potřebuje kanál** (Q31 vs. Q17, ADR 0005).
Zákazník bez e-mailu (běžné u starších lidí) nedostane ani odkaz, ani ověřovací kód. Návrh pro MVP: bez e-mailu jen podpis a schválení na místě v telefonu řemeslníka (ověřeno přítomností, uloží se kontext). SMS kredit přidat současně s SMS notifikacemi.

**N10. Drobnosti v researchi** (`docs/research/02`), ne v rozhodnutích:
- Portál přes `URL::temporarySignedRoute`: nejde jednotlivě zneplatnit → náhodný token (ADR 0021).
- ClamAV v topologii: pro MVP s obrázky nahrazuji re-encodováním obrázků, viz 2.1.
- pgvector: v MVP nepotřebujeme, přidat s asistentem.
- Pojmenování `tenant_id`/`TenantContext`: CONTEXT.md říká „Avoid: tenant“, v kódu tedy `company_id` a `CompanyContext`.
- CVE-2026-115560 neexistuje v registru MITRE.

S ostatním souhlasím: zakázka jako centrum (ADR 0002 kromě N1), neměnné doklady a atomické číslování (0003), platba jako entita (0004), zákazník bez účtu (0005), AI jen přes doménové akce (0007), online platby až ve druhé vlně (0008, zatím `proposed`) a žádná daňová evidence (0009).

## Spike (scratch)

Adresář `/private/tmp/claude-501/-Users-tomaslachmann-Desktop-work-Personal-Standaweb/aee80a74-77d7-4ad7-a666-0cacb348b2a7/scratchpad/spike/` (dočasný, mimo repo). Ověřil:
1. `toCzIban` dává správný IBAN pro příklad ČNB.
2. `buildSpdString` nekóduje `*` ve zprávě (výstup `MSG:Faktura 2026*001 Novák` rozdělí atribut).
3. `generateInvoiceIsdoc` dává well-formed XML (xmllint), ale pořadí a povinné elementy neodpovídají XSD 6.0.2 (porovnáno se sekvencí z oficiálního `isdoc-invoice-6.0.2.xsd`; validaci přímo proti XSD jsem nepouštěl, schéma jsem nestahoval). Ověření XSD validací je první test fáze 3.
4. ARES REST pro IČO 27082440 vrací pole, která `AresService` čte, včetně spisové značky v `dalsiUdaje` a `seznamRegistraci.stavZdrojeDph`.
