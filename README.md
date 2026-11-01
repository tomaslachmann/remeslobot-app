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

Potřebuje `AWS_BEARER_TOKEN_BEDROCK` v `apps/api/.env`; report se uloží do `apps/api/storage/app/evals`.

## Kontrakt API

Mobil a gateway volají API jen přes klienta z `packages/contracts`, generovaného z OpenAPI. Po změně API spusť `pnpm contracts` a výsledek commitni; CI selže, když kontrakt neodpovídá API.

`pnpm contracts` vyexportuje OpenAPI proti čerstvě zmigrované testovací databázi `remeslobot_test` (stejně jako CI), selže na typu `mixed` (prázdné schéma `{}`) a přegeneruje klienta. Testy API ověřují skutečné odpovědi proti kontraktu (`Tests\Support\Kontrakt`); pole, které kontrakt nezná, test shodí.
