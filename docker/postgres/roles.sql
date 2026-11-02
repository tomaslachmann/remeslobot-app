-- Role a práva v aktuální databázi (ADR 0011, 0035, 0038). Jediný zdroj pro lokální Docker
-- (`init.sql`), CI i eval sadu; spouští ho vlastník schématu `remeslobot` přes psql
-- a jde pustit opakovaně.
-- - `remeslobot_app`: aplikace, bez BYPASSRLS, jinak by RLS nic nechránila.
-- - `remeslobot_retention`: mazání po retenci; obchází RLS, ale není superuser ani vlastník
--   a výchozí práva nemá: SELECT a DELETE na konkrétní tabulku jí dává migrace
--   (`CompanyTable::enableLogRls`).
DO $$
BEGIN
    IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'remeslobot_app') THEN
        CREATE ROLE remeslobot_app LOGIN PASSWORD 'remeslobot_app' NOSUPERUSER NOBYPASSRLS;
    END IF;
    IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'remeslobot_retention') THEN
        CREATE ROLE remeslobot_retention LOGIN PASSWORD 'remeslobot_retention' NOSUPERUSER BYPASSRLS;
    END IF;
END
$$;

GRANT CONNECT ON DATABASE :"DBNAME" TO remeslobot_app, remeslobot_retention;
GRANT USAGE ON SCHEMA public TO remeslobot_app, remeslobot_retention;

-- Tabulky vytváří vlastník při migracích; výchozí práva je zpřístupní aplikaci.
-- Technické logy si práva nastaví celá samy (`CompanyTable::enableLogRls`).
ALTER DEFAULT PRIVILEGES FOR ROLE remeslobot IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO remeslobot_app;
ALTER DEFAULT PRIVILEGES FOR ROLE remeslobot IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO remeslobot_app;
