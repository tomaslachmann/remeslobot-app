import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { test } from 'node:test';
import { runScript, tempRepo } from './shared/temp-repo.ts';

const script = new URL('./dev-env.ts', import.meta.url);

function fixture(t: Parameters<typeof tempRepo>[0]) {
  const { root, write } = tempRepo(t, 'dev-env-');
  write('.env.example', '# tajemství relé\nGATEWAY_RELAY_SECRET=\n');
  write('apps/api/.env.example', 'APP_KEY=\nGATEWAY_URL=\n');
  const read = (path: string) => readFileSync(join(root, path), 'utf8');
  return { root, write, read, run: () => runScript(script, root) };
}

test('založí oba .env a tajemství relé vygeneruje; podruhé ho nezmění', (t) => {
  const { read, run } = fixture(t);

  assert.equal(run().status, 0);
  const secret = /^GATEWAY_RELAY_SECRET=([0-9a-f]{64})$/m.exec(read('.env'))?.[1];
  assert.ok(secret, read('.env'));
  assert.equal(read('apps/api/.env'), 'APP_KEY=\nGATEWAY_URL=\n');

  assert.equal(run().status, 0);
  assert.match(read('.env'), new RegExp(`^GATEWAY_RELAY_SECRET=${secret}$`, 'm'));
});

test('vlastní hodnotu v .env nepřepíše', (t) => {
  const { read, run, write } = fixture(t);
  write('.env', 'GATEWAY_RELAY_SECRET=moje\n');

  assert.equal(run().status, 0);
  assert.equal(read('.env'), 'GATEWAY_RELAY_SECRET=moje\n');
});
