# 02 – Stack a framework pro rewrite Remeslobotu

*Stav k 30. 10. 2026. Verze a data jsou ověřené z primárních zdrojů (odkazy v textu a na konci). Kde zdroje nesouhlasí nebo jde o sekundární zdroj, je to uvedené.*

## TL;DR

| Oblast | Doporučení | Jistota |
|---|---|---|
| A) Backend | **Laravel 13** (PHP 8.5), single-DB `tenant_id` přes vlastní global scope (bez stancl/tenancy), Sanctum (SPA cookie), Horizon, Pest, Cashier, `laravel/ai`, Boost | vysoká (~80 %) |
| B) Runtime | **php-fpm (oficiální `php:8.5-fpm`) + Caddy** v Dockeru; FrankenPHP jen v klasickém režimu jako rovnocenná alternativa; worker mode/Octane až při změřené potřebě; mod_php ne | střední (~65 %) |
| C) Frontend | **Ponechat React SPA (Vite) + typovaný klient generovaný z OpenAPI** (Scramble → openapi-typescript/openapi-fetch + React Query); widget jako samostatný mini-bundle; UI jen **shadcn ve variantě Base UI** | střední-vysoká (~70 %) |
| D) Databáze | **PostgreSQL 18** (19 až po prvních minor verzích), `unaccent` + `pg_trgm` pro češtinu, RLS jako druhá pojistka, pgvector pro AI | vysoká (~75 %) |
| E) Monorepo | `apps/api`, `apps/app`, `apps/widget`, `packages/api-client`, `packages/ui`; **pnpm workspaces bez Turborepa**; GitHub Actions s path filtry + kontrakt-diff job | vysoká (~80 %) |

---

## Kontext: co dnes máme

- `remeslobot-php` je ~3 600 řádků ve 20 souborech (Container, Routing, Http, Security, Database, OpenAPI generátor). Je to slušně navržené (atributy, cachovaný autowiring), ale **vše kolem** – fronty, scheduler, mail, billing, storage, migrace, factories, autorizace – je buď v aplikaci, nebo chybí. `backend/backend/composer.json` má `php: ^8.1`, `minimum-stability: dev`, PHPUnit 10 a framework z privátního VCS (`^0.0.25`).
- Frontend `standa-web` paralelně používá **@base-ui/react i ~20 balíčků @radix-ui/** – dvě knihovny primitiv pro tutéž věc. Klient API je generovaný balíček `@tomaslachmann/remeslobot-backend-openapi-client`.
- Provoz: Apache mod_php – po php2shell nejrizikovější varianta (viz B).

---

## A) Backend framework

### Ověřená fakta

- **Laravel 13** vyšel 17. 3. 2026, PHP 8.3–8.5, bugfixy do Q3 2027, security do **17. 3. 2028**; major verze každoročně ~Q1 (Laravel 14 tedy čekejme ~Q1 2027), slib „upgrade do jednoho dne". Laravel nemá LTS – politika je 18 m bugfix / 24 m security. [laravel.com/docs/13.x/releases]
- Laravel 13 přinesl **first-party Laravel AI SDK** (`laravel/ai`): agenti, tools, structured output, sub-agenti, middleware, perzistence konverzací, embeddings; dále nativní vektorové dotazy (`whereVectorSimilarTo`, PostgreSQL + pgvector), JSON:API resources, `Queue::route()`, atributy `#[Authorize]`, `#[Middleware]`, `#[Tries]`… [laravel.com/docs/13.x/releases], [laravel.com/docs/ai-sdk]
- **Prism PHP**: podle diskuse v repu a komunitního forku byl Prism vyřazen jako závislost `laravel/ai` a upstream zpomalil (jen sekundární zdroje) → pro nový kód brát `laravel/ai`, ne Prism. [github.com/prism-php/prism/discussions/1023]
- **Laravel Boost** – MCP server + guidelines/skills pro AI agenty (Claude Code podporovaný), tools jako Tinker, Search Docs, DB dotazy. [laravel.com/docs/boost]
- **Symfony**: 7.4 LTS bugfixy do 11/2028, security do 11/2029; 8.0 už EOL (07/2026), aktuální 8.1 (podpora do 01/2027), další LTS 8.4 ~11/2027. [symfony.com/releases], [symfony.com/blog/symfony-8-0-reaches-its-end-of-maintenance]. **Symfony AI** je ve verzi 0.x a označené jako experimentální (mimo BC promise). [packagist.org/packages/symfony/ai-agent]
- **stancl/tenancy v4**: dokumentace existuje, stabilní tag ověřit nelze (třetí strana tvrdí, že na Packagistu chybí); RLS podpora je „experimental". [v4.tenancyforlaravel.com/single-database-tenancy]
- **Scramble** (OpenAPI 3.1 z kódu, bez anotací): poslední vydání v0.13.x, README stále „early stage". [github.com/dedoc/scramble]
- **Wayfinder** (typované TS funkce pro routy/form requesty): routovací část stabilní a ve starter kitech, širší generace typů (modely, enumy, Inertia props) stále beta směrem k 1.0. [laravel.com/blog/laravel-wayfinder-…], [github.com/laravel/wayfinder]

### Srovnání

| Kritérium | Vlastní micro-framework | Laravel 13 | Symfony 7.4 LTS / 8.x |
|---|---|---|---|
| Multi-tenancy (1 DB, `tenant_id`) | ruční v každém DAO | global scope + trait (~40 ř.) nebo stancl v4 | Doctrine SQL filter + listener |
| SPA auth | vlastní | **Sanctum** (cookie SPA + tokeny) | security bundle, víc konfigurace |
| Fronty / scheduler | chybí/vlastní | Queue + **Horizon**, Scheduler v kódu, batches, unique jobs | Messenger + Scheduler (velmi dobré) |
| Migrace, factories | vlastní/žádné | migrace, **model factories**, seedery | Doctrine Migrations, Foundry (3rd party) |
| Testy | PHPUnit 10 | **Pest 4**/PHPUnit, `RefreshDatabase`, HTTP/queue/mail/storage fakes | PHPUnit, KernelTestCase, méně „fakes" |
| Mail | vlastní | Mailables, Markdown maily, `Mail::fake()` | Mailer (dobrý) |
| Stripe billing | ruční | **Cashier** (subscriptions, webhooky, trial, invoices) | nic first-party |
| Storage | vlastní S3 služba | Flysystem `Storage::`, temporary URLs | Flysystem bundle |
| Autorizace | `authz_require()` | **Policies/Gates** + `#[Authorize]` | Voters |
| OpenAPI → TS | vlastní generátor (funguje) | Scramble (+ openapi-typescript) / Wayfinder | API Platform (silné, ale vlastní paradigma) |
| LLM / agenti | nic | **`laravel/ai`** first-party | Symfony AI 0.x experimental |
| Podpora | jen ty | 2 roky na major, roční upgrady | **LTS 3 roky + 1 rok security** |
| AI-agent friendliness | agent musí číst tvůj kód | obrovský trénovací korpus + **Boost** | dobré, ale víc variant/konfigurace |
| Over-engineering riziko | nízké, ale vše píšeš sám | střední (magie, fasády) – řešitelné konvencí | vyšší ceremonie (DI config, Doctrine) |

### Doporučení: Laravel 13 (jistota ~80 %)

Pro jednoho vývojáře + AI agenty je rozhodující **počet věcí, které nemusíš psát ani testovat**: Cashier, Sanctum, Horizon, Pest fakes, factories, Policies a `laravel/ai` pokrývají cca 60–70 % „infrastruktury" Remeslobotu. Agenti generují idiomatický Laravel kód nejspolehlivěji ze všech PHP frameworků a Boost jim dodává verzově přesné guidelines. Symfony by dávalo delší podporu a čistší DI, ale za cenu víc kódu a absence billing/AI first-party balíčků. Vlastní framework má smysl jen tehdy, když je produkt framework – tady není; je to bus-factor 1 a agent ho nezná.

Konkrétní volby:
- **Tenancy**: *nepoužívat stancl/tenancy*. Single-DB stačí trait `BelongsToTenant` (global scope `where tenant_id = ?` + `creating` hook), `TenantContext` singleton nastavený v middleware ze Sanctum usera, test „každý model s `tenant_id` má trait" (architecture test v Pestu). Pro job/command explicitní `TenantContext::run($tenant, fn() => …)`. Jako druhou vrstvu Postgres RLS (viz D).
- **Auth**: Sanctum SPA cookie auth pro app (stejná registrovaná doména, `app.` + `api.` nebo jeden origin); **magic-link pro portál** jako podepsané URL (`URL::temporarySignedRoute`) → krátká session s omezeným scope (jen daná nabídka/zakázka); widget bez auth s rate limitem + turnstile/honeypot.
- **OpenAPI**: Scramble generuje spec z FormRequestů a API Resources → `openapi-typescript` + `openapi-fetch` (nebo Orval pro React Query hooky). Spec commitovat a v CI kontrolovat diff. Vlastní generátor PHP adaptérů zahodit – u Laravelu je zdrojem pravdy kód, ne YAML.
- **AI**: `laravel/ai` (agent s tools volajícími tytéž service třídy jako controllery, autorizace přes Policies). Inbound e-mail agent = webhook (Postmark/Mailgun inbound) → job → agent.
- **Kvalita**: Pint, Larastan (PHPStan) max level, Pest 4 + architecture testy, Rector.

**Rizika**: roční major upgrady (zmírnit: Shift/Rector, upgrade v Q2 po vydání); „magie" fasád – zmírnit konvencí (Actions/Services s DI, fasády jen v hranách); Scramble je 0.x – fallback je ručně udržovaná spec nebo Wayfinder; Laravel 13 security končí 03/2028, takže na 14 přejít během 2027.

---

## B) Runtime / SAPI

### php2shell (ověřeno)

- CVE-2026-109618 (use-after-free při OOM během parsování multipart těla) a CVE-2026-109619 (stará request-owned globální data použitá dalším requestem stejného workeru). Opraveno **21. 10. 2026** v 8.5.12 / 8.4.27 / 8.3.36 / 8.2.35. Zasažené jsou **všechny** SAPI (mod_php, FPM, CGI, FrankenPHP, LiteSpeed); **mod_php nejvyšší riziko** – exploit jedním neautentizovaným requestem ještě před aplikačním kódem. Exploitace pozorována už 17. 10. Dočasné mitigace: `memory_limit=-1` přes `php_admin_value`, vypnout `session.upload_progress`. NCSC-NL zmiňuje další CVE-2026-115560 (23. 10.). [helpnetsecurity.com …], [GHSA-w8hw-w9fx-j79w], [GHSA-6wmf-4rv5-p3rp], [github.com/NCSC-NL/php2shell]
- **FrankenPHP**: 1.13.2 (21. 10.) přebalen s opravenými PHP; 1.13.4 (26. 10.) opravuje **sedm dalších zranitelností**, z toho několik úniků stavu mezi requesty ve **worker mode** (`getenv()`/`$_SERVER`, hlavičky, use-after-free) a pád procesu jedním requestem zavlečený v 1.13.2. [github.com/php/frankenphp/releases]
- PHP 8.5: aktivní podpora do 31. 12. 2027, security do **31. 12. 2029**. [php.net/supported-versions.php]

### Srovnání

| | Apache mod_php | php-fpm + Caddy/nginx | FrankenPHP classic | FrankenPHP worker / Octane |
|---|---|---|---|---|
| php2shell / izolace | nejhorší (PHP v procesu web serveru) | PHP oddělené od web serveru, per-pool `php_admin_value` | PHP uvnitř Go serveru | + perzistentní stav mezi requesty (třída chyb jako -109619 a 1.13.4) |
| Výkon | ok | dobrý, předvídatelný | podobný FPM | 2–4× rychlejší boot, ale nutná disciplína (singletony, statiky) |
| Provoz v Dockeru | 1 kontejner | 2 kontejnery (nebo Caddy+FPM v jednom) | 1 binárka, auto-HTTPS | 1 binárka + reload workerů při deploy |
| Zralost / patch cadence | stará | nejstarší a nejprověřenější | mladší, vlastní CVE kanál navíc | nejmladší |
| Laravel kompatibilita | plná | plná | plná | Octane – nutné hlídat state leaky (tenant context!) |

### Doporučení: php-fpm 8.5 + Caddy (jistota ~65 %)

Pro multi-tenant aplikaci, kde hlavní invariant je „data tenanta A nikdy neuvidí tenant B", je **perzistentní worker mode zbytečné riziko**: `TenantContext` v singletonu, který se zapomene resetovat, je přesně třída chyb, které teď opravuje i samotný FrankenPHP. Výkon jednoho VPS s FPM pro CRM řemeslníků bohatě stačí. Caddy dává automatické TLS a jednoduchý config. FrankenPHP v **klasickém** režimu je rozumná alternativa (jeden kontejner), ale přidává druhý kanál bezpečnostních aktualizací (Go/Caddy + PHP).

Doporučená topologie (docker compose): `caddy` → `app` (php-fpm), `horizon` (queue worker, stejný image), `scheduler` (`schedule:work`), `postgres`, `redis`, `clamav`. Image z `php:8.5-fpm-*` s **pinovaným digestem**, Renovate na automatické PR při nové PHP verzi, týdenní rebuild. Pozn.: queue workery jsou také dlouhožijící procesy – i tam reset tenant contextu v job middleware a `--max-jobs`/`--max-time`.

**Rizika**: o něco víc pohyblivých částí než FrankenPHP; pokud se později ukáže potřeba nízké latence (AI streaming, SSE), lze přejít na FrankenPHP/Octane bez změny aplikačního kódu – ale až s testem „žádný stav mezi requesty".

---

## C) Frontend architektura

### Ověřená fakta

- **Inertia.js v3** vydána 26. 3. 2026 (React 19+, Laravel 11+, vlastní XHR klient místo Axios, Vite plugin pro SSR). [inertiajs.com/docs/v3/getting-started], [laravel.com/blog/inertiajs-v3-is-now-in-beta]
- **shadcn/ui**: od 07/2026 je **Base UI výchozí** pro nové projekty, Radix zůstává podporovaný (`init -b radix`), komponenty se dodávají pro obě knihovny. [ui.shadcn.com/docs/changelog/2026-07-base-ui-default]

### Srovnání

| | React SPA + generovaný klient | Inertia v3 (React) | Livewire / Blade |
|---|---|---|---|
| Offline v terénu (PWA) | **dobré** – service worker, React Query persist, fronta mutací | slabé – každá navigace je server round-trip | prakticky ne |
| Typování end-to-end | OpenAPI → TS (máš to dnes) | Wayfinder (část beta) | n/a |
| Embeddable widget | samostatný bundle snadno | stejně musí být mimo Inertii | iframe |
| Zákaznický portál | další entry/route-split | přirozené | přirozené |
| AI asistent (streaming, tool UI) | plná kontrola | jde, ale mimo Inertia model | omezené |
| Množství kódu | víc (API vrstva, query klíče) | **méně** (žádné API pro vlastní UI) | nejméně |
| Znovupoužití API (mobil, agent, integrace) | **ano – API je produkt** | API se musí psát zvlášť | ne |
| Migrace z dneška | minimální | přepis datové vrstvy všech obrazovek | úplný přepis |

### Doporučení: ponechat React SPA + typovaný klient (jistota ~70 %)

Inertia by ušetřila API vrstvu, ale Remeslobot **API stejně potřebuje** (widget, portál, LLM tools, inbound agent, budoucí integrace) a **offline režim v terénu** (řemeslník ve sklepě bez signálu) je s Inertií špatně řešitelný. Současná investice (React Query, generovaný klient, shadcn) je přesně správná – rewrite má zjednodušit, ne vyměnit.

- **App** (`apps/app`): Vite + React 19 + React Router + TanStack Query. PWA přes `vite-plugin-pwa` (Workbox): offline čtení zakázek/kalendáře/kontaktů na dnešek (`persistQueryClient` do IndexedDB) a **offline fronta jen pro jednoduché mutace** (poznámka, foto, změna stavu) s idempotency klíčem. Faktury/nabídky offline ne – zbytečná komplexita.
- **Portál**: ve stejné aplikaci jako lazy-loaded route skupina s vlastním layoutem (sdílí UI a klienta), nebo samostatný Vite entry – nevytvářet další app, dokud to není potřeba.
- **Widget** (`apps/widget`): malý bundle (Preact nebo vanilla web component, < 30 kB), vložený přes `<script>` → iframe na vlastní doménu (izolace CSS a CSP), komunikace `postMessage`. Ne React + shadcn.
- **Veřejný profil**: SEO důležité → serverově renderovaná stránka (Blade šablona v Laravelu stačí) nebo prerender; nedávat do SPA.
- **UI knihovna**: sjednotit na **shadcn ve variantě Base UI** (jistota ~65 %). Důvody: je to nový default shadcn, Base UI už v projektu je, aktivní vývoj; Radix balíčky postupně odstranit. Alternativa: zůstat na Radix, pokud migrace komponent nevyjde levně – podstatné je mít **jednu** knihovnu.

**Rizika**: SPA = dvě vrstvy validace (FormRequest + Zod) – zmírnit generováním Zod schémat z OpenAPI (např. Orval) nebo validací jen na serveru s mapováním 422 chyb; offline sync konflikty – držet „last write wins" jen pro poznámky/fotky.

---

## D) Databáze: MariaDB vs PostgreSQL

### Ověřená fakta

- **PostgreSQL 19** RC1 venku, GA plánováno na **19. 11. 2026**; poslední stabilní řada je 18 (minor 18.x). [postgresql.org/about/news/postgresql-19-rc-1-released-3409]
- PostgreSQL **nemá vestavěnou českou text-search konfiguraci**; řeší se `unaccent` (filtrační slovník, v dokumentaci) + `simple`, případně komunitní hunspell `cs_CZ` slovník (k dispozici jako rozšíření i pro PG 18). [postgresql.org/docs/18/textsearch-dictionaries.html], [ext.pigsty.io/e/hunspell_cs_cz]
- **MariaDB**: roční LTS (každý květen), nově jen 3 roky komunitní podpory; 11.8 LTS do 06/2028, 12.3 LTS (GA 05/2026) do ~05–06/2029. [mariadb.org/11-8-is-lts], [mariadb.com/resources/blog/announcing-yearly-lts-releases…]
- Laravel 13 vektorové vyhledávání je dokumentované nad **PostgreSQL + pgvector**. [laravel.com/docs/13.x/releases]

### Srovnání

| Kritérium | MariaDB 12.3 LTS | PostgreSQL 18 |
|---|---|---|
| JSON | JSON jako alias LONGTEXT, funkce ok, indexy přes virtuální sloupce | **JSONB** + GIN indexy, operátory |
| Čeština – řazení | `utf8mb4_czech_ci` (ch po h) | ICU kolace `cs-CZ-x-icu` |
| Čeština – fulltext | FULLTEXT bez stemmingu, diakritika dle kolace | `unaccent` + `pg_trgm` (fuzzy, překlepy) + volitelně hunspell cs; žádný vestavěný stemmer |
| Row-Level Security | **ne** | **ano** (`SET app.tenant_id` + policy) |
| Vektory / AI | MariaDB Vector (novější verze) | **pgvector** – first-class v Laravel 13 |
| Migrace | DDL není transakční | **transakční DDL** (selhaná migrace se vrátí) |
| Další | – | partial/expression indexy, `EXCLUDE` (kolize v kalendáři!), generated columns, CTE, LISTEN/NOTIFY |
| Podpora | 3 roky na LTS | 5 let na major |
| Přechod | nula práce | migrace dat (pgloader) – při rewrite akceptovatelné |

### Doporučení: PostgreSQL 18, upgrade na 19 v 2027 (jistota ~75 %)

Pro multi-tenant CRM je RLS jako pojistka pod `tenant_id` scope velký bezpečnostní přínos za malou cenu (policy `tenant_id = current_setting('app.tenant_id')::bigint`, nastavené v middleware/job middleware; app role bez `BYPASSRLS`). K tomu JSONB pro konfigurace/ISDOC metadata, `EXCLUDE USING gist` proti dvojitým rezervacím v kalendáři, pgvector pro AI a transakční migrace. Čeština: sloupec `search_vector` jako `to_tsvector('simple', unaccent(…))` + `pg_trgm` index pro jména/adresy (fuzzy hledání „novak" → „Novák"). Pro tisíce záznamů na tenanta to bohatě stačí; Meilisearch/Typesense až při skutečné potřebě.

**Rizika**: `unaccent` není v IMMUTABLE podobě → wrapper funkce nebo generovaný sloupec přes vlastní immutable funkci; RLS a connection pooling (vždy `SET LOCAL` v transakci); jednorázová migrace dat z MariaDB (kolace, `TINYINT(1)`→`boolean`, datumy `0000-00-00`).

---

## E) Monorepo a tooling

### Doporučená struktura

```
remeslobot/
├─ apps/
│  ├─ api/            # Laravel 13 (composer), Blade pro veřejný profil + PDF šablony
│  ├─ app/            # React SPA (+ portál jako route skupina), PWA
│  └─ widget/         # embeddable enquiry widget (Preact/vanilla)
├─ packages/
│  ├─ api-client/     # generováno z apps/api/openapi.json (openapi-typescript + fetch)
│  ├─ ui/             # shadcn (Base UI) komponenty + Tailwind 4 preset
│  └─ config/         # tsconfig, eslint, prettier
├─ infra/             # docker compose, Caddyfile, Dockerfile(s), deploy skripty
├─ docs/              # ADR, research
├─ AGENTS.md / CLAUDE.md
└─ pnpm-workspace.yaml, package.json, .github/workflows/
```

- **pnpm workspaces** (bez Turborepa/Nx – tři JS balíčky to nepotřebují; přidat až když CI build > ~5 min). Composer zůstává jen v `apps/api`. Verze nástrojů přes `packageManager` + `.tool-versions`/mise.
- **Kontrakt**: `pnpm gen:api` = `php artisan scramble:export` → `openapi.json` → `packages/api-client`. Obojí commitované; CI kontroluje `git diff --exit-code` (agent nemůže změnit API bez regenerace klienta).
- **GitHub Actions** (path filtry přes `dorny/paths-filter` nebo `on.paths`):
  1. `api`: Pint (check), Larastan, Pest `--parallel` proti službě `postgres:18` + `redis`, včetně architecture testů (tenant trait, žádné `DB::` v controllerech).
  2. `web`: `tsc -b`, ESLint, Vitest, build `app` i `widget`, size-limit pro widget.
  3. `contract`: regenerace spec + klienta, diff.
  4. `e2e` (na main/PR label): Playwright proti docker compose stacku – klíčové flows (poptávka z widgetu → zakázka → nabídka → magic-link přijetí → faktura PDF/QR).
  5. `image`: build a push image s digestem; Renovate pro composer, npm, Docker base image (php patch = auto-merge po zelené CI).
- **Pro AI agenty**: `AGENTS.md` v rootu (příkazy, konvence, kde je co), Laravel Boost v `apps/api`, krátké ADR v `docs/adr/`.

**Rizika**: monorepo s dvěma ekosystémy = dvě sady cache v CI (vyřešit `actions/cache` pro composer i pnpm store); nebýt v pokušení vytvářet další `packages/*` „pro jistotu".

---

## Souhrnná rizika a otevřené otázky

1. **Laravel cadence** – 13 → 14 během 2027 (security L13 do 17. 3. 2028).
2. **Scramble 0.x / Wayfinder beta** – mít fallback (ručně doplňované atributy, případně spec-first pro kritické endpointy).
3. **PostgreSQL migrace** dat z MariaDB – udělat jako jednorázový skript s validací počtů a checksumů per tenant.
4. **Offline** – striktně omezit scope (čtení dne + 3 typy mutací), jinak sežere rewrite.
5. **php2shell a další CVE** – automatizovat rebuild image; FrankenPHP/Octane neadoptovat bez testů na únik stavu.
6. Ověřit při startu: aktuální Pest major, Cashier major pro Laravel 13, kompatibilitu Scramble s L13 v `composer.json` (Packagist snapshot byl zastaralý).

## Zdroje

- Laravel 13 release notes a support policy: https://laravel.com/docs/13.x/releases
- Laravel AI SDK: https://laravel.com/docs/ai-sdk
- Laravel Boost: https://laravel.com/docs/boost
- Prism diskuse o vztahu k laravel/ai (sekundární): https://github.com/prism-php/prism/discussions/1023
- Symfony releases: https://symfony.com/releases ; 8.0 EOL: https://symfony.com/blog/symfony-8-0-reaches-its-end-of-maintenance
- Symfony AI (experimental): https://packagist.org/packages/symfony/ai-agent
- stancl/tenancy v4 single-DB: https://v4.tenancyforlaravel.com/single-database-tenancy
- Scramble: https://github.com/dedoc/scramble
- Wayfinder: https://github.com/laravel/wayfinder ; https://laravel.com/blog/laravel-wayfinder-end-to-end-type-safety-for-php-and-typescript
- Inertia v3: https://inertiajs.com/docs/v3/getting-started ; https://laravel.com/blog/inertiajs-v3-is-now-in-beta
- shadcn Base UI default: https://ui.shadcn.com/docs/changelog/2026-07-base-ui-default
- PHP supported versions: https://www.php.net/supported-versions.php
- php2shell: https://helpnetsecurity.com/2026/10/21/php2shell-php-vulnerabilities-patched-cve-2026-109618-cve-2026-109619 ; https://github.com/php/php-src/security/advisories/GHSA-w8hw-w9fx-j79w ; https://github.com/php/php-src/security/advisories/GHSA-6wmf-4rv5-p3rp ; https://github.com/NCSC-NL/php2shell/wiki
- FrankenPHP releases: https://github.com/php/frankenphp/releases
- PostgreSQL 19 RC1: https://www.postgresql.org/about/news/postgresql-19-rc-1-released-3409/
- PostgreSQL text search dictionaries / unaccent: https://www.postgresql.org/docs/18/textsearch-dictionaries.html
- hunspell cs_CZ pro PG: https://ext.pigsty.io/e/hunspell_cs_cz/
- MariaDB LTS politika: https://mariadb.com/resources/blog/announcing-yearly-lts-releases-for-mariadb-community-server/ ; https://mariadb.org/11-8-is-lts/
