-- Spouští se jen při prvním startu prázdného svazku (docker-entrypoint-initdb.d).
-- Vlastník schématu `remeslobot` pouští migrace; aplikace běží jako `remeslobot_app`
-- bez BYPASSRLS, jinak by RLS nic nechránila (ADR 0011, 0038).
-- Mazání po retenci běží jako `remeslobot_retention`: obchází RLS, ale není superuser
-- ani vlastník a práva na jednotlivé tabulky mu dávají migrace (ADR 0035).
CREATE DATABASE remeslobot_test OWNER remeslobot;
CREATE ROLE remeslobot_app LOGIN PASSWORD 'remeslobot_app' NOSUPERUSER NOBYPASSRLS;
CREATE ROLE remeslobot_retention LOGIN PASSWORD 'remeslobot_retention' NOSUPERUSER BYPASSRLS;
GRANT CONNECT ON DATABASE remeslobot, remeslobot_test TO remeslobot_app, remeslobot_retention;

\connect remeslobot
\i /docker/postgres/grants.sql
\connect remeslobot_test
\i /docker/postgres/grants.sql
