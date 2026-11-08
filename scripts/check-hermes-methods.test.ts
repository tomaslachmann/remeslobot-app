import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { runScript, tempRepo } from './shared/temp-repo.ts';

const script = new URL('./check-hermes-methods.ts', import.meta.url);
const LIST = 'scripts/hermes-missing-methods.json';
const toSorted = { toSorted: { instead: '[...pole].sort(…)', verified: 'sonda v simulátoru' } };

function fixture(t: TestContext) {
  const { root, git, write } = tempRepo(t, 'hermes-methods-');
  const add = (path: string, content: string) => {
    write(path, content);
    git('add', '-f', '--', path);
  };
  const methods = (entries: unknown) => write(LIST, JSON.stringify(entries));
  const run = () => runScript(script, root);
  methods(toSorted);
  return { add, write, methods, run };
}

test('volání metody ze seznamu shodí kontrolu s cestou, řádkem a náhradou, i s otazníkem a v hranatých závorkách', (t) => {
  const { add, run } = fixture(t);
  add('apps/mobile/src/a.ts', 'const sorted = items.toSorted();\n');
  add('apps/mobile/src/room/b.tsx', 'export const B = () => {\n  const x = list?.toSorted((a, b) => a - b);\n  return <View>{x}</View>;\n};\n');
  add('apps/mobile/src/c.ts', "// komentář\nconst y = items['toSorted']();\nconst f = items.toSorted;\n");
  add(
    'apps/mobile/src/d.ts',
    [
      'const { toSorted } = Array.prototype;',
      'const { toSorted: sort } = items;',
      "const { 'toSorted': quoted, ['toSorted']: computed } = items;",
      'const pick = ({ toSorted: own = fallback }) => own;',
      '',
    ].join('\n'),
  );
  add('packages/contracts/src/catalog/e.ts', 'export const sorted = units.toSorted();\n');
  const result = run();
  assert.equal(result.status, 1);
  for (const location of [
    'apps/mobile/src/a.ts:1',
    'apps/mobile/src/room/b.tsx:2',
    'apps/mobile/src/c.ts:2',
    'apps/mobile/src/c.ts:3',
    'apps/mobile/src/d.ts:1',
    'apps/mobile/src/d.ts:2',
    'apps/mobile/src/d.ts:4',
    'packages/contracts/src/catalog/e.ts:1',
  ]) {
    assert.ok(result.stderr.includes(`${location}: toSorted Hermes v aplikaci nemá; použij [...pole].sort(…).`), location);
  }
  assert.equal(result.stderr.match(/apps\/mobile\/src\/d\.ts:3: toSorted/g)?.length, 2);
});

test('komentář, řetězec, šablona, vlastní metoda jiného jména, klíč objektu a rozbalení pole kontrolu neshodí', (t) => {
  const { add, run } = fixture(t);
  add(
    'apps/mobile/src/clean.tsx',
    [
      '// `sort` na kopii: Hermes nemá items.toSorted()',
      '/* items.toSorted() */',
      "const hint = 'items.toSorted()';",
      'const template = `items.toSorted()`;',
      'const sorted = [...items].sort();',
      'const options = { toSorted: true };',
      'const { sorted: toSorted } = items;',
      'const [toSorted] = items;',
      'const text = <Text>items.toSorted()</Text>;',
      '',
    ].join('\n'),
  );
  const result = run();
  assert.equal(result.status, 0, result.stderr);
  assert.match(result.stdout, /Kód, který běží v aplikaci \(apps\/mobile\/src, packages\/contracts\/src\), nepoužívá metody, které Hermes nemá\./);
});

test('testy, příběhy, jejich pomocníci a kód mimo apps/mobile/src a packages/contracts/src se nekontrolují', (t) => {
  const { add, write, run } = fixture(t);
  const call = 'items.toSorted();\n';
  for (const path of [
    'apps/mobile/src/a.test.ts',
    'apps/mobile/src/room/b.test.tsx',
    'apps/mobile/src/ui/c.stories.tsx',
    'apps/mobile/src/ui/theme/stories/Palette.tsx',
    'apps/mobile/src/testSupport/fakeServer.ts',
    'apps/mobile/src/__tests__/d.ts',
    'apps/mobile/metro/storybook.ts',
    'apps/mobile/app.config.ts',
    'apps/gateway/src/main.ts',
    'packages/contracts/src/unit-catalog.test.ts',
    'packages/contracts/src/testSupport/fixtures.ts',
    'packages/contracts/scripts/generate-unit-catalog.ts',
    'packages/other/src/index.ts',
    'scripts/tool.ts',
  ]) {
    add(path, call);
  }
  add('apps/mobile/src/notes.md', call);
  assert.equal(run().status, 0);

  // Nesledovaný nový soubor se kontroluje taky, aby to lokálně chytlo i necommitnutý kód.
  write('apps/mobile/src/fresh.ts', call);
  const result = run();
  assert.equal(result.status, 1);
  assert.match(result.stderr, /apps\/mobile\/src\/fresh\.ts:1: toSorted/);
  assert.equal(result.stderr.match(/Hermes v aplikaci nemá/g)?.length, 1);
});

test('seznam metod se čte z JSON: nová metoda kontrolu rozšíří bez změny skriptu', (t) => {
  const { add, methods, run } = fixture(t);
  add('apps/mobile/src/a.ts', 'const last = items.findLast((x) => x);\nconst sorted = items.toSorted();\n');
  methods({});
  assert.equal(run().status, 0);

  methods({ findLast: { instead: 'smyčku od konce', verified: 'jen pro test' } });
  const result = run();
  assert.equal(result.status, 1);
  assert.match(result.stderr, /apps\/mobile\/src\/a\.ts:1: findLast Hermes v aplikaci nemá; použij smyčku od konce\./);
  assert.doesNotMatch(result.stderr, /toSorted/);
});

test('záznam bez náhrady nebo ověření a nečitelný seznam kontrolu shodí', (t) => {
  const { methods, run } = fixture(t);
  methods({ toSorted: { instead: ' ', verified: 'sonda' }, at: {}, flat: 'text' });
  const result = run();
  assert.equal(result.status, 1);
  assert.match(result.stderr, /Metoda toSorted v scripts\/hermes-missing-methods\.json nemá náhradu \(instead\)\./);
  assert.match(result.stderr, /Metoda at v .* nemá náhradu \(instead\) ani ověření \(verified\)\./);
  assert.match(result.stderr, /Metoda flat v .* nemá náhradu \(instead\) ani ověření \(verified\)\./);

  for (const invalid of [[], null, 'toSorted']) {
    methods(invalid);
    const broken = run();
    assert.equal(broken.status, 1);
    assert.match(broken.stderr, /Nelze načíst seznam metod scripts\/hermes-missing-methods\.json/);
  }
});
