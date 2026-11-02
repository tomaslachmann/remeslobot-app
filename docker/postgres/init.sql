-- Spouští se jen při prvním startu prázdného svazku (docker-entrypoint-initdb.d) jako
-- superuser `remeslobot`, který je i vlastníkem schématu a pouští migrace.
-- Role a práva jsou v roles.sql, stejně jako v CI.
CREATE DATABASE remeslobot_test OWNER remeslobot;

\connect remeslobot
\i /docker/postgres/roles.sql
\connect remeslobot_test
\i /docker/postgres/roles.sql
