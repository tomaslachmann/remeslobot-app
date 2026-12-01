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
  const testFile = (name: string) => write(`apps/api/${name}`, '<?php\n');
  const commit = () => {
    git('add', '-A');
    git('commit', '-q', '--allow-empty', '-m', 'x');
    return git('rev-parse', 'HEAD');
  };
  const run = (base: string) => runScript(script, base, root);
  return { list, testFile, commit, run };
}

test('seznam se smí zkrátit i nechat beze změny', (t) => {
  const { list, testFile, commit, run } = fixture(t);
  testFile('tests/A.php');
  testFile('tests/B.php');
  list({ 'tests/A.php': 'TODO(#1664) účtenky', 'tests/B.php': 'TODO(#1665) peníze' });
  const base = commit();
  assert.equal(run(base).status, 0);
  list({ 'tests/A.php': 'TODO(#1664) účtenky' });
  assert.equal(run(base).status, 0);
});

test('nová položka na seznamu neprojde', (t) => {
  const { list, testFile, commit, run } = fixture(t);
  testFile('tests/A.php');
  testFile('tests/B.php');
  list({ 'tests/A.php': 'TODO(#1664) účtenky' });
  const base = commit();
  list({ 'tests/A.php': 'TODO(#1664) účtenky', 'tests/B.php': 'TODO(#1665) peníze' });
  const result = run(base);
  assert.equal(result.status, 1);
  assert.match(result.stderr, /TODO\(#1665\): na seznamu výjimek slepého fake modelu je 1 položek, v .* jich bylo 0/);
});

test('seznam, který v základní revizi není, vzniká a projde', (t) => {
  const { list, testFile, commit, run } = fixture(t);
  const base = commit();
  testFile('tests/A.php');
  list({ 'tests/A.php': 'TODO(#1664) účtenky' });
  assert.equal(run(base).status, 0);
});

test('chybějící soubor a důvod bez ticketu neprojdou', (t) => {
  const { list, testFile, commit, run } = fixture(t);
  testFile('tests/B.php');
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

test('přejmenovaný soubor projde, rozdělený na dvě odhlášené části ne', (t) => {
  const { list, testFile, commit, run } = fixture(t);
  testFile('tests/A.php');
  list({ 'tests/A.php': 'TODO(#1664) účtenky' });
  const base = commit();
  testFile('tests/Renamed.php');
  list({ 'tests/Renamed.php': 'TODO(#1664) účtenky' });
  assert.equal(run(base).status, 0);
  testFile('tests/PartOne.php');
  testFile('tests/PartTwo.php');
  list({ 'tests/PartOne.php': 'TODO(#1664) účtenky', 'tests/PartTwo.php': 'TODO(#1664) účtenky' });
  const result = run(base);
  assert.equal(result.status, 1);
  assert.match(result.stderr, /TODO\(#1664\): na seznamu výjimek slepého fake modelu je 2 položek, v .* jich bylo 1/);
  list({ 'tests/PartOne.php': 'TODO(#1664) účtenky' });
  assert.equal(run(base).status, 0);
});

test('přenos téže cesty na jiný ticket projde, s novou cestou nebo bez ticketu ne', (t) => {
  const { list, testFile, commit, run } = fixture(t);
  const before: Record<string, string> = {};
  const after: Record<string, string> = {};
  for (let i = 1; i <= 18; i++) {
    testFile(`tests/T${i}.php`);
    before[`tests/T${i}.php`] = 'Fake posílá id mimo prompt. TODO(#1668)';
    after[`tests/T${i}.php`] = 'Fake posílá id mimo prompt. TODO(#1690)';
  }
  testFile('tests/New.php');
  list(before);
  const base = commit();
  list(after);
  assert.equal(run(base).status, 0);
  list({ ...after, 'tests/New.php': 'TODO(#1690)' });
  const added = run(base);
  assert.equal(added.status, 1);
  assert.match(added.stderr, /TODO\(#1690\): na seznamu výjimek slepého fake modelu je 1 položek, v .* jich bylo 0/);
  assert.match(added.stderr, /je 19 položek, v .* jich bylo 18; seznam nesmí růst/);
  list({ ...after, 'tests/T1.php': 'zatím neprochází' });
  const untracked = run(base);
  assert.equal(untracked.status, 1);
  assert.match(untracked.stderr, /tests\/T1\.php: důvod musí obsahovat TODO\(#N\)/);
});

test('přejmenování souboru spolu s přenosem na jiný ticket neprojde', (t) => {
  const { list, testFile, commit, run } = fixture(t);
  testFile('tests/A.php');
  list({ 'tests/A.php': 'TODO(#1664) účtenky' });
  const base = commit();
  testFile('tests/Renamed.php');
  list({ 'tests/Renamed.php': 'TODO(#1690) účtenky' });
  const result = run(base);
  assert.equal(result.status, 1);
  assert.match(result.stderr, /TODO\(#1690\): na seznamu výjimek slepého fake modelu je 1 položek, v .* jich bylo 0/);
  assert.doesNotMatch(result.stderr, /^Na seznamu výjimek/m);
});

test('smazání jedné cesty a přidání jiné pod jiným ticketem neprojde', (t) => {
  const { list, testFile, commit, run } = fixture(t);
  testFile('tests/A.php');
  testFile('tests/B.php');
  testFile('tests/C.php');
  list({ 'tests/A.php': 'TODO(#1664) účtenky', 'tests/B.php': 'TODO(#1665) peníze' });
  const base = commit();
  list({ 'tests/B.php': 'TODO(#1665) peníze', 'tests/C.php': 'TODO(#1665) peníze' });
  const result = run(base);
  assert.equal(result.status, 1);
  assert.match(result.stderr, /TODO\(#1665\): na seznamu výjimek slepého fake modelu je 2 položek, v .* jich bylo 1/);
  assert.doesNotMatch(result.stderr, /^Na seznamu výjimek/m);
});
