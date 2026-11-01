---
status: accepted (ADR 0035), RLS kontext jen pro transakci podle ADR 0038
---

# PostgreSQL 18, jedna databáze se `company_id` a RLS jako druhá pojistka

Všechna data firmy leží v jedné databázi a každá tabulka s daty firmy má `company_id NOT NULL`. První vrstva izolace je aplikační: Eloquent global scope `BelongsToCompany`, který bere firmu z `CompanyContext` nastaveného v middleware (request) nebo v job middleware (fronta), nikdy z těla požadavku. Druhá vrstva je **Row-Level Security**: aplikační DB role nemá `BYPASSRLS`, každá firemní tabulka má politiku `company_id = current_setting('app.company_id', true)::bigint` a kontext se nastavuje `set_config('app.company_id', …, false)` na začátku každého requestu a jobu a v `finally` se resetuje. Bez nastaveného kontextu politika nevrátí nic (fail-closed).

Výjimky mají vlastní roli: migrace (vlastník schématu), systémové joby přes všechny firmy (expirace trialu, upomínky) běží jako `CompanyContext::each()` po firmách, ne jako role s obejitím RLS.

## Considered Options

- MariaDB (starý stack): zamítnuto, nemá RLS, transakční DDL ani `EXCLUDE` constraint pro kolize termínů.
- Databáze nebo schéma na firmu (stancl/tenancy): zamítnuto, tisíce malých firem s pár sty řádky; migrace a zálohy by se násobily.
- Jen aplikační scope: zamítnuto, starý systém měl `tenant_id` v 711 dotazech a přesto zápisy „jen podle id“. Cena RLS je malá a chrání před chybou, kterou testy nemusí odhalit.

## Consequences

- Architektonický test: každý model s `company_id` používá trait a každá tabulka s `company_id` má zapnutou RLS politiku (dotaz do `pg_policies` v testu).
- Test izolace v CI: dvě firmy, každá akce a každý dotaz se pustí jako firma A proti ID z firmy B a musí vrátit 404.
- Bez pgbouncer v transaction módu (session proměnná by unikala). Při FPM a jednom VPS pooler nepotřebujeme.
- Čeština: ICU kolace `cs-x-icu` pro řazení, `unaccent` + `pg_trgm` pro hledání přes immutable wrapper funkci.
