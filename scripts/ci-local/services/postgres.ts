import type { ServiceMapping } from './service-mapping.ts';

// Postgres z ci.yml je služba `postgres` z docker-compose.yml: stejný image a přihlášení.
// Databázi z POSTGRES_DB (remeslobot_test) tam zakládá docker/postgres/init.sql.
export const postgres: ServiceMapping = {
  name: 'postgres',
  runnerService: 'ci-runner-postgres',
  verify(service, compose) {
    const local = compose.postgres;
    const differences = [
      local?.image === service.image ? undefined : `image ${service.image} ≠ ${local?.image}`,
      ...['POSTGRES_USER', 'POSTGRES_PASSWORD'].map((key) => (local?.environment?.[key] === service.env[key] ? undefined : `${key} se liší`)),
    ].filter((difference) => difference !== undefined);
    if (differences.length) throw new Error(`služba postgres v ci.yml neodpovídá službě postgres v docker-compose.yml: ${differences.join(', ')}`);
  },
};
