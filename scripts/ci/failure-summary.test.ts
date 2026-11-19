import { test } from 'node:test';
import assert from 'node:assert/strict';
import { failureSummary } from './failure-summary.ts';

const failure = { test: 'it spočítá cenu', file: 'tests/Feature/PriceTest.php', message: 'Failed asserting that 1 is identical to 2.' };

test('bez chyb je přehled prázdný', () => {
  assert.equal(failureSummary([], [{ name: 'pint', output: '' }, { name: 'phpstan', output: '  \n' }]), '');
});

test('spadlý test nese název, soubor a zprávu', () => {
  const text = failureSummary([failure], []);
  assert.match(text, /## Chyby CI/);
  assert.match(text, /it spočítá cenu/);
  assert.match(text, /tests\/Feature\/PriceTest\.php/);
  assert.match(text, /Failed asserting that 1 is identical to 2\./);
});

test('kontrola, která shodila job, ukáže svůj výstup vedle testů', () => {
  const text = failureSummary([failure], [{ name: 'pint', output: '⨯ app/Foo.php\n' }, { name: 'phpstan', output: '' }]);
  assert.match(text, /### pint/);
  assert.match(text, /app\/Foo\.php/);
  assert.doesNotMatch(text, /### phpstan/);
  assert.match(text, /Spadlé testy \(1\)/);
});

test('řádky s průběhem pintu se z výstupu kontroly vynechají', () => {
  const text = failureSummary([], [{ name: 'pint', output: '\n  ......................\n  ...⨯.....\n  ⨯ app/Foo.php class_definition\n' }]);
  assert.match(text, /⨯ app\/Foo\.php class_definition/);
  assert.doesNotMatch(text, /\.\.\.\.\./);
});

test('dlouhý výstup kontroly se zkrátí a řekne kolik řádků vynechal', () => {
  const output = Array.from({ length: 100 }, (_, index) => `řádek ${index}`).join('\n');
  const text = failureSummary([], [{ name: 'phpstan', output }]);
  assert.match(text, /řádek 39\n/);
  assert.doesNotMatch(text, /řádek 40\n/);
  assert.match(text, /a dalších 60 řádků/);
});
