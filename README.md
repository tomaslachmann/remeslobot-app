# Remeslobot

Monorepo relaunchu. Vize: `docs/vize/vize-v4.md`, spec MVP: issue #1, architektura: `docs/adr/` a `docs/architektura/`.

| Část | Co to je |
|---|---|
| `apps/api` | Laravel 13 na PHP 8.5, PostgreSQL 18 (ADR 0035) |
| `apps/mobile` | Expo (React Native) pro iOS a Android |
| `apps/gateway` | Node gateway pro WebSockety a streamovaný přepis (ADR 0034) |
| `packages/contracts` | TS klient generovaný z OpenAPI |

## Potřebuješ

Docker Desktop, Node 24 a pnpm 11. PHP lokálně instalovat nemusíš, API běží v kontejneru.

## Spuštění

```bash
pnpm install
pnpm dev
```

`pnpm dev` při prvním spuštění vytvoří `apps/api/.env` s klíčem a `.env` v kořeni s vygenerovaným tajemstvím relé gateway (`scripts/dev-env.ts`, existující hodnoty nemění), spustí přes `docker compose up` celý backend (níž) s API na `http://localhost:8000/api` a sestaví a otevře mobil v iOS simulátoru (vývojové sestavení `expo run:ios`, viz Mobil níž).

Docker sdílí mezi všemi checkouty a worktree dvě věci (#188):

- **Image API** `remeslobot-api:<otisk>`: jméno nezávisí na `COMPOSE_PROJECT_NAME` a tag je prvních 12 znaků sha256 souboru `apps/api/Dockerfile`. Nový worktree proto nic nestaví a checkouty s jiným Dockerfile se nepřepisují. Po změně Dockerfile patří nový otisk do `docker-compose.yml` jako tag image i `DOCKERFILE_SHA256`; build se starým otiskem selže dřív, než image označí, a nový otisk vypíše. `pnpm dev` image nepřestavuje: chybějící image Compose postaví sám. Staré image po projektech (`t27-api`, `r185-api` …) z doby před #188 jdou smazat.
- **Cache Composeru** ve volume `remeslobot-composer-cache`: nový worktree nestahuje `vendor/` znovu. Volume je externí, aby ho `docker compose down -v` nesmazal; jednou na počítači ho založ `docker volume create remeslobot-composer-cache` (`pnpm dev` a `pnpm test:api` to dělají samy).

### Zkoušení v simulátoru

1. Stáhni aktuální `main` a spusť `pnpm install`. Pro vlastní lokální nastavení si připrav `apps/api/.env` podle `apps/api/.env.example`. Nech `APP_ENV=local` a `SMS_DRIVER=fake`. Pro rozhovor se skutečným modelem nastav `AI_DRIVER=anthropic`, `AI_MODEL=claude-haiku-5-5` a svůj `ANTHROPIC_API_KEY`. Tah řemeslníka a zákazníka běží s ovladačem `anthropic` ve výchozím stavu na `claude-sonnet-5-5` s přemýšlením, ostatní režimy na `AI_MODEL`. Tah jednoho režimu jde pustit na jiném modelu proměnnou `AI_<REŽIM>_MODEL` (třeba `AI_TRADESMAN_MODEL=claude-haiku-5-5`); prázdná znamená výchozí model režimu.
2. Spusť `pnpm dev`. V simulátoru se přihlas vlastním testovacím číslem. Ověřovací kód z falešné SMS najdeš přes `docker compose exec api grep "Fake SMS pro" storage/logs/laravel.log | tail -n 1`. Dokonči registraci. Se `APP_ENV=local` a `SMS_DRIVER=fake` (jinde se registrace nemění) rovnou vznikne uživatel `Josef Novák` a firma `Podlahy Josef Novák` s oborem `podlahy` (region ukázka nemá) a ukázkovými daty: Nováková a Dvořák, dvě zakázky, tři domluvené termíny (dnes, zítra a za sedm dní) a tři potvrzené ceny. Když ukázka selže, selže celá registrace (500, podrobnosti v logu) a účet nevznikne. Registrace založí oznámení, ale žádný tah Báry při ní neproběhne a model se nevolá: Hlídač je zatím kostra (#224).
3. Pro další dny, nebo pro účet z doby před ukázkou, spusť z kořene repozitáře `docker compose exec api php artisan demo:seed --phone=+420…` se stejným číslem. Příkaz dá účtu stejné jméno, název firmy a obor a řemeslníkovi, který ještě žádné nemá, výchozí místo, odkud vyjíždí (Václavské náměstí 1, Praha 1, s pevnou polohou). Lidé, zakázky a ceny se založí jednou. Každý nový den v pásmu firmy příkaz přidá termíny na dnešek, zítřek a za sedm dní; tah Báry ani to zatím nespustí. Stejně jako registrace přitom zapíše do kalendáře obsazeno zítra 12–13 a nepřítomnost od pozítří s návratem za pět dní. Opakování ve stejný den už nic nepřidá.
4. Zákazníka bez Telnyx a SES simuluje `dev:customer-message` (#545). Zpráva jde do `Inbox::receive` jako ze skutečného kanálu, jen s falešným poskytovatelem `dev`. Bára na ni spustí tah, stejně jako na webhook. ID firmy vypíše `docker compose exec postgres psql -U remeslobot -c "select id, name from companies"`.

   ```bash
   docker compose exec api php artisan dev:customer-message --company=<id firmy> --from=+420731000222 --channel=sms "Dobrý den, kape mi baterie."
   docker compose exec api php artisan dev:customer-messages --company=<id firmy> --follow
   ```

   `--channel` je `storefront`, `sms` (výchozí) nebo `email` (u e-mailu je `--from` adresa). Jiný kanál (hovor, sdílení) příkaz odmítne, protože na něj Bára psaně neodpoví. SMS a e-mail spárují odesílatele s člověkem stejně jako skutečný kanál. Neplatný odesílatel skončí jako u webhooku v místnosti bez člověka, každá zpráva zvlášť. U výlohy `--from` označuje simulovanou relaci prohlížeče: pro každé `--from` vznikne člověk bez jména a identifikátoru a jeho zprávy jdou do jedné místnosti. `dev:customer-messages` vypíše posledních 10 odchozích zpráv zákazníkům (`--limit=N`) tak, jak je zapsala odchozí fronta: čas, kanál, příjemce s kontaktem druhu, kterým kanál označuje odesílatele, stav, původ (`initiated_by` a šablona, nebo `reply_customer` z návrhu) a text. S `--follow` se každou sekundu ptá na nové zprávy a změny stavu, do Ctrl-C (`--seconds=N` sledování omezí). Nic neposílá a nic nezapisuje. SMS odejde až po minutě okna na vrácení, a to jen do logu falešného ovladače. E-mail zůstane ve frontě, odeslání mailem zatím není (#244). Oba příkazy běží jen s `APP_ENV=local` a `SMS_DRIVER=fake` (pojistka jako u `demo:seed`), jinak odmítnou a nic nezapíšou. Každá zpráva stojí aspoň jedno volání modelu, s nástroji a opakováním tahu víc.
5. Až bude v aplikaci obrazovka rozhovoru (#171), napiš Báře „Co mám dnes?“. V bloku pro dnešek má být v 10:00 zaměření u Novákové na zakázce Pokládka vinylu. Zatím tento scénář ověřuje test konverzačního API s falešným modelem.

### Procesy backendu

`docker compose up -d --build` spustí z jednoho image a kódu tyto služby:

| Služba | Příkaz | Co dělá |
|---|---|---|
| `setup` | `composer install`, klíč, `migrate --database=pgsql_owner` | jednou připraví aplikaci a skončí; ostatní služby čekají, až doběhne |
| `api` | `artisan serve` | API na portu 8000 |
| `worker-assistant`, `worker-watcher`, `worker-default`, `worker-exports` | `artisan workers:run {fronta}` | databázové fronty pro tah parťáka, Hlídač, ostatní úlohy a exporty |
| `scheduler` | `artisan schedule:work` | každou minutu `schedule:run` |
| `events` | `artisan events:work` | konzumenti logu událostí |
| `gateway` | `tsx src/main.ts` (vlastní image z `apps/gateway/Dockerfile`) | WebSocket aplikací na portu 8080 (simulátor), interní relé streamu rozhovoru na 8081 jen v síti compose |

- **Stream rozhovoru (#219):** API, workery, scheduler a `events` dostanou `GATEWAY_URL=http://gateway:8081` a `GATEWAY_RELAY_SECRET`, gateway totéž tajemství a `API_URL=http://api:8000/api` (ověření aplikace přes `GET /me`). Tajemství je jen v `.env` v kořeni (vzor `.env.example`, `pnpm dev` ho vygeneruje); bez něj zůstane `GATEWAY_URL` prázdná a stream je vypnutý. Změnu zdrojáků gateway načte `docker compose restart gateway`.

- **Fronty, timeouty, pokusy a backoff jsou v `config/queue.php` (`workers`).** Nová fronta = nový záznam tam a nová služba `worker-{fronta}` tady; soulad hlídá test (`tests/Feature/Queue`). `workers:run` pustí `queue:work` s nastavením fronty, po hodině skončí (uvolní paměť) a Docker ho pustí znovu. Na `docker compose stop` worker rozpracovaný job dokončí; čekání (`stop_grace_period`) je aspoň `retry_after`.
- **Exporty mají vlastní frontu `exports` (#1622).** Spojení `database_exports` používá stejnou tabulku i transakci jako `database`. Na jeden pokus o složení archivu nebo balíku pro účetní má worker 15 minut. Po pádu může další worker převzít úlohu 930 sekund od rezervace. U ostatních front zůstává 210 sekund. Při nasazení znovu vytvoř `worker-exports`, aby převzal i delší `stop_grace_period` z Compose.
- **`retry_after` je nejdelší timeout na daném spojení + rezerva 30 s.** Teprve po něm fronta pustí job spadlého workeru znovu, takže běžící job nikdy nemá druhou kopii vedle sebe. Job s vlastním timeoutem (`#[Timeout]`, `$timeout`), který se do `retry_after` nevejde nebo je 0, shodí test.
- **Job, který volá model (tah parťáka #29), opakuje podle `retryUntil()`**, aby po pádu workeru pokračoval od uloženého kroku. Vedle `retryUntil()` patří `#[MaxExceptions]` a backoff (z fronty nebo vlastní), jinak by selhávající volání modelu opakoval za peníze dokola až do termínu. Celkový timeout volání modelu (`ai.anthropic.timeout`) zahrnuje spojení, opakování i čtení streamu a musí být kratší než timeout fronty tahu každého režimu (test to hlídá); `read_timeout` navíc omezuje ticho mezi kusy streamu. Tah (`RunAssistantTurn`) po timeoutu neukončí `#[FailOnTimeout]`, další pokus ho obnoví od posledního kroku; pro jednu místnost běží nejvýš jeden job (`SubjectLock`, zámek vždy v databázové cache `cache.lock_store`, nezávisle na `CACHE_STORE`) a druhý počká ve frontě (`tests/Integration/Queue/WorkerRestartTest.php`, `tests/Integration/Assistant/TurnConcurrencyTest.php`). Po vyčerpání pokusů uklidí job `RecoverAssistantTurn` pod stejným zámkem: selhaný tah ukončí zálohou a řemeslník dostane předání, job vypršelý ve frontě zkusí jednou nový tah a teprve po druhém vypršení pro tytéž vstupy (hranice z prvního vypršení) je zapíše jako skončený tah `not_started` s předáním; `retryUntil` (10 minut) je tak i mez, za kterou se fronty tahů (`assistant`, `watcher`, podle `TurnMode::queue()`) po výpadku musí dočerpat, jinak vznikne vlna předání (brání se jí počet workerů); řetěz selhání má kola se zpožděním 2^kolo minut a od 8. kola se další job neposílá (log `critical` s rozsahem vstupů); tah, který job převzal víc než pětkrát, skončí stejně i bez `failed()`. Když předání nejde založit, opakuje se se zpožděním a od 8. převzetí tah skončí `handoff_failed` (stopa na tahu, log `critical`), ať se místnost neucpe.
- **Každý naplánovaný příkaz běží za minutu jednou, i když scheduler běží ve víc replikách** (`docker compose up -d --scale scheduler=2`): `Schedule::alwaysOnOneServer()` a zámky v databázové cache (`cache.schedule_store`). Naplánovaná closure potřebuje `->name()`, jinak ji Laravel z `onOneServer` vynechá. `withoutOverlapping` jen s krátkou platností zámku (`withoutOverlapping(5)`, nejvýš 10 minut), jinak po pádu scheduleru visí 24 h. Obojí hlídá test (`tests/Integration/Scheduling`).
- Po změně kódu se workery restartují samy jen po hodině; hned: `docker compose restart worker-assistant worker-watcher worker-default worker-exports scheduler events`.
- V produkci (#119) běží tytéž příkazy pod supervisorem.

### Trasy a dojezdy (OSRM, #817)

Doby jízdy počítá vlastní OSRM s mapou ČR (`ghcr.io/project-osrm/osrm-backend`, profil auto, MLD) za portem `App\Domain\Routing`. Služby `osrm` a `osrm-graph` jsou v profilu `routing`, takže běžný start, `setup`, testy ani CI nic nestahují a nestaví:

```bash
docker compose --profile routing up -d osrm   # napoprvé stáhne extrakt z Geofabriku a postaví graf (minuty), pak server
```

Port 5000 je jen v síti compose, API jde na `OSRM_BASE_URL` (výchozí `http://osrm:5000`). Když OSRM neběží nebo neodpovídá, výsledek je `unavailable` a aplikace běží dál. Víc dojezdů najednou (od domu a od zakázek dne k novému místu) jde jedním dotazem na službu `table` přes `DrivingRoutes::matrix()`; OSRM odmítne dotaz, kde počet výchozích krát počet cílových poloh přesáhne `max-table-size` na druhou (výchozí 100, tedy 10 000 dvojic). Bod mimo obálku ČR, nebo dál než `OSRM_SNAP_RADIUS_METERS` (výchozí 2 km) od silnice v mapě, je `outside_coverage`. Místo těsně za hranicí v pásmu, které extrakt přesahuje (Žitava, Těšín), trasu dostane. Přístupový log OSRM je vypnutý, protože by zapisoval polohy zákazníků. Paměť a disk pro graf ČR jsou v #119. Nová verze OSRM v `docker-compose.yml` graf při dalším spuštění postaví znovu.

**Obnova mapy** je zatím ruční, automatiku řeší provoz (#329). Silniční síť se mění pomalu, stačí jednou za pár měsíců. Starý svazek se smaže a graf se postaví znovu z aktuálního extraktu. Po dobu stavění je výsledek `unavailable`:

```bash
docker compose --profile routing rm -sf osrm osrm-graph
docker volume rm <projekt>_osrm-data
docker compose --profile routing up -d osrm
```

## Testy

```bash
pnpm test:api
pnpm typecheck
pnpm test
```

`pnpm test:api` připraví aplikaci (`setup`) a pustí Pint, Larastan a celou sadu Pestu (`composer test`) proti Postgresu v Dockeru. Stejné kroky běží v CI. Model je v testech fake, síť se nevolá.

### Rychlé testy v Dockeru (#188)

Testy pouštěj ve službě `test`. Ta čeká jen na Postgres a na rozdíl od `api` nepouští pokaždé `setup` (`composer install`, migrace). `docker compose up` ji nespouští.

```bash
docker compose run --rm setup                              # jednou a po změně composer.lock
docker compose run --rm test vendor/bin/pest tests/Feature/Files   # jen dotčené testy
docker compose run --rm test vendor/bin/pest --parallel tests/Feature
docker compose run --rm test composer test                 # celá sada
```

- **`composer test`** pustí Unit, Feature a Arch paralelně (`pest --parallel`, proces na jádro) a pak Integration sériově.
- **Integration paralelně nejde.** Konzumenti událostí čtou jen pod `pg_snapshot_xmin`, a ta platí pro celý server Postgresu: otevřená transakce testu v jiném procesu (i v jiné databázi) by jim události schovala. Proto se `--parallel` pouští jen na `tests/Unit`, `tests/Feature` a `tests/Arch` (nebo s `--exclude-testsuite=Integration`).
- **V CI běží Integration po čtyřech částech** (`apps/api/tests/ci/run-integration.php`, #834). Každá část má vlastní server Postgresu, proto uvnitř části běží testy dál sériově a `pg_snapshot_xmin` nikdo cizí neovlivní. Na PR a po sloučení do `main` se pouští jen testové soubory, které změna přidala nebo upravila; celá sada běží v noci a při ručním běhu, rozdělená do osmi skupin souborů na vlastních runnerech (job `integration`, #2555), každá zase po čtyřech částech. Lokální CI pouští celou sadu v jednom jobu a dělí ji podle času z `apps/api/tests/.pest/shards.json` (obnova: `pest --testsuite=Integration --update-shards`).
- **CI pro optimistické testování** (#1237). Nový push do PR zruší rozběhnutý starý běh téže větve; běhy na `main` a ruční běhy se nikdy neruší. V jobu `api` běží pint, phpstan, Unit/Feature/Arch, Integration i kontrola kontraktu v jednom kole a pád jedné kontroly ostatní nezastaví (kroky mají `if: ${{ !cancelled() }}`), job jako celek ale selže. Při pádu vznikne krátký přehled chyb (spadlé testy se souborem a zprávou, začátek výstupu pintu a phpstanu) v souhrnu běhu a v artefaktu `test-failures-<pokus>`. Agent ho přečte bez celého logu:

  ```bash
  gh run list --branch <větev> --workflow CI --limit 1      # id posledního běhu
  gh run download <id> -n test-failures-1 -D "$(mktemp -d)"  # pokus 1; v adresáři je failures.md a failures.json
  ```

  Čti shora: první červený krok je příčina. Když padne příprava (třeba instalace Composeru), další kroky padnou jen jako následek; artefakt pak vznikne, ale je prázdný, a příčina je v `gh run view <id> --log-failed`. Pád kontraktu (migrace, scramble, kontrola kontraktu) v přehledu chybí, protože přehled běží před nimi; ukáže ho červený krok a log. Zelený běh artefakt nemá.

  Phpstan běží s `--error-format=raw`, takže se ztrácí jeho anotace v diffu PR. Je to vědomé rozhodnutí: chyby `soubor:řádek:zpráva` jsou v `failures.md`, kdo anotace chce, přepne formát v `ci.yml`.
- **Noční celá sada** (`.github/workflows/nightly-api-suite.yml`, #2532) běží jednou za noc (01:37 UTC) nad `main` a jde spustit ručně (`gh workflow run nightly-api-suite.yml`). Volá joby z `ci.yml`, takže jde o tytéž kroky s celou sadou, a s ní běží i ostatní kontroly CI. Výsledek: běhy v Actions pod „Nightly API suite“ a při pádu tiket „Noční sada API padá na main“ (štítek `needs-triage`) se seznamem padajících testů a odkazem na běh. Další pád tiket jen okomentuje, zelený běh ho zavře. Tiket jmenuje i job, který nedoběhl v pořádku, a části testů bez výsledku (přehledy jobu `api` a skupin Integration se slučují); zprávy asercí jsou v logu a artefaktu běhu, do tiketu nejdou. GitHub plánovaný běh ve veřejném repu po 60 dnech bez aktivity vypne; zapneš ho v Actions › „Nightly API suite“ › Enable workflow (`gh workflow enable nightly-api-suite.yml`). Časové limity mají joby z `ci.yml` (`api` 150 minut, skupina `integration` 75, z toho testy 60). Když se skupiny blíží k hodině, přidej skupinu do matrixu v `ci.yml`.
- **Červený `main` kvůli testům** se po opakování automaticky vrátí (`.github/workflows/revert-red-main.yml`): revert, nové PR se stejnými změnami a komentář se spadlými asercemi. Token je secret `CI_REVERT_TOKEN`.
- **Každý paralelní proces má vlastní databázi** `remeslobot_{číslo}_test` pro všechna spojení (`Tests\Support\Database\ParallelDatabase`). Před smazáním ověří, že na ni míří všechna spojení (i přes `DB_*_URL`). Vzniká kopií šablony `remeslobot_test_template`, na kterou se nikdo nepřipojí, takže převezme práva schématu a výchozí práva z `docker/postgres/roles.sql` (CONNECT mají role přes PUBLIC); při dalším běhu se založí znovu. Šablonu udělá první paralelní běh kopií `remeslobot_test`: ta v tu chvíli nesmí mít jiné spojení (sériový běh, psql, databázový klient), jinak běh skončí hláškou, kdo je připojený. Dva paralelní běhy v jednom projektu souběžně nejdou. Kopie, šablona i kopie z běhu s víc procesy zůstávají do `docker compose down -v`; po změně `roles.sql` je smaže a založí znovu právě `down -v`.
- **Opcache je zapnutá i pro CLI** a ověřuje změnu souborů při každém načtení, takže upravený kód platí hned.
- Sdílený image, cache Composeru ve volume, opcache pro CLI a `pest --parallel` rozhodl zakladatel. Implementační rozhodnutí (#188): tag image podle otisku Dockerfile hlídaný buildem i testem, externí volume, služba `test` s profilem, Integration sériově, šablona databáze pro paralelní běh, CI pouští sadu stejně (`composer test`).

Eval sada (`apps/api/evals/cases`) volá skutečný model a stojí peníze, proto běží jen ručně: lokálně, nebo v GitHub Actions přes `workflow_dispatch` se stropem `max_cost` (`.github/workflows/evals.yml`; bez secretu `ANTHROPIC_API_KEY` se přeskočí). Noční běh ani běh na PR není (rozhodnutí zakladatele 4. 11. 2026). Běh nad rozpočet, který zakladatel schválil, potřebuje jeho souhlas předem. Lokálně běží ve službě `evals` nad vlastní databází `remeslobot_evals` (nad jinou a v produkci příkaz odmítne běžet):

```bash
docker compose run --rm evals php artisan migrate --database=pgsql_owner --force   # jednou a po nové migraci
docker compose run --rm evals php artisan evals:run [--model=…] [--case=…] [--repeat=3] [--max-cost=0.50]
```

Výchozí je `AI_DRIVER=anthropic` s `ANTHROPIC_API_KEY` v `apps/api/.env` (pro testy se používá `fake`, který nikam nevolá); report s úspěšností pass^k a útratou se uloží do `apps/api/storage/app/evals`. `--max-cost` je měkký strop (může ho překročit poslední volání), tvrdý strop je limit klíče u poskytovatele (Anthropic Console, Mistral, Azure). Databázi `remeslobot_evals` založí `init.sql` na novém svazku; starší svazek: `docker compose down -v`, nebo ji založ ručně (`apps/api/evals/README.md`). Formát případů, jak eval odstřihne odeslání a workery, a jak přidat případ: `apps/api/evals/README.md`. Přímé API je vývojová konfigurace; zpracování v EU není tímto nastavením zaručeno, pro pilot a produkci je potřeba zvolit odpovídající poskytování.

Pro porovnání kandidátů v #333 lze v `apps/api/.env` zvolit `AI_DRIVER=azure` a `AI_MODEL=gpt-6-luna` a doplnit `AZURE_OPENAI_ENDPOINT`, `AZURE_OPENAI_DEPLOYMENT` a `AZURE_OPENAI_API_KEY`. Název nasazení se posílá do Azure, zatímco ID modelu slouží k určení schopností a ceny; region a Data Zone EU musí odpovídat zřízenému nasazení. Pro Mistral použijte `AI_DRIVER=mistral`, `AI_MODEL=mistral-small-2603` a `MISTRAL_API_KEY`; volání jde na regionální EU endpoint. Ceník v `ai.prices` počítá pro Mistral s regionálním EU endpointem a pro GPT-6 Luna s Azure Data Zone Standard EU; jiný typ nasazení nebo individuální sazby vyžadují úpravu ceníku. Pro modely bez sazeb zůstane cena neznámá (`?`) a eval s cenovým limitem nepokračuje. GitHub workflow používá Anthropic; ostatní poskytovatelé se spouštějí ručně.

Kontroly repa ve `scripts/` jsou v TypeScriptu a Node 24 je spouští bez build kroku (type stripping); testy a typy kontrol běží v `pnpm test` a `pnpm typecheck`. Lokálně:

- `node scripts/check-file-length.ts`: délka zdrojových souborů v celém repu (index i nové nesledované soubory) mimo `docs/design/`, `node_modules` a `apps/api/vendor/`; navíc se neberou migrace a konfigurace Laravelu (`apps/api/database/migrations/`, `apps/api/config/`) a generovaný `packages/contracts/src/schema.ts` (výjimky s důvodem v `scripts/file-length-exceptions.json`),
- `node scripts/check-typescript-only.ts`: mimo PHP jen TypeScript; JavaScript (`.js`, `.mjs`, `.cjs`, `.jsx`, i velkými písmeny) v gitu mimo `docs/design/`, `node_modules` a `apps/api/vendor/` shodí CI (výjimky s důvodem a odkazem na dokumentaci v `scripts/typescript-only-exceptions.json`),
- `node scripts/check-hermes-methods.ts`: kód, který běží v aplikaci, tedy `apps/mobile/src` a `packages/contracts/src` (mobil ho importuje ze zdrojů), bez testů, příběhů, `testSupport/` a složek `stories/`, nepoužívá metody, které Hermes v aplikaci nemá; seznam s náhradou a způsobem ověření je v `scripts/hermes-missing-methods.json` (běží v jobu `js`, potřebuje `pnpm install`),
- `node scripts/check-published-legal-texts.ts <základní revize>`: vydaná znění právních textů se nemění.

### Lokální CI se statusy v PR (#402)

GitHub Actions teď nepoběží (vyčerpaný limit). Joby z `.github/workflows/ci.yml` proto pouští lokálně skript a výsledek každého jobu zapíše do PR jako status commitu se jménem jobu (`file-length`, `legal-texts`, `api`, `compose`, `js`), takže ho ukáže `gh pr checks`.

**Běží buď lokální CI, nebo Actions, nikdy oboje** (rozhodnutí zakladatele). Režim určuje jen stav workflow `ci.yml` na GitHubu, žádné jiné nastavení:

```bash
node scripts/ci-mode.ts           # vypíše režim
node scripts/ci-mode.ts local     # gh workflow disable ci.yml: Actions nespouští nic, kontroly dělá lokální CI
node scripts/ci-mode.ts github    # gh workflow enable ci.yml: kontroly zase dělají Actions
```

- **`local`**: vypnutý workflow nespustí běh na žádnou událost (`pull_request` ani `push`), v PR jsou jen statusy z lokálního CI a slučuje se podle nich.
- **`github`**: workflow běží v Actions jako dřív; `scripts/ci-local.ts` odmítne běžet (návratový kód 2), aby statusy nevisely vedle check runů se stejnými jmény. Režim ověří i po čekání ve frontě a před každým zápisem statusu; když se mezitím přepnul na `github`, skončí, nový `pending` ani výsledek už nezapíše a jen svým `pending` zapíše `error` „CI přepnuto na GitHub Actions, lokální běh zastaven“ (smazat status API neumí). Výsledek pak dodají Actions po dalším pushi. Dokud nejsou zaplacené minuty, každý job v Actions skončí za pár sekund chybou o platbě, proto na `github` přepni až s minutami. Zapnutí nespustí zpětně běhy pro dřívější pushe; PR dostane kontroly z Actions až dalším pushem.

Hlava PR pushnutá ještě před vypnutím workflow má vedle statusů z lokálního CI i neúspěšné check runy z Actions se stejnými jmény (padly na platbě) a `gh pr checks` je ukáže obojí. Vyřeší to nový push do PR (třeba `git commit --allow-empty`) a lokální CI nad novou hlavou.

Lokální CI pusť nad PR před sloučením a po každém pushi do PR:

```bash
node scripts/ci-local.ts 402              # číslo PR: merge commit s cílovou větví, statusy na hlavu
node scripts/ci-local.ts <commit>         # commit na GitHubu (push do main), testuje se on sám
node scripts/ci-local.ts 402 --job api    # jen vybrané joby (--job jde opakovat)
```

- **Jediný zdroj příkazů je `ci.yml`.** Skript čte joby a kroky z `ci.yml` testovaného commitu a pouští je stejně jako Actions (`bash -e`, `if:`, `env`, `working-directory`, `timeout-minutes`). `runs-on` smí být `ubuntu-latest` nebo štítky RunsOn `runs-on=${{ github.run_id }}/…`; lokálně všechny tyto joby běží stejně v kontejneru runneru. Jiný runner je chyba, stejně jako štítek RunsOn s obrazem nebo runnerem Windows či macOS (`image=`, `runner=`). Akce z `uses:` mají vyjmenované lokální náhrady (`scripts/ci-local/actions`): checkout je dočasný worktree, `setup-php`, `setup-node` a `pnpm/action-setup` jen ověří, že runner má verze z `ci.yml`. Akce, vstup, služba, výraz nebo klíč, který skript nezná, běh shodí ještě před startem; nový krok v `ci.yml` tedy buď poběží lokálně stejně, nebo si řekne o náhradu. Filtr `changes` se lokálně nespouští a lokální CI standardně pouští všech pět kontrolních jobů.
- **U PR se testuje merge commit** `refs/pull/<N>/merge` (hlava sloučená s aktuální cílovou větví) jako `actions/checkout` u `pull_request`; z něj je i `ci.yml` a `docker-compose.yml`. Skript ověří, že rodiči merge commitu jsou cíl a hlava PR; zastaralý merge commit chvíli zkouší znovu. Statusy jdou na hlavu PR, kam je zapisují i check runy Actions. PR v konfliktu s cílovou větví se netestuje: skript to napíše a jobům zapíše `error`.
- **Kde joby běží.** Každý job má jako na Actions vlastní čistý checkout (dočasný git worktree commitu, nic z pracovní kopie ani z jiného jobu) a vlastní projekt Compose s unikátním jménem a override `docker/ci-local/compose.yml`, který nepublikuje porty, takže běh nepřekáží `pnpm dev`. Joby kromě `compose` běží v kontejneru runneru (`docker/ci-local/runner`: image API s PHP + Node 24, pnpm a psql); služba jobu z `ci.yml` (`services:`) vzniká přímo z `ci.yml` (image, `env`, healthcheck z `options`, bez volume a init skriptů z `docker-compose.yml`) a runner s ní sdílí síť, takže Postgres je jako na Actions na `127.0.0.1:5432`. Job `compose` sám řídí Docker, proto běží na hostiteli s `COMPOSE_PROJECT_NAME` a `COMPOSE_FILE` izolovaného projektu.
- **Úklid** proběhne vždy, i po selhání, Ctrl-C, SIGTERM nebo zavření terminálu (SIGHUP): `docker compose down -v` projektu každého jobu a smazání dočasných checkoutů. Store pnpm a cache Composeru jsou externí volume (`remeslobot-ci-local-pnpm`, `remeslobot-composer-cache`) a zůstávají.
- **Hlava PR** se určí po získání zámku (změnu během čekání ve frontě skript ohlásí a testuje novou hlavu) a statusy patří tomuto commitu. Když do PR během běhu přibude push, nový commit statusy nemá (`gh pr checks` ukazuje jen hlavu); skript to na konci napíše a běh je potřeba zopakovat.
- **Jeden běh naráz.** Druhý běh na stejném počítači počká ve frontě s hláškou, kdo běží; zámek procesu, který už neběží, atomicky převezme (zbývá jen zanedbatelný souběh tří čekajících najednou, ten skript ohlásí). Ctrl-C během čekání nic nespustí ani nezapíše. Žádný job nezůstane na `pending`: po chybě skriptu dostane `error`.
- **Logy** každého jobu jsou v `.ci-local/logs/<commit>/<job>.log` (gitignorované, jako všechno mimo seznam v `.gitignore`). Popis statusu nese čas a u selhání jméno kroku s návratovým kódem a cestu k logu; text chyb a výstup jsou jen v logu, hodnoty proměnných nikde. Na konci skript vypíše souhrnnou tabulku; návratový kód je nenulový, když některý job neprošel.
- **Mez:** `fetch-depth` z `actions/checkout` se nerespektuje, checkout má vždy celou historii repa. Krok, který na Actions bez `fetch-depth: 0` potřebuje historii (`git log`, `git merge-base`), lokálně projde, ale na Actions by padl.
- Celý běh trvá kolem 6 minut, nejdéle `api`; první běh na počítači déle (postaví image runneru a naplní store pnpm). Až bude server (#119), poběží skript tam.

## Útrata za model a kurz ČNB (#1117)

- Stropy útraty jsou v korunách, útrata v mikro-USD. Převádí ji denní kurz ČNB z tabulky `usd_exchange_rates`, kterou plní `php artisan ai:fetch-usd-rate` (scheduler ve 14:45 a 16:30 pražského času). Den bez kurzu bere poslední známý; bez jakéhokoli kurzu jde alarm.
- **Po nasazení na nové prostředí** jednou ručně stáhni kurz a doplň dny od začátku měsíce: `php artisan ai:fetch-usd-rate`, pak `php artisan ai:fetch-usd-rate --day=YYYY-MM-01` (víkendový den uloží páteční lístek). Odchozí HTTPS na `api.cnb.cz` je nárok na server (#119).
- Kurz mimo pásmo `ai.exchange_rate.crowns_per_usd` nebo se starým či budoucím dnem se neuloží a jde do alarmu. Aplikace uložený řádek nezmění ani nesmaže; chybný řádek smaže vlastník schématu (`psql` pod rolí vlastníka, spojení `pgsql_owner`: `delete from usd_exchange_rates where valid_on = 'YYYY-MM-DD'`) a pak se den znovu stáhne přes `--day`.

## Databáze a oddělení firem

- Aplikace se připojuje jako `remeslobot_app`, role bez `BYPASSRLS`. Vlastník schématu musí být superuser nebo mít `BYPASSRLS` (kvůli `FORCE ROW LEVEL SECURITY`), jinak by datové migrace neviděly žádné řádky. Migrace běží jako vlastník schématu `remeslobot` přes připojení `pgsql_owner` (`php artisan migrate --database=pgsql_owner`). Kdyby aplikace běžela pod superuserem, RLS by nechránila nic.
- Do prvního nasazení se existující migrace ještě upravují (po změně `docker compose down -v`). Od prvního nasazení jsou migrace jen dopředné.
- `db:wipe`, a tedy i `migrate:fresh`, maže s tabulkami i funkce a procedury schématu aplikace (`App\Support\Database\Wipe`, #377), takže změněný grant nebo návratový typ funkce v migraci platí hned bez `down -v`. Funkce rozšíření (`btree_gist`) zůstávají. Co mimo rozsah wipe visí na funkci aplikace (třeba pohled nebo RLS politika v jiném schématu), to wipe nesmaže a spadne s chybou, která ten objekt jmenuje. Tabulky i funkce maže jedna transakce, takže selhaný wipe nechá databázi beze změny (i s tabulkou `migrations`) a další `migrate:fresh` spadne stejně, dokud se závislý objekt neodstraní. To neplatí s `--drop-views` a `--drop-types` (repo je nepouští): pohledy maže Laravel před touto transakcí a typy po ní, každé zvlášť, takže po selhání můžou být pohledy, nebo tabulky i funkce pryč. `migrate:fresh` wipuje jen databázi s tabulkou `migrations`: lokální DB, kterou dřív wipnul starý kód bez následné migrace (funkce zůstaly, tabulky ne), proto potřebuje `migrate:fresh` dvakrát (první běh jen migruje); s existující tabulkou `migrations` stačí jednou.
- Role a práva jsou v `docker/postgres/roles.sql`, jediném zdroji pro lokální Docker (`init.sql` ho pustí při prvním startu prázdného svazku pro `remeslobot` i `remeslobot_test`), CI, eval sadu i produkci (viz Role v databázi mimo Docker). Starší lokální svazek smaž: `docker compose down -v`. Starý `apps/api/.env` z doby před oddělením rolí smaž taky (nebo přepiš `DB_USERNAME`/`DB_PASSWORD` na `remeslobot_app` a doplň `DB_OWNER_*` a `DB_RETENTION_*` podle `.env.example`), jinak aplikace poběží jako superuser a RLS nebude chránit nic.
- Testy před smazáním dat ověří, že aplikace i vlastník míří na stejnou databázi s příponou `_test`. Testy v `tests/Feature` běží v transakci, která se na konci vrátí (hlavní spojení i `pgsql_log`, takže záznam volání modelu se v nich necommitne; volání modelu testuj v `tests/Integration`). Vlastnosti, které se projeví až po commitu (kontext jen pro transakci, joby po sobě na jednom spojení), ověřují testy v `tests/Integration` bez obalující transakce.
- Firemní tabulka v migraci: `CompanyTable::scope($table)` přidá `company_id` a unikát pro složené cizí klíče, `CompanyTable::foreign($table, 'job_id', 'jobs')` udělá cizí klíč v rámci firmy (tabulka zakázek `jobs`; fronta Laravelu je proto v `queue_jobs`) a `CompanyTable::enableRls('appointments')` zapne RLS. Test hlídá, že žádná tabulka s `company_id` RLS nemá vypnutou.
- Za kterou firmu kód pracuje, říká `CompanyContext` ve dvou úrovních:
  - `CompanyContext::run($companyId, fn () => …)` („pracuju s daty firmy“) otevře transakci a nastaví v ní `app.company_id` pro RLS. Platí jen pro tu transakci a jen na spojení, na kterém běží (výchozí je hlavní; jiné jde předat třetím parametrem). Firemní data se čtou a zapisují jen tady: modely s `BelongsToCompany` i `Company` (společný `CompanyScope`) bez `run()` téže firmy na svém spojení číst odmítnou a stráže zápisu (`BelongsToCompany`, `Company`) zápis odmítnou; firmu pro to vrací `CompanyContext::active($connection)`.
  - `CompanyContext::actingFor($companyId, fn () => …)` („za koho pracuju“) řekne firmu jen v PHP a transakci neotevře. Patří tam, kde se čeká na něco mimo databázi, typicky volání modelu v tahu parťáka: spojení jinak visí desítky sekund `idle in transaction` a akce v tahu by byly savepointy jedné dlouhé transakce. Firemní model se tu nečte (chyba místo tichého prázdna z RLS). Routy API, které čekají na síť (ARES, #74), používají middleware `company.without_transaction`: token a členství se ověří v krátké transakci, kontroler běží jen v `actingFor` a firemní data čte v `CompanyContext::run` nebo zapisuje přes `Actions::run`.
  - V kontextu firmy nejde přepnout na jinou firmu (`actingFor()` ani `run()` jiné firmy, na žádném spojení, v žádném směru); vnořit tutéž firmu jde.
  - `CompanyContext::current()` vrací firmu z obou úrovní, nezávisle na spojení. (`actingFor` není doménový Rozsah z `CONTEXT.md`.)
- Technický log mimo `Actions::run` (zatím jen záznamy volání modelu `model_calls`) zapisuje aplikace vlastním spojením `pgsql_log` v krátké transakci a čte hlavním spojením v `CompanyContext::run`. `pgsql_log` se přihlašuje stejnou rolí `remeslobot_app`, je tu jen kvůli samostatné transakci. Migrace logu zapne RLS a nastaví práva přes `CompanyTable::enableLogRls('model_calls')`: aplikace čte a zapisuje (UPDATE ani DELETE nemá), retence čte a maže, nezávisle na výchozích právech schématu. Firmu bere z `actingFor`; bez firmy smí být jen eval. Čas záznamu a konec retence (nejvýš 30 dní) určuje databáze, `model:prune` maže každou hodinu (záznam tedy zmizí nejvýš 30 dní + 1 h po vzniku) a záznam se maže i s firmou. Model nevolej se zamčenou firmou (`lockForUpdate`): zápis logu čeká na zámek volajícího, po `lock_timeout` (5 s) selže a nahlásí se. Ani v transakci, která firmu zakládá: zápis firmu ještě nevidí, hned selže na cizím klíči (23503) a nahlásí se. Názvy spojení jsou v `App\Support\Tenancy\Connections`, role v `App\Support\Tenancy\Roles`. Vstup a výstup (`request`, `response`) jsou v kanonickém formátu portu s `format_version` (kodek `App\Domain\Ai\Canonical\Codec`, ADR 0041), obrázky jen jako odkaz a otisk; záznamy jiné verze se nemigrují. Pro tah parťáka (`purpose = turn`) je nezapsaný záznam selháním volání, jinak se jen nahlásí.
- Mazání po retenci běží jako `remeslobot_retention` přes připojení `pgsql_retention` (`DB_RETENTION_*`, bez výchozí role: chybějící `DB_RETENTION_USERNAME` shodí až použití spojení). Role má `BYPASSRLS`, ale není superuser ani vlastník schématu a smí jen to, co jí migrace výslovně povolí (u `model_calls` SELECT a DELETE). Retenční spojení nepotřebuje jen retence (`model:prune`), ale i požadavky HTTP a workery: „zapomeň“ (z aplikace i od Báry) přes něj maže paměť nástrojů.
- Záznamy volání modelu v lokálním stacku ukáže `docker compose exec api php artisan model:calls` (poslední volání: čas, účel, model, tokeny, útrata, firma; `--purpose`, `--company`, `--limit`) a `model:calls <id>` (jedno volání celé: systém, nástroje, zprávy, výsledky nástrojů, odpověď). Přehled napříč firmami čte úzká funkce `model_call_overview` jen s technickými údaji, obsah volání se čte pod RLS v kontextu firmy záznamu; záznam evalu bez firmy aplikace nevidí. Příkaz jen čte a klíče z `config/ai.php` ani hodnotu hlavičky `Authorization` neukáže.
- **Zapisovat do firemních tabulek jde jen přes `Actions::run(Actor, Action)`.** RLS povolí zápis i mazání jen s transakčním příznakem, který nastavuje jen `Actions`; jinak databáze zápis odmítne. Výjimku pro mazání mají role s `BYPASSRLS` a superuser, pouze v mezích svých databázových práv (ADR 0035). Chrání to před omylem, ne před úmyslným obejitím: příznak jde v SQL nastavit i ručně, proto ho test hledá v kódu. Akce je třída implementující `App\Domain\Actions\Action`.
- Testy izolace používají `Tests\Support\Companies::two()`, které vrátí dvě firmy. Každá nová tabulka a akce má test, že firma A neuvidí ani nezmění data firmy B.
- Všechna spojení do PostgreSQL mají sezení v UTC (`timezone` v `config/database.php`).

### Role v databázi mimo Docker

V produkci (a v jakékoli databázi mimo lokální Docker) založ role před první migrací. `docker/postgres/roles.sql` pusť v cílové databázi jako superuser, nebo na spravovaném Postgresu jako role s `CREATEROLE`, `CREATEDB` a `BYPASSRLS` (superuser není potřeba; ověřeno na PostgreSQL 18). Ta musí smět dát práva na databázi (vlastník databáze) a být vlastníkem schématu z `owner`, nebo jeho členem:

```bash
psql "$ADMIN_URL" -v ON_ERROR_STOP=1 \
  -v owner=remeslobot \
  -v app_password="$DB_PASSWORD" \
  -v retention_password="$DB_RETENTION_PASSWORD" \
  -f docker/postgres/roles.sql
```

- `owner` je vlastník schématu, pod kterým běží migrace (`DB_OWNER_USERNAME`); nově vytvořené tabulky přes výchozí práva zpřístupní aplikaci. Musí být superuser nebo mít `BYPASSRLS` (viz výš).
- Skript založí chybějící `remeslobot_app` a `remeslobot_retention` a u existujících vynutí atributy a heslo: obě `LOGIN NOCREATEDB NOCREATEROLE`, aplikace `NOBYPASSRLS`, retence `BYPASSRLS`. `SUPERUSER` a `REPLICATION` smí měnit jen superuser: když skript pouští superuser, rolím je odebere, jinak jen v `pg_roles` ověří, že je žádná z rolí nemá, a skončí chybou s návodem dřív, než cokoli změní. Role, kterou založil někdo jiný, smí role bez superuser měnit jen s `ADMIN OPTION` (od PostgreSQL 16); role založené skriptem ji mají. Jde pustit opakovaně, třeba po rotaci hesel. Bez kterékoli proměnné skončí chybou.
- Jména rolí jsou pevná (`App\Support\Tenancy\Roles`): `DB_USERNAME` musí být `remeslobot_app`, `DB_RETENTION_USERNAME` `remeslobot_retention`. Migrace, která rolím nastavuje práva, jiné jméno v konfiguraci odmítne; bere jméno tak, jak se s ním Laravel přihlásí, tedy i z `DB_URL`.
- Migrace (`php artisan migrate --database=pgsql_owner`) potřebují obě role už založené: `CompanyTable::enableLogRls` a `SharedTable::readOnlyForApp` jim nastavují práva a když některá v `pg_roles` chybí, migrace srozumitelně selže (kontrola je jedna, `Roles::assertMigratable`). Přihlašovací údaje retence (`DB_RETENTION_*`) migrace nepotřebuje, běžící aplikace ano (požadavky HTTP, workery, `model:prune`).

## Log událostí a konzumenti

- Akce zapisuje doménovou událost přes `$context->record(SomethingHappened::class, $aggregateId, $payload)`: v transakci akce, takže vznikne jen se změnou stavu (ADR 0038). Typ je třída s rozhraním `App\Domain\Events\EventType` v podsložce `Events` svého modulu, registrovaná tagem `EventsServiceProvider::TYPES`; payload má jen ID a fakta, registr odmítne pole ze seznamu zakázaných (`ForbiddenFields`, ADR 0040).
- Konzument (`App\Domain\Events\Consumer`, tag `EventsServiceProvider::CONSUMERS`) zpracuje každou událost v transakci s posunem svého kurzoru v `event_consumers`; nový začne od začátku logu, nebo od teď (`startsAt()`). V `handle` jen krátká práce v databázi, účinky mimo ni (push, model) přes job po commitu klíčovaný ID události. Pouští je služba `events` (`php artisan events:work`, trvale; `--once` zpracuje, co je, a skončí). Po prvním selhání se dotčená firma odloží a ostatní firmy pokračují bez čekání. Odložená firma zachová pořadí událostí a opakuje zpracování exponenciálně; po třech neúspěšných pokusech se zastaví a čeká na zásah provozu. Rozhodnutí odložit firmu hned vychází ze zadání #128; počet tří pokusů je implementační nastavení. Seznam pro provoz je `docker compose exec events php artisan events:blocked`, po opravě lze urychlit opakování přes `docker compose exec events php artisan events:retry <konzument> <company-uuid>`; přehled lze stránkovat pomocí `--limit` a `--offset`. Před dosažením limitu se opakuje automaticky. Pokud se nepodaří uložit samotné odložení, globální kurzor bezpečně počká s exponenciálním odkladem, aby se událost neztratila. Přehled obsahuje jen ID a technický stav, nikoli obsah. Odstavení se jednou hlásí do provozního logu; pro administrační rozhraní a doručování upozornění navazuje ticket #169 (monitoring provozu řeší #119). Konzumenta testuj v `tests/Integration`: v obalující transakci Feature testu události nikdy neuvidí.
- **Po logické obnově databáze do jiného clusteru** (`pg_dump`/`pg_restore`, ne fyzická záloha ani replika) nesedí transakce v logu ani v kurzorech a worker skončí chybou „cursor from another cluster“. Před spuštěním workeru je jako vlastník schématu srovnej (u každého konzumenta poslední zpracované `seq`, tedy `last_seq` z obnovené tabulky):

  ```sql
  update domain_events set tx_id = '0';
  update event_consumers set last_tx_id = '0';
  update event_consumer_blocks set last_tx_id = '0';
  ```

  Staré události se pak řadí jen podle `seq` a kurzor `('0', last_seq)` pokračuje za poslední zpracovanou. Hranice je přesná jen pro události, které se v obou pořadích řadí stejně: pár událostí souběžných transakcí těsně u kurzoru se může zpracovat znovu nebo přeskočit, proto po obnově zkontroluj konzumenty, u kterých na tom záleží.

### Obnova ze zálohy a výmazy (#297, ADR 0040)

Záloha databáze starší než výmaz člověka vrátí i jeho údaje. Výmaz proto zapisuje ID do tabulky `erasure_ledger` a `erasures:copy` (plánovač, každou minutu) ji kopíruje na disk souborů do `$FILE_STORAGE_ROOT/erasure-ledger/<firma>/<člověk>.json`. Jsou v ní jen ID a čas.

- **Kopie mimo server:** složku `erasure-ledger` kopíruj mimo server průběžně a zvlášť, ne jen s noční zálohou souborů. Soubory se v ní jen přidávají. Výmaz, který se od poslední kopie mimo server stal, se po ztrátě celého serveru nezopakuje.
- **Po každé obnově databáze nebo disku souborů**, dokud stojí API, workery i plánovač (jinak by Bára mohla vymazanému napsat):
  1. Po logické obnově srovnej `tx_id` podle odstavce výš.
  2. Když se obnovoval i disk souborů, vrať složku `erasure-ledger` z nejnovější kopie, nikdy ze stejně staré zálohy jako databázi.
  3. Pusť `php artisan erasures:repeat`. Lidi, které záloha vrátila, vymaže znovu se vším, co výmaz maže; vystavené doklady nechá. Vypíše, kolik výmazů zopakoval a kolik selhalo.
  4. Skončí-li chybou, aplikaci nespouštěj: ID nepovedených jsou v logu, oprav příčinu a pusť ho znovu. Už vymazané přeskočí. Chybějící složku hlásí chybou, prázdnou ne.
  5. Vymazané účty (#1627, `$FILE_STORAGE_ROOT/erasure-ledger/accounts/<uživatel>.json`) smaže týž příkaz i s firmou a doklady, ještě před lidmi. Složky všech vymazaných firem, které vrátila obnova disku (i samotného, bez databáze), pak domaže `accounts:erase` (plánovač, každých pět minut). Žádosti o smazání účtu, které v databázi zbyly, `erasures:repeat` posune aspoň na sedm dní ode dneška: uživatel mohl účet po záloze obnovit a databáze o tom neví. Bez kroku 3 by plánovač takový účet nevratně smazal, proto ho nespouštěj dřív.
  6. Ručně zkontroluj místnosti bez člověka se vzkazy ze skrytého čísla: záznam zná jen ID lidí, takže vzkaz, který řemeslník vymazanému přiřadil až po záloze, opakování nenajde.

  Když krok 3 někdo zapomene, `erasures:copy` každou minutu končí chybou a jednou za hodinu zapíše do logu kritické upozornění s ID lidí a účtů, kterým se údaje vrátily. Sám nic nemaže.

## Návrhy a deník parťáka

- Návrh vzniká, odpovídá se na něj a stahuje se jen přes `App\Domain\Proposals\Proposals` (`raise`, `answer`, `withdraw` za parťáka, `confirmCancel` za řemeslníka); krok deníku zapisuje jen `App\Domain\Steps\Steps::record`. Druh návrhu, navazující krok, odložený příkaz a subjekt jsou moduly v podsložkách `Types`, `FollowUps`, `Commands`, `Subjects` registrované v `ProposalsServiceProvider` (registry dědí `App\Support\Registry\NamedRegistry`); architektonický test hlídá, že jádro jejich jména ani třídy nezná. Odložený příkaz běží v transakci konzumenta: jen zápis do databáze, nic mimo ni, nehází (kontrakt na `DeferredCommand::execute`).
- Rozhodnutý návrh vyřídí konzument `proposals.executor` ve workeru `events:work`. Připomenutí otázek a nabídky zrušení schválení dělá `php artisan proposals:follow-up`, který plánovač (`schedule:work` nebo cron se `schedule:run`) pouští každou minutu (`withoutOverlapping(5)`); selhaný krok odloží exponenciálně a nahlásí jen poprvé.
- Otisk obsahu návrhu a podepsaná zpráva souhlasu jsou kanonický JSON podle RFC 8785 (`App\Support\Json\CanonicalJson`); vektory pro telefon jsou v `packages/contracts/signatures`.

## Soubory a kontrola virů (#160)

- **Kontrola:** příchozí obsah (`Files::storeIncoming`, i soubory od řemeslníka) projde antivirovou kontrolou ve frontě (`default`, job `ScanFileObject`). Job pošle konzument události `file.stored` (i po obnově po pádu) a nové nahrání už ohlášeného obsahu. Verdikt zapíše `Files::recordScan` a `Files::read` vydá jen čistý obsah. Obsah od systému je podle #146 čistý.
- **Zavirovaný a neověřitelný obsah:** zavirovaný obsah job smaže z disku a upozornění uvede název viru. Obsah, který ClamAV kvůli limitům neprohlédne celý („nešlo ověřit“), se jen skryje. Upozornění (návrh `notice` k souboru) založí konzument události `file.scanned` pro každou vazbu na obsah, takže se neztratí ani po pádu; smazaný soubor přeskočí.
- **Výpadek kontroly:** job ho zopakuje (3 pokusy). Po vyčerpání pokusů obsah zůstane nedostupný, přijde upozornění a nové nahrání téhož obsahu kontrolu spustí znovu.
- **Adaptéry:** moduly v registru `app/Domain/Files/Scanning/Scanners` (`clamav`, `fake`), vybírá je `FILES_SCANNER`. `fake` jde zvolit jen v testech a lokálním vývoji, jinak aplikace nenaběhne.
- **ClamAV:** služba `clamav` (`clamav/clamav-debian`, amd64 i arm64) v docker-compose, port 3310 jen uvnitř sítě compose. Limity kontroly (`CLAMAV_STREAM_MAX_LENGTH`, `CLAMAV_MAX_FILE_SIZE`, `CLAMAV_MAX_SCAN_SIZE`) musí pokrýt největší povolený upload z #146 (test) a obsah nad nimi ClamAV hlásí (`AlertExceedsMax`).
- **Noční okno údržby** (`FILES_MAINTENANCE_START`, výchozí 01:00, `FILES_MAINTENANCE_MINUTES`, `FILES_MAINTENANCE_TIMEZONE`; jediný zdroj je prostředí docker-compose, které je předá aplikaci i službě `clamav-update`):
  - databázi virů aktualizuje jen služba `clamav-update` a pak pošle `clamd` příkaz `RELOAD` (`clamd` sám znovu nenačítá, `SelfCheck 0`); neúspěch zkusí v okně ještě dvakrát a čerstvý svazek stáhne hned při startu;
  - `clamd` se načítá bez paralelní kopie (`ConcurrentDatabaseReload no`);
  - ukládání souborů v okně (nahrávání i systémové) vrací odmítnutí `file_maintenance` s `retry_after`;
  - kontroly počkají na konec okna;
  - testy okno vypínají (`FILES_MAINTENANCE_ENABLED=false` v `phpunit.xml`), aby sada nezávisela na denní době.
- **První start** stahuje databázi virů několik minut.

## Mobil (#32)

- **Vývojové sestavení, ne Expo Go.** Apple a Google potřebují nativní kód, proto `pnpm --filter @remeslobot/mobile ios` (`expo run:ios`) a `android` (`expo run:android`) aplikaci sestaví. Potřebuješ Xcode, CocoaPods a pro Android Android Studio. Když `xcode-select` ukazuje na Command Line Tools, spusť sestavení s `DEVELOPER_DIR=/Applications/Xcode.app/Contents/Developer`. Složky `ios/` a `android/` se generují a necommitují.
- **Fotka do rozhovoru** (#325) je `expo-image-picker`: po stažení změny je potřeba nové vývojové sestavení, starší foťák v liště neukáže. V iOS simulátoru fotoaparát není, jde jen výběr z galerie.
- **Verze** Expo a nativních balíčků jsou připnuté přesně (Expo SDK 58, `expo` 58.1.1, bez `~` a `^`). Nová verze balíčku smí do lockfile až dva týdny po vydání: hlídá to pnpm (`minimumReleaseAge` v `pnpm-workspace.yaml`); výjimka `@types/node` platí do 11. 11. 2026.
- **Pody GoogleSignIn** potřebují modulární hlavičky: bez Google ID je doplní `expo-build-properties` (`ios.extraPods` v `app.config.ts`), s ID plugin knihovny.
- **Konfigurace** jen v TypeScriptu: `app.json` a `app.config.ts`. Proměnné prostředí: `EXPO_PUBLIC_API_URL` (výchozí lokální API), `EXPO_PUBLIC_GOOGLE_WEB_CLIENT_ID` a `EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID` (bez nich je Google vypnutý; stejná ID patří do `GOOGLE_CLIENT_IDS` na serveru). `EXPO_PUBLIC_VOICE_URL` je adresa služby `voice` (`docker-compose.yml`, profil `voice`); bez ní se „Přečíst nahlas“ neukáže. Telefon potřebuje HTTPS, `http` projde jen v simulátoru s vývojovým sestavením. Apple potřebuje na serveru `APPLE_CLIENT_IDS=cz.remeslobot.app`. `EXPO_PUBLIC_APPLE_SIGN_IN=off` sestaví aplikaci bez Sign in with Apple: bezplatný tým Applu (Personal Team) tu schopnost nepodepíše, takže sestavení kabelem na vlastní iPhone (`expo run:ios --device`) bez placeného účtu potřebuje tenhle vypínač; tlačítko Apple se pak neukáže. Totéž platí pro oznámení a `EXPO_PUBLIC_PUSH=off` (schopnost Push Notifications): aplikace pak oznámení nenabídne. `GOOGLE_SERVICES_JSON` je cesta ke `google-services.json` z Firebase, bez něj Android token pro oznámení nedá. Na zařízení nastav i `EXPO_PUBLIC_API_URL` a `EXPO_PUBLIC_GATEWAY_URL` na adresu počítače (ve stejné Wi-Fi stačí `http://<jméno>.local:8000/api` a `ws://<jméno>.local:8080`).
- **Trasy** jsou tenké soubory v `src/app` (Expo Router); obrazovky a logika jsou v doménových složkách (`signIn`, `consents`, `session`, `device`, `api`). Kdo kam smí, určují chráněné trasy podle stavu sezení (`session/navigationGuards.ts`).
- **API** jen přes generovaného klienta z `packages/contracts` (`api/createApi.ts`): token zařízení z `expo-secure-store`, při 401 ho aplikace zapomene. Každý požadavek, i čtení, nese hlavičku `Idempotency-Key` (UUIDv7 z telefonu, ADR 0043). Ťuknutí znovu po výpadku sítě pošle stejný klíč (`IdempotentWrite`, `RequestKey`); u přihlášení přes Apple a Google i stejný nonce. Fronta ani automatické opakování v mobilu nejsou (chování bez signálu je #112).
- **Zařízení** se po přihlášení registruje (`PUT /devices/{id}`) s nativním push tokenem telefonu (APNs, FCM; `expo-notifications` bez služby Expo Push), když jsou oznámení povolená, jinak s `push_token: null`. O povolení žádá až „Povolit“ na kartě nabídky nebo vypínač v Účtu (#304). Token z vývojového sestavení iOS platí jen v sandboxu APNs: server pak potřebuje `APNS_HOST=https://api.sandbox.push.apple.com`.
- **Registrace:** texty obrazovky (nadpis, vysvětlení, políčka souhlasů, informace pod nimi, tlačítko) jsou z `GET /legal-documents` → `registration_texts.sections` (`consents/apiRegistrationTexts.ts`), prostý text. Registrace pošle ke každému souhlasu `name`, `version` a `hash` a k textům obrazovky `version` a `hash` z téže odpovědi. Odkaz na zásady ochrany osobních údajů a záznam o jejich zobrazení jsou #178.
- **Testy** (`pnpm test`) jdou přes šev klienta API s falešným `fetch` (`src/testSupport`), bez React Native.
- **Tokeny návrhu** (#422) jsou jeden modul `src/ui/theme/`: barvy po rolích z návrhu 8a (`colors.text`, `fill`, `line`, `disabled`, `bara`, `status` a lidé; text, výplň a okraj jsou různé typy; hodnoty OKLCH z návrhu se převádějí na sRGB), typografie v systémovém písmu (bez stažených písem), velikosti ovládání L 52 / M 44 / S 36 (výška dotyku 52), poloměry a rozestupy. Komponenty v `src/ui/<doména>/` berou hodnoty jen odtud; literál barvy ve zdrojáku, text v barvě mimo `colors.text` a registry, barva textu bez ověřeného podkladu, kontrast textu pod 4.5 : 1, odstín stavu blíž než 30° k člověku a Žár na tlačítku shodí test nebo typovou kontrolu. Barvu člověka dává `personColor(id)` z jeho stabilního ID, bez výčtu jmen.
- **Storybook** (`@storybook/react-native` s lehkým UI) je jen ve vývojovém buildu: ve vývojové aplikaci otevři `remeslobot://storybook` (simulátor: `xcrun simctl openurl booted remeslobot://storybook`). Příběhy leží vedle komponent (`*.stories.tsx`), konfigurace v `.rnstorybook/` (`storybook.requires.ts` generuje Metro, commituje se). Do produkčního balíčku (`expo export`, vydání z Xcode) ho nepustí `metro.config.ts`: mimo `NODE_ENV=development` jsou importy Storybooku prázdné moduly a trasa je za `__DEV__`. Telemetrie Storybooku je vypnutá.

## Kontrakt API

Mobil a gateway volají API jen přes klienta z `packages/contracts`, generovaného z OpenAPI. Po změně API spusť `pnpm contracts` a výsledek commitni; CI selže, když kontrakt neodpovídá API.

`pnpm contracts` vyexportuje OpenAPI proti čerstvě zmigrované testovací databázi `remeslobot_test` (stejně jako CI), selže na typu `mixed` (prázdné schéma `{}`) a přegeneruje klienta. Testy API ověřují skutečné odpovědi proti kontraktu (`Tests\Support\ApiContract`); pole, které kontrakt nezná, test shodí.

Interní endpointy telefonu (`/internal/phone/*`, volá je služba `voice`) v OpenAPI nejsou: jejich zdrojem pravdy jsou psaná JSON Schema v `packages/contracts/phone`, podpis popisuje `packages/contracts/signatures/voice-request.json` (#1008) a jeho klíč je `VOICE_REQUEST_SECRET` (aspoň 32 znaků, jinak API odmítne všechno). Typy v `packages/contracts/src/phone` hlídá test proti příkladům ve schématech, stejné příklady ověřuje PHP přes `Tests\Support\Contracts::validator()`.

Odmítnutí (409, 422, 429) má v kontraktu jedno schéma `Rejection` (`code`, `message`, u 429 `retry_after`); doplňuje ho rozšíření Scramble `app/Http/OpenApi/RejectionResponses.php` (#207), stavy jsou moduly v `app/Http/OpenApi/Rejections/Statuses`. Neplatné UTF-8 v dotazu nebo těle odmítne hranice vstupu dřív než cokoli jiného (middleware `RequireValidUtf8` ve skupině `api` a u stavu výlohy `/api/storefront/{slug}/live`, kód `invalid_utf8`, #920), takže 422 s `Rejection` má v kontraktu každá routa API; cestu s neplatným UTF-8 odmítne už framework jako 400. 429 je sdílená odpověď `TooManyRequests` s hlavičkou `Retry-After` a dostane ji každá routa za limiterem z `App\Http\RateLimits`. `Rejection` je v PHPStanu kontrolovaná výjimka: metoda, ze které může uniknout, ji má v `@throws`, a implementace rozhraní nebo potomek ji smí vyhodit, jen když ji deklaruje i rozhraní či rodič, a žádná metoda aplikace ji nesmí schovat za `@throws \Exception` nebo `\RuntimeException` (`tests/Support/PHPStan`). Closure ani jiný callable (first-class callable, closure z proměnné, pole, `Closure::fromCallable`), který odmítá, smí jen do parametru označeného `@param-immediately-invoked-callable` (pomocníci aplikace jako `SessionLock::run`, `CompanyContext::run` nebo `App\Support\Database\Transaction::run` místo `DB::transaction`); metodě z vendoru (`DB::transaction`, `Cache::remember`, kolekce) ho vlastní pravidlo nepustí, protože PHPStan by odmítnutí volající metodě nepřičetl; body vyhození čte z typu argumentu a parametr, který nepozná, hlásí. Odmítající closure nejde ani vrátit z metody, návratový typ odmítnutí nenese. Test pravidel běží bez Larastanu i s ním. Stub pro vendor nejde: Larastan tytéž třídy stubuje sám a druhá deklarace je chyba, kterou nelze ignorovat. Scramble pak odmítnutí vidí až v kontroleru.

## Přihlášení a zařízení (#13)

- `POST /api/auth/phone/code` pošle kód z SMS (jen na mobilní čísla z `SIGN_IN_SMS_REGIONS`; kód, zámky, limity, nonce, platnost tokenu a retence jsou v `config/sign_in.php` a jdou měnit proměnnými `SIGN_IN_*`), `POST /api/auth/nonce` vydá jednorázový nonce pro Apple a Google, `POST /api/auth/{phone|apple|google}` přihlásí nebo zaregistruje (s `device` a u nového uživatele všemi `consents`, u registrace telefonem i s povinným `email`). Odhlášení zařízení uvolní. Token vyprší po 90 dnech nečinnosti. Limity podle adresy berou `REMOTE_ADDR` (IPv6 jen /64); kdyby před API přibyl load balancer nebo CDN, je nutné `trustProxies` jen pro něj, jinak by všichni sdíleli jednu adresu. Registrace založí uživatele a firmu s ním jako vlastníkem. Odpověď nese token pro `Authorization: Bearer`; server drží jen jeho SHA-256. Odpověď na odeslání kódu nese počet jeho číslic `code_length` (`SIGN_IN_CODE_DIGITS`); podle něj mobil vykreslí políčka (#438).
- `POST /api/auth/email/code` pošle kód k ověření e-mailu při registraci a `POST /api/auth/email/confirm` ho ověří a vydá jednorázový doklad `email_proof` svázaný s e-mailem (#210). Registrace doklad zatím nežádá. Pravidla kódu jsou stejná jako u SMS, globální denní strop je zvlášť (`SIGN_IN_EMAIL_CODES_PER_DAY`). Kanály kódu jsou moduly v `app/Domain/Users/Codes/Channels`. Odesílatel je `EMAIL_SYSTEM_FROM`, jinak `SES_FROM_ADDRESS`; bez doručujícího ovladače vrátí `code_not_sent`.
- Způsoby přihlášení (`app/Domain/Users/Methods`), souhlasy (`app/Domain/Users/Consents`) a ovladače SMS (`app/Domain/Sms/Drivers`) jsou moduly v registrech; nový = nový modul a registrace v service provideru. Modul způsobu přihlášení dodá i pravidla validace svých údajů (`rules()`). Nový způsob potřebuje i funkci `find_user_id_by_{jméno}` (`UserTable::lookupFunction`) a druh v `user_identities_kind_check` (test hlídá soulad).
- SMS: `SMS_DRIVER=fake` nikam neposílá, lokálně (`APP_ENV=local`) zapíše kód do logu. Apple a Google: `APPLE_CLIENT_IDS`, `GOOGLE_CLIENT_IDS` (čárkou oddělené ID aplikací); prázdné = vypnuto. `APPLE_SIGN_IN_TEAM_ID`, `APPLE_SIGN_IN_KEY_ID` a `APPLE_SIGN_IN_PRIVATE_KEY_BASE64` (soubor .p8 v base64) jsou klíč „Sign in with Apple“, kterým výmaz účtu zruší přihlášení u Applu (#1627); dokud chybí, přihlášení funguje, ale token se neuloží a provoz dostane kritický záznam.
- Routy s middlewarem `user` běží v `UserContext::run` uživatele tokenu; `company` (za ním) otevře `CompanyContext::run` firmy z `{company}` jen aktivnímu členovi. `company.without_transaction` ověří totéž (token a aktivní členství, role) v krátké transakci a kontroler pustí jen v `CompanyContext::actingFor`, bez transakce; patří na routy, které čekají na síť (dotazy do ARES).

## Testování oddělení uživatelů

`Tests\Support\Companies::memberOfBoth($a, $b)` vytvoří uživatele a členství ve dvou firmách. `Companies::user()` vytváří uživatele v uživatelském kontextu přes doménovou akci; izolaci ověřujte pod aplikační rolí, nikoli vlastníkem databáze. `UserContext::run($id, fn () => …)` nastavuje identitu jen na dobu transakce; do něj lze vnořit `CompanyContext::run` pro vybranou firmu.
