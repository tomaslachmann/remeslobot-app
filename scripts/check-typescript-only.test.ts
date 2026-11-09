import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { runScript, tempRepo } from './shared/temp-repo.ts';

const script = new URL('./check-typescript-only.ts', import.meta.url);
const EXCEPTIONS = 'scripts/typescript-only-exceptions.json';

function fixture(t: TestContext) {
  const { root, git, write } = tempRepo(t, 'typescript-only-');
  // Kontrola čte jen index gitu, proto se soubor po zápisu přidá.
  const add = (path: string, content = 'x\n') => {
    write(path, content);
    git('add', '-f', '--', path);
  };
  const exceptions = (entries: unknown) => add(EXCEPTIONS, JSON.stringify(entries));
  const run = () => runScript(script, root);
  exceptions({});
  return { add, write, exceptions, run };
}

test('čisté repo projde, docs/design/, node_modules a apps/api/vendor/ se nekontrolují', (t) => {
  const { add, run } = fixture(t);
  for (const path of ['apps/mobile/app.tsx', 'apps/gateway/src/main.ts', 'scripts/check.ts', 'apps/api/app/A.php', 'package.json', 'docs/design/bara/support.js', 'docs/design/x/app.jsx', 'apps/mobile/node_modules/a/index.js', 'apps/api/vendor/b/c.mjs']) {
    add(path);
  }
  const result = run();
  assert.equal(result.status, 0);
  assert.match(result.stdout, /Mimo docs\/design\/ je jen TypeScript\./);
});

test('každá přípona JavaScriptu v gitu shodí kontrolu, i velkými písmeny, v cestě s mezerou a ve vlastní složce vendor', (t) => {
  const { add, run } = fixture(t);
  const paths = ['scripts/a.js', 'scripts/b.mjs', 'apps/mobile/babel.config.cjs', 'apps/mobile/moje slozka/c.jsx', 'docs/fable/d.mjs', 'docs/designer/e.js', 'apps/mobile/Upper.JS', 'scripts/f.MJS', 'apps/mobile/src/vendor/lib.js'];
  for (const path of paths) add(path);
  const result = run();
  assert.equal(result.status, 1);
  for (const path of paths) {
    assert.ok(result.stderr.includes(`${path}: JavaScript mimo docs/design/`), path);
  }
});

test('nesledovaný soubor na disku kontrolu neshodí, přidaný do gitu ano', (t) => {
  const { add, write, run } = fixture(t);
  write('scripts/local.mjs', 'x\n');
  assert.equal(run().status, 0);
  add('scripts/local.mjs');
  const result = run();
  assert.equal(result.status, 1);
  assert.match(result.stderr, /scripts\/local\.mjs: JavaScript/);
});

test('klíč končící lomítkem tu adresář nevyjme', (t) => {
  const { add, exceptions, run } = fixture(t);
  add('apps/mobile/config.js');
  exceptions({ 'apps/mobile/': 'https://example.com/docs' });
  const result = run();
  assert.equal(result.status, 1);
  assert.match(result.stderr, /apps\/mobile\/config\.js: JavaScript/);
  assert.match(result.stderr, /Výjimka apps\/mobile\/ už neplatí/);
});

test('výjimka potřebuje důvod s odkazem na dokumentaci a musí být použitá', (t) => {
  const { add, exceptions, run } = fixture(t);
  add('apps/mobile/metro.config.js');
  exceptions({ 'apps/mobile/metro.config.js': 'Metro neumí TypeScript, https://example.com/docs' });
  assert.equal(run().status, 0);

  exceptions({ 'apps/mobile/metro.config.js': 'Metro neumí TypeScript' });
  const withoutLink = run();
  assert.equal(withoutLink.status, 1);
  assert.match(withoutLink.stderr, /Výjimka apps\/mobile\/metro\.config\.js nemá odkaz na dokumentaci\./);
  assert.doesNotMatch(withoutLink.stderr, /metro\.config\.js: JavaScript/);

  for (const reason of [' ', 42]) {
    exceptions({ 'apps/mobile/metro.config.js': reason });
    assert.match(run().stderr, /Výjimka apps\/mobile\/metro\.config\.js nemá důvod\./);
  }

  add('apps/mobile/app.ts');
  add('docs/design/bara/support.js');
  for (const path of ['apps/mobile/missing.js', 'apps/mobile/app.ts', 'docs/design/bara/support.js']) {
    exceptions({ 'apps/mobile/metro.config.js': 'https://example.com/docs', [path]: 'https://example.com/docs' });
    const result = run();
    assert.equal(result.status, 1);
    assert.match(result.stderr, /už neplatí/);
  }

  add(EXCEPTIONS, '[]');
  const invalid = run();
  assert.equal(invalid.status, 1);
  assert.match(invalid.stderr, /Nelze načíst výjimky/);
});
