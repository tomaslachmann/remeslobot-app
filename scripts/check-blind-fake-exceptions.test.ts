import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { runScript, tempRepo } from './shared/temp-repo.ts';

const script = new URL('./check-blind-fake-exceptions.ts', import.meta.url);
const LIST = 'apps/api/tests/blind-fake-exceptions.json';

function fixture(t: TestContext) {
  const { root, git, write } = tempRepo(t, 'blind-fake-');
  git('config', 'user.email', 'test@example.com');
  git('config', 'user.name', 'Test');
  const list = (entries: Record<string, string>) => write(LIST, JSON.stringify(entries, null, 4) + '\n');
  const test = (name: string) => write(`apps/api/${name}`, '<?php\n');
  const commit = () => {
    git('add', '-A');
    git('commit', '-q', '--allow-empty', '-m', 'x');
    return git('rev-parse', 'HEAD');
  };
  const run = (base: string) => runScript(script, base, root);
  return { list, test, commit, run };
}

test('seznam se smí zkrátit i nechat beze změny', (t) => {
  const { list, test, commit, run } = fixture(t);
  test('tests/A.php');
  test('tests/B.php');
  list({ 'tests/A.php': 'TODO(#1664) účtenky', 'tests/B.php': 'TODO(#1665) peníze' });
  const base = commit();
  assert.equal(run(base).status, 0);
  list({ 'tests/A.php': 'TODO(#1664) účtenky' });
  assert.equal(run(base).status, 0);
});

test('nová položka na seznamu neprojde', (t) => {
  const { list, test, commit, run } = fixture(t);
  test('tests/A.php');
  test('tests/B.php');
  list({ 'tests/A.php': 'TODO(#1664) účtenky' });
  const base = commit();
  list({ 'tests/A.php': 'TODO(#1664) účtenky', 'tests/B.php': 'TODO(#1665) peníze' });
  const result = run(base);
  assert.equal(result.status, 1);
  assert.match(result.stderr, /tests\/B\.php: na seznam výjimek slepého fake modelu nepřibývá/);
});

test('seznam, který v základní revizi není, vzniká a projde', (t) => {
  const { list, test, commit, run } = fixture(t);
  const base = commit();
  test('tests/A.php');
  list({ 'tests/A.php': 'TODO(#1664) účtenky' });
  assert.equal(run(base).status, 0);
});

test('chybějící soubor a důvod bez ticketu neprojdou', (t) => {
  const { list, test, commit, run } = fixture(t);
  test('tests/B.php');
  list({ 'tests/Missing.php': 'TODO(#1664) účtenky', 'tests/B.php': 'zatím neprochází' });
  const base = commit();
  const result = run(base);
  assert.equal(result.status, 1);
  assert.match(result.stderr, /tests\/Missing\.php: test na seznamu výjimek neexistuje/);
  assert.match(result.stderr, /tests\/B\.php: důvod musí obsahovat TODO\(#N\)/);
});

test('neznámá základní revize je chyba, nulová se přeskočí', (t) => {
  const { list, commit, run } = fixture(t);
  list({});
  commit();
  assert.equal(run('0000000000000000000000000000000000000000').status, 0);
  assert.equal(run('deadbeef').status, 1);
});
