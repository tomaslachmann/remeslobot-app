# Remeslobot

Monorepo relaunchu. Vize: `docs/vize/vize-v4.md`, spec MVP: issue #1, architektura: `docs/adr/` a `docs/architektura/`.

| Část | Co to je |
|---|---|
| `apps/api` | Laravel 13 na PHP 8.5, PostgreSQL 18 (ADR 0035) |
| `apps/mobile` | Expo (React Native) pro iOS a Android |
| `apps/gateway` | Node gateway pro WebSockety a streamovaný přepis (ADR 0034) |
| `packages/contracts` | TS klient generovaný z OpenAPI |
| `packages/krystalizace` | parser, stabilizátor slotů a výměra (ADR 0037) |

## Potřebuješ

Docker Desktop, Node 24 a pnpm 11. PHP lokálně instalovat nemusíš, API běží v kontejneru.

## Spuštění

```bash
pnpm install
pnpm dev
```

`pnpm dev` při prvním spuštění vytvoří `apps/api/.env` s klíčem, spustí Postgres a API na `http://localhost:8000/api`, provede migrace a otevře mobil v iOS simulátoru.

## Testy

```bash
pnpm test:api
pnpm typecheck
pnpm test
```

`pnpm test:api` pustí Pint, Larastan a Pest proti Postgresu v Dockeru. Stejné kroky běží v CI. Model je v testech fake, síť se nevolá.

Eval sada (`apps/api/evals/cases`) volá skutečný model, proto běží jen ručně nebo v noci (`.github/workflows/evals.yml`):

```bash
docker compose run --rm api php artisan evals:run [--model=…] [--case=…]
```

Potřebuje `AI_DRIVER=bedrock` a `AWS_BEARER_TOKEN_BEDROCK` v `apps/api/.env` (lokálně je výchozí `fake`, který nikam nevolá); report se uloží do `apps/api/storage/app/evals`.

## Databáze a oddělení firem

- Aplikace se připojuje jako `remeslobot_app`, role bez `BYPASSRLS`. Vlastník schématu musí být superuser nebo mít `BYPASSRLS` (kvůli `FORCE ROW LEVEL SECURITY`), jinak by datové migrace neviděly žádné řádky. Migrace běží jako vlastník schématu `remeslobot` přes připojení `pgsql_owner` (`php artisan migrate --database=pgsql_owner`). Kdyby aplikace běžela pod superuserem, RLS by nechránila nic.
- Do prvního nasazení se existující migrace ještě upravují (po změně `docker compose down -v`). Od prvního nasazení jsou migrace jen dopředné.
- Role a práva jsou v `docker/postgres/roles.sql`, jediném zdroji pro lokální Docker (`init.sql` ho pustí při prvním startu prázdného svazku pro `remeslobot` i `remeslobot_test`), CI i eval sadu. Starší lokální svazek smaž: `docker compose down -v`. Starý `apps/api/.env` z doby před oddělením rolí smaž taky (nebo přepiš `DB_USERNAME`/`DB_PASSWORD` na `remeslobot_app` a doplň `DB_OWNER_*` a `DB_RETENTION_*` podle `.env.example`), jinak aplikace poběží jako superuser a RLS nebude chránit nic.
- Testy před smazáním dat ověří, že aplikace i vlastník míří na stejnou databázi s příponou `_test`. Testy v `tests/Feature` běží v transakci, která se na konci vrátí. Vlastnosti, které se projeví až po commitu (kontext jen pro transakci, joby po sobě na jednom spojení), ověřují testy v `tests/Integration` bez obalující transakce.
- Firemní tabulka v migraci: `CompanyTable::scope($table)` přidá `company_id` a unikát pro složené cizí klíče, `CompanyTable::foreign($table, 'job_id', 'jobs')` udělá cizí klíč v rámci firmy (tabulka zakázek `jobs`; fronta Laravelu je proto v `queue_jobs`) a `CompanyTable::enableRls('appointments')` zapne RLS. Test hlídá, že žádná tabulka s `company_id` RLS nemá vypnutou.
- Za kterou firmu kód pracuje, říká `CompanyContext` ve dvou úrovních:
  - `CompanyContext::run($companyId, fn () => …)` otevře transakci a nastaví v ní `app.company_id` pro RLS. Platí jen pro tu transakci a jen na spojení, na kterém běží (výchozí je hlavní; jiné jde předat třetím parametrem). Firemní data se čtou a zapisují jen tady.
  - `CompanyContext::scope($companyId, fn () => …)` řekne firmu jen v PHP a transakci neotevře. Patří tam, kde se čeká na něco mimo databázi, typicky volání modelu v tahu parťáka: spojení jinak visí desítky sekund `idle in transaction` a akce v tahu by byly savepointy jedné dlouhé transakce.
  - `CompanyContext::current()` a `require()` vrací firmu z obou úrovní, nezávisle na spojení.
- Technický log mimo `Actions::run` (zatím jen záznamy volání modelu `model_calls`) zapisuje aplikace vlastním spojením `pgsql_log` v krátké transakci a čte hlavním spojením v `CompanyContext::run`. Migrace mu zapne RLS a nastaví práva přes `CompanyTable::enableLogRls('model_calls')`: aplikace jen čte, log čte a zapisuje, retence čte a maže, nezávisle na výchozích právech schématu. Firmu bere ze scope; bez firmy smí být jen eval. Záznam drží nejvýš 30 dní a maže se s firmou. Názvy spojení jsou v `App\Support\Tenancy\Connections`.
- Mazání po retenci běží jako `remeslobot_retention` přes připojení `pgsql_retention` (`DB_RETENTION_*`, bez výchozí role: chybějící `DB_RETENTION_USERNAME` shodí až použití spojení). Role má `BYPASSRLS`, ale není superuser ani vlastník schématu a smí jen to, co jí migrace výslovně povolí (u `model_calls` SELECT a DELETE).
- **Zapisovat do firemních tabulek jde jen přes `Actions::run(Actor, Action)`.** RLS povolí zápis i mazání jen s transakčním příznakem, který nastavuje jen `Actions`; jinak databáze zápis odmítne. Chrání to před omylem, ne před úmyslným obejitím: příznak jde v SQL nastavit i ručně, proto ho test hledá v kódu. Akce je třída implementující `App\Domain\Actions\Action`.
- Testy izolace používají `Tests\Support\Firmy::dve()`, které vrátí dvě firmy. Každá nová tabulka a akce má test, že firma A neuvidí ani nezmění data firmy B.

## Kontrakt API

Mobil a gateway volají API jen přes klienta z `packages/contracts`, generovaného z OpenAPI. Po změně API spusť `pnpm contracts` a výsledek commitni; CI selže, když kontrakt neodpovídá API.

`pnpm contracts` vyexportuje OpenAPI proti čerstvě zmigrované testovací databázi `remeslobot_test` (stejně jako CI), selže na typu `mixed` (prázdné schéma `{}`) a přegeneruje klienta. Testy API ověřují skutečné odpovědi proti kontraktu (`Tests\Support\Kontrakt`); pole, které kontrakt nezná, test shodí.
