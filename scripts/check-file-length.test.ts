import { readFileSync } from 'node:fs';
import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { runScript, tempRepo } from './shared/temp-repo.ts';

const script = new URL('./check-file-length.ts', import.meta.url);
const repoExceptions = readFileSync(new URL('./file-length-exceptions.json', import.meta.url), 'utf8');

function fixture(t: TestContext) {
  const { root, git, write } = tempRepo(t, 'file-length-');
  const run = () => runScript(script, root);
  write('scripts/file-length-exceptions.json', '{}');
  return { git, write, run };
}

test('hranice řádků a cesty s mezerami', (t) => {
  const { write, run } = fixture(t);
  write('apps/api/app/Boundary.php', 'line\n'.repeat(600));
  write('apps/api/tests/Boundary.php', 'line\n'.repeat(1000));
  assert.equal(run().status, 0);
  write('apps/api/app/Boundary.php', 'line\n'.repeat(600) + 'line');
  write('apps/api/tests/Boundary.php', 'line\n'.repeat(1001));
  write('packages/contracts/src/moje slozka/big file.tsx', 'line\n'.repeat(601));
  const result = run();
  assert.equal(result.status, 1);
  assert.match(result.stderr, /Boundary\.php: 601 řádků/);
  assert.match(result.stderr, /Boundary\.php: 1001 řádků/);
  assert.match(result.stderr, /moje slozka\/big file\.tsx: 601 řádků/);
});

test('kontroly ve scripts/ a nástroje v docs/fable/ mají stejné limity', (t) => {
  const { write, run } = fixture(t);
  write('scripts/check-boundary.ts', 'line\n'.repeat(600));
  write('scripts/check-boundary.test.ts', 'line\n'.repeat(1000));
  write('docs/fable/tool.ts', 'line\n'.repeat(600));
  write('docs/fable/tool.test.ts', 'line\n'.repeat(1000));
  write('docs/fable/sub/nested.ts', 'line\n'.repeat(600));
  write('docs/fable/notes.md', 'line\n'.repeat(700));
  assert.equal(run().status, 0);
  write('scripts/shared/helper.ts', 'line\n'.repeat(601));
  write('scripts/check-boundary.test.ts', 'line\n'.repeat(1001));
  write('docs/fable/tool.ts', 'line\n'.repeat(601));
  write('docs/fable/tool.test.ts', 'line\n'.repeat(1001));
  write('docs/fable/sub/nested.ts', 'line\n'.repeat(601));
  const result = run();
  assert.equal(result.status, 1);
  assert.match(result.stderr, /scripts\/shared\/helper\.ts: 601 řádků \(limit 600\)/);
  assert.match(result.stderr, /scripts\/check-boundary\.test\.ts: 1001 řádků \(limit 1000\)/);
  assert.match(result.stderr, /docs\/fable\/tool\.ts: 601 řádků \(limit 600\)/);
  assert.match(result.stderr, /docs\/fable\/tool\.test\.ts: 1001 řádků \(limit 1000\)/);
  assert.match(result.stderr, /docs\/fable\/sub\/nested\.ts: 601 řádků \(limit 600\)/);
  assert.doesNotMatch(result.stderr, /notes\.md/);
});

test('testy PHP a TS se rozpoznávají bez výjimky pro produkční soubory', (t) => {
  const { write, run } = fixture(t);
  for (const path of ['apps/api/tests/Example.php', 'packages/billing/tests/Unit/BillingTest.php', 'apps/mobile/demo.test.ts', 'packages/x/demo.spec.tsx', 'apps/mobile/__tests__/demo.ts']) {
    write(path, 'line\n'.repeat(1000));
  }
  write('apps/api/app/Domain/Test/Runner.php', 'line\n'.repeat(900));
  write('apps/api/app/Domain/LatestTest.php', 'line\n'.repeat(900));
  write('apps/api/app/Domain/tests/Fixture.php', 'line\n'.repeat(900));
  const result = run();
  assert.equal(result.status, 1);
  assert.match(result.stderr, /Test\/Runner\.php: 900/);
  assert.match(result.stderr, /LatestTest\.php: 900/);
  assert.match(result.stderr, /Domain\/tests\/Fixture\.php: 900/);
  assert.doesNotMatch(result.stderr, /Example\.php|BillingTest\.php|demo/);
});

test('kontroluje se celé repo, ne jen vyjmenované složky, v indexu i mimo něj', (t) => {
  const { git, write, run } = fixture(t);
  const paths = ['docs/vize/tool.ts', 'docker/x.php', '.github/scripts/ci.ts', '.scratch/pokus.tsx', 'tool.mts', 'docs/vize/tool.test.ts'];
  for (const path of paths) write(path, 'line\n'.repeat(path.includes('.test.') ? 1000 : 600));
  // Polovina v indexu gitu (jako v CI po checkoutu), polovina nesledovaná (lokální nový soubor).
  git('add', '--', 'docs/vize/tool.ts', 'docker/x.php', 'docs/vize/tool.test.ts');
  assert.equal(run().status, 0);
  for (const path of paths) write(path, 'line\n'.repeat(path.includes('.test.') ? 1001 : 601));
  const result = run();
  assert.equal(result.status, 1);
  for (const path of paths) assert.ok(result.stderr.includes(`${path}: `), path);
  assert.match(result.stderr, /docs\/vize\/tool\.test\.ts: 1001 řádků \(limit 1000\)/);
});

test('šablona Typstu má limit 600 řádků i ve složce tests/', (t) => {
  const { write, run } = fixture(t);
  write('apps/api/resources/typst/document.typ', 'line\n'.repeat(600));
  write('apps/api/tests/Fixtures/Typst/sample/main.typ', 'line\n'.repeat(600));
  assert.equal(run().status, 0);
  write('apps/api/resources/typst/document.typ', 'line\n'.repeat(601));
  write('apps/api/tests/Fixtures/Typst/sample/main.typ', 'line\n'.repeat(601));
  const result = run();
  assert.equal(result.status, 1);
  assert.match(result.stderr, /resources\/typst\/document\.typ: 601 řádků \(limit 600\)/);
  assert.match(result.stderr, /Fixtures\/Typst\/sample\/main\.typ: 601 řádků \(limit 600\)/);
});

test('přípony se poznají bez ohledu na velikost písmen', (t) => {
  const { git, write, run } = fixture(t);
  write('apps/mobile/Tool.TS', 'line\n'.repeat(600));
  write('docker/Big.PHP', 'line\n'.repeat(600));
  write('apps/mobile/Tool.Test.TSX', 'line\n'.repeat(1000));
  git('add', '--', 'apps/mobile/Tool.TS');
  assert.equal(run().status, 0);
  write('apps/mobile/Tool.TS', 'line\n'.repeat(601));
  write('docker/Big.PHP', 'line\n'.repeat(601));
  write('apps/mobile/Tool.Test.TSX', 'line\n'.repeat(1001));
  const result = run();
  assert.equal(result.status, 1);
  assert.match(result.stderr, /apps\/mobile\/Tool\.TS: 601 řádků \(limit 600\)/);
  assert.match(result.stderr, /docker\/Big\.PHP: 601 řádků \(limit 600\)/);
  assert.match(result.stderr, /apps\/mobile\/Tool\.Test\.TSX: 1001 řádků \(limit 1000\)/);
});

test('docs/design/, node_modules a apps/api/vendor/ se nekontrolují ani v gitu, jiné složky design a vendor ano', (t) => {
  const { git, write, run } = fixture(t);
  for (const path of ['docs/design/bara/app.tsx', 'apps/mobile/node_modules/a/large.ts', 'apps/api/vendor/b/Large.php']) {
    write(path, 'line\n'.repeat(700));
    git('add', '-f', '--', path);
  }
  assert.equal(run().status, 0);
  write('docs/designer/app.tsx', 'line\n'.repeat(601));
  write('apps/mobile/src/vendor/lib.ts', 'line\n'.repeat(601));
  const result = run();
  assert.equal(result.status, 1);
  assert.match(result.stderr, /docs\/designer\/app\.tsx: 601 řádků/);
  assert.match(result.stderr, /src\/vendor\/lib\.ts: 601 řádků/);
  assert.doesNotMatch(result.stderr, /docs\/design\/|node_modules|apps\/api\/vendor/);
});

test('výjimky z file-length-exceptions.json a ignorované soubory se nekontrolují, nové soubory ano', (t) => {
  const { write, run } = fixture(t);
  write('scripts/file-length-exceptions.json', repoExceptions);
  write('.gitignore', 'apps/api/storage/\napps/api/bootstrap/cache/\n**/node_modules/\n');
  // Dlouhé soubory podle klíčů skutečného seznamu: přesná výjimka nesmí padat jako nepoužitá.
  for (const key of Object.keys(JSON.parse(repoExceptions) as Record<string, string>)) {
    write(key.endsWith('/') ? `${key}large.php` : key, 'line\n'.repeat(700));
  }
  for (const path of ['apps/mobile/node_modules/a/large.ts', 'apps/api/storage/framework/views/cache.php', 'apps/api/bootstrap/cache/services.php', 'apps/api/data.json']) {
    write(path, 'line\n'.repeat(700));
  }
  assert.equal(run().status, 0);
  write('apps/api/app/New.php', 'line\n'.repeat(601));
  assert.match(run().stderr, /New\.php: 601/);
});

test('výjimka pro migrace platí jen pro migrace Laravelu', (t) => {
  const { write, run } = fixture(t);
  write('scripts/file-length-exceptions.json', JSON.stringify({ 'apps/api/database/migrations/': 'Důvod' }));
  write('apps/api/database/migrations/large.php', 'line\n'.repeat(700));
  assert.equal(run().status, 0);
  write('scripts/migrations/large.ts', 'line\n'.repeat(601));
  write('apps/api/app/Domain/Migrations/migrations/Large.php', 'line\n'.repeat(601));
  const result = run();
  assert.equal(result.status, 1);
  assert.match(result.stderr, /scripts\/migrations\/large\.ts: 601 řádků/);
  assert.match(result.stderr, /Migrations\/migrations\/Large\.php: 601 řádků/);
  assert.doesNotMatch(result.stderr, /database\/migrations/);
});

test('bez výjimky v seznamu spadnou i migrace, konfigurace a generované schéma', (t) => {
  const { write, run } = fixture(t);
  const paths = ['apps/api/database/migrations/large.php', 'apps/api/config/large.php', 'packages/contracts/src/schema.ts'];
  for (const path of paths) write(path, 'line\n'.repeat(601));
  const result = run();
  assert.equal(result.status, 1);
  for (const path of paths) assert.ok(result.stderr.includes(`${path}: 601 řádků`), path);
});

test('vzor adresáře kryje soubory pod ním a nikam jinam', (t) => {
  const { write, run } = fixture(t);
  write('scripts/file-length-exceptions.json', JSON.stringify({ 'apps/api/generated/': 'Důvod' }));
  write('apps/api/generated/Large.php', 'line\n'.repeat(700));
  write('apps/api/generated/sub/Nested.php', 'line\n'.repeat(700));
  assert.equal(run().status, 0);
  write('apps/api/generated-other/Large.php', 'line\n'.repeat(601));
  write('packages/apps/api/generated/Large.php', 'line\n'.repeat(601));
  const result = run();
  assert.equal(result.status, 1);
  assert.match(result.stderr, /apps\/api\/generated-other\/Large\.php: 601 řádků/);
  assert.match(result.stderr, /packages\/apps\/api\/generated\/Large\.php: 601 řádků/);
  assert.doesNotMatch(result.stderr, /^apps\/api\/generated\//m);
});

test('adresářová výjimka není nepoužitá, když pod ní nic limit nepřekračuje', (t) => {
  const { write, run } = fixture(t);
  write('scripts/file-length-exceptions.json', JSON.stringify({ 'apps/api/generated/': 'Důvod', 'apps/api/empty/': 'Důvod' }));
  write('apps/api/generated/Short.php', 'line\n'.repeat(20));
  assert.equal(run().status, 0);
});

test('adresářová výjimka bez důvodu je chyba a soubory pod ní se znovu nehlásí', (t) => {
  const { write, run } = fixture(t);
  write('scripts/file-length-exceptions.json', JSON.stringify({ 'apps/api/generated/': '' }));
  write('apps/api/generated/Large.php', 'line\n'.repeat(601));
  const result = run();
  assert.equal(result.status, 1);
  assert.match(result.stderr, /Výjimka apps\/api\/generated\/ nemá důvod/);
  assert.doesNotMatch(result.stderr, /601 řádků/);
});

test('nově dlouhý soubor mimo výjimky spadne, i když jiné výjimky platí', (t) => {
  const { write, run } = fixture(t);
  write('scripts/file-length-exceptions.json', JSON.stringify({ 'apps/api/generated/': 'Důvod', 'apps/api/app/Known.php': 'Důvod' }));
  write('apps/api/app/Known.php', 'line\n'.repeat(601));
  assert.equal(run().status, 0);
  write('apps/api/app/New.php', 'line\n'.repeat(601));
  const result = run();
  assert.equal(result.status, 1);
  assert.match(result.stderr, /apps\/api\/app\/New\.php: 601 řádků/);
  assert.doesNotMatch(result.stderr, /Known\.php/);
});

test('výjimka vyžaduje důvod a musí být skutečně použitá', (t) => {
  const { write, run } = fixture(t);
  write('apps/api/app/Long.php', 'line\n'.repeat(601));
  write('apps/api/app/Short.php', 'line\n'.repeat(20));
  write('scripts/file-length-exceptions.json', JSON.stringify({ 'apps/api/app/Long.php': ' ' }));
  const invalid = run();
  assert.equal(invalid.status, 1);
  assert.match(invalid.stderr, /nemá důvod/);
  assert.doesNotMatch(invalid.stderr, /601 řádků/);
  write('scripts/file-length-exceptions.json', JSON.stringify({ 'apps/api/app/Long.php': 'Důvod' }));
  assert.equal(run().status, 0);
  for (const path of ['apps/api/app/Missing.php', 'apps/api/app/Short.php', 'packages/contracts/src/schema.ts', './apps/api/app/Long.php']) {
    write('scripts/file-length-exceptions.json', JSON.stringify({ 'apps/api/app/Long.php': 'Důvod', [path]: 'Důvod' }));
    const result = run();
    assert.equal(result.status, 1);
    assert.match(result.stderr, /už neplatí/);
  }
  write('scripts/file-length-exceptions.json', '[]');
  assert.match(run().stderr, /Nelze načíst výjimky/);
});

test('nad signálem jen upozorní a PR neshodí', (t) => {
  const { write, run } = fixture(t);
  write('apps/api/app/Long.php', 'line\n'.repeat(301));
  write('apps/api/tests/LongTest.php', 'line\n'.repeat(501));
  write('apps/api/app/Short.php', 'line\n'.repeat(300));
  const result = run();
  assert.equal(result.status, 0);
  assert.match(result.stdout, /apps\/api\/app\/Long\.php: 301 řádků/);
  assert.match(result.stdout, /apps\/api\/tests\/LongTest\.php: 501 řádků/);
  assert.doesNotMatch(result.stdout, /Short\.php/);
});
