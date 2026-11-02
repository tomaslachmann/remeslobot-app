-- Role a práva v aktuální databázi (ADR 0011, 0038). Jediný zdroj pro lokální Docker
-- (`init.sql`), CI, eval sadu i produkci (README, Role v databázi mimo Docker). Pouští ho
-- superuser, nebo role s CREATEROLE, CREATEDB a BYPASSRLS (spravovaný Postgres), přes psql;
-- jde pustit opakovaně a existující role srovná na atributy níž.
--
--   psql -v ON_ERROR_STOP=1 -v owner=… -v app_password=… -v retention_password=… -f roles.sql
--
-- - `owner`: vlastník schématu, pod kterým běží migrace. Nově vytvořené tabulky
--   zpřístupní aplikaci výchozí práva.
-- - `remeslobot_app`: aplikace (`DB_USERNAME`), bez BYPASSRLS, jinak by RLS nic nechránila.
-- - `remeslobot_retention`: mazání po retenci (`DB_RETENTION_USERNAME`); obchází RLS, ale
--   není superuser ani vlastník a výchozí práva nemá: SELECT a DELETE na konkrétní tabulku
--   jí dává migrace (`CompanyTable::enableLogRls`, jména rolí v `App\Support\Tenancy\Roles`).

\if :{?owner}
\else
    \warn 'roles.sql: chybí proměnná owner (psql -v owner=…)'
    SELECT 1/0 AS chybi_owner;
\endif
\if :{?app_password}
\else
    \warn 'roles.sql: chybí proměnná app_password (psql -v app_password=…)'
    SELECT 1/0 AS chybi_app_password;
\endif
\if :{?retention_password}
\else
    \warn 'roles.sql: chybí proměnná retention_password (psql -v retention_password=…)'
    SELECT 1/0 AS chybi_retention_password;
\endif

SELECT format('CREATE ROLE %I', wanted.name)
FROM unnest(ARRAY['remeslobot_app', 'remeslobot_retention']) AS wanted(name)
WHERE NOT EXISTS (SELECT FROM pg_roles WHERE pg_roles.rolname = wanted.name)
\gexec

-- Atributy i u role, která už existovala: jinak by třeba BYPASSRLS z dřívějška tiše zůstal.
-- SUPERUSER a REPLICATION smí měnit jen superuser, ani NO… je proto nenastavuje; jen je ověří níž.
ALTER ROLE remeslobot_app LOGIN NOCREATEDB NOCREATEROLE NOBYPASSRLS PASSWORD :'app_password';
ALTER ROLE remeslobot_retention LOGIN NOCREATEDB NOCREATEROLE BYPASSRLS PASSWORD :'retention_password';

DO $$
DECLARE
    privileged text;
BEGIN
    SELECT string_agg(rolname, ', ' ORDER BY rolname) INTO privileged
    FROM pg_roles
    WHERE rolname IN ('remeslobot_app', 'remeslobot_retention') AND (rolsuper OR rolreplication);

    IF privileged IS NOT NULL THEN
        RAISE EXCEPTION 'roles.sql: role % jsou SUPERUSER nebo REPLICATION. Odeber jim to jako superuser (ALTER ROLE … NOSUPERUSER NOREPLICATION) a skript pusť znovu.', privileged;
    END IF;
END
$$;

GRANT CONNECT ON DATABASE :"DBNAME" TO remeslobot_app, remeslobot_retention;
GRANT USAGE ON SCHEMA public TO remeslobot_app, remeslobot_retention;

-- Tabulky vytváří vlastník při migracích; výchozí práva je zpřístupní aplikaci.
-- Technické logy si práva nastaví celá samy (`CompanyTable::enableLogRls`).
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO remeslobot_app;
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO remeslobot_app;
