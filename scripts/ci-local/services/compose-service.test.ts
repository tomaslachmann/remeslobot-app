import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { loadWorkflow } from '../workflow.ts';
import { serviceCompose } from './compose-service.ts';

const ciYml = fileURLToPath(new URL('../../../.github/workflows/ci.yml', import.meta.url));

test('postgres jobu api je přesně služba z ci.yml: image, env a healthcheck, bez volume a init skriptů', () => {
  const api = loadWorkflow(ciYml, { baseSha: '' }).find((job) => job.name === 'api')!;
  const { runner, file } = serviceCompose(api, '/tools/docker/ci-local/compose.yml');
  assert.equal(runner, 'ci-runner-service');
  assert.deepEqual(file, {
    services: {
      'ci-service': {
        image: 'postgres:18',
        environment: { POSTGRES_USER: 'remeslobot', POSTGRES_PASSWORD: 'remeslobot', POSTGRES_DB: 'remeslobot_test' },
        profiles: ['ci-local'],
        healthcheck: { test: ['CMD-SHELL', 'pg_isready -U remeslobot'], interval: '2s', retries: 30 },
      },
      'ci-runner-service': {
        extends: { file: '/tools/docker/ci-local/compose.yml', service: 'ci-runner' },
        profiles: ['ci-local'],
        network_mode: 'service:ci-service',
        depends_on: { 'ci-service': { condition: 'service_healthy' } },
      },
    },
  });
});

test('job bez služby běží v runneru bez dalšího souboru Compose', () => {
  const js = loadWorkflow(ciYml, { baseSha: '' }).find((job) => job.name === 'js')!;
  assert.deepEqual(serviceCompose(js, '/x'), { runner: 'ci-runner' });
});
