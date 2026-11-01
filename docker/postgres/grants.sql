-- Práva aplikační role v aktuální databázi. Tabulky vytváří vlastník `remeslobot`
-- při migracích, výchozí práva je automaticky zpřístupní aplikaci.
GRANT USAGE ON SCHEMA public TO remeslobot_app;
ALTER DEFAULT PRIVILEGES FOR ROLE remeslobot IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO remeslobot_app;
ALTER DEFAULT PRIVILEGES FOR ROLE remeslobot IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO remeslobot_app;
-- Retenční role nemá výchozí práva: SELECT a DELETE na konkrétní tabulku jí dává
-- migrace (`CompanyTable::enableLogRls`).
GRANT USAGE ON SCHEMA public TO remeslobot_retention;
