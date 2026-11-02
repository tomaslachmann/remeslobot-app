import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const script = fileURLToPath(new URL('./check-file-length.mjs', import.meta.url));

test('limity, výjimky a vyjmuté soubory', (t) => {
  const root = mkdtempSync(join(tmpdir(), 'file-length-'));
  t.after(() => rmSync(root, { recursive: true, force: true }));
  const write = (path, content) => {
    const file = join(root, path);
    mkdirSync(dirname(file), { recursive: true });
    writeFileSync(file, content);
  };
  const run = () => spawnSync(process.execPath, [script, root], { encoding: 'utf8' });
  mkdirSync(join(root, 'apps'), { recursive: true });
  mkdirSync(join(root, 'packages'), { recursive: true });
  write('scripts/file-length-exceptions.json', '{}');
  write('apps/api/app/Boundary.php', 'line\n'.repeat(300));
  write('apps/api/tests/Boundary.php', 'line\n'.repeat(500));
  write('apps/mobile/src/demo.spec.ts', 'line\n'.repeat(500));
  write('apps/api/database/migrations/large.php', 'line\n'.repeat(700));
  write('apps/api/config/large.php', 'line\n'.repeat(700));
  write('packages/contracts/src/schema.ts', 'line\n'.repeat(700));
  write('apps/mobile/node_modules/module/large.ts', 'line\n'.repeat(700));
  write('apps/api/data.json', 'line\n'.repeat(700));
  assert.equal(run().status, 0);
  write('apps/api/app/Boundary.php', 'line\n'.repeat(300) + 'line');
  write('apps/api/tests/Boundary.php', 'line\n'.repeat(501));
  write('packages/contracts/src/extra.ts', 'line\n'.repeat(301));
  const failed = run();
  assert.equal(failed.status, 1);
  assert.match(failed.stderr, /Boundary\.php: 301 řádků/);
  assert.match(failed.stderr, /Boundary\.php: 501 řádků/);
  assert.match(failed.stderr, /extra\.ts: 301 řádků/);
  write('scripts/file-length-exceptions.json', JSON.stringify({ 'apps/api/app/Boundary.php': ' ' }));
  assert.match(run().stderr, /nemá důvod/);
  write('scripts/file-length-exceptions.json', JSON.stringify({
    'apps/api/app/Boundary.php': 'Důvod', 'apps/api/tests/Boundary.php': 'Důvod', 'packages/contracts/src/extra.ts': 'Důvod',
  }));
  assert.equal(run().status, 0);
});
