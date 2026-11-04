-- Spouští se jen při prvním startu prázdného svazku (docker-entrypoint-initdb.d) jako
-- superuser `remeslobot`, který je i vlastníkem schématu a pouští migrace.
-- Role a práva jsou v roles.sql, stejně jako v CI; hesla odpovídají .env.example.
CREATE DATABASE remeslobot_test OWNER remeslobot;
-- Vlastní databáze eval sady (`evals:run` jinou odmítne; firmy běhů v ní zůstávají).
CREATE DATABASE remeslobot_evals OWNER remeslobot;

\set owner remeslobot
\set app_password remeslobot_app
\set retention_password remeslobot_retention

\connect remeslobot
\i /docker/postgres/roles.sql
\connect remeslobot_test
\i /docker/postgres/roles.sql
\connect remeslobot_evals
\i /docker/postgres/roles.sql
