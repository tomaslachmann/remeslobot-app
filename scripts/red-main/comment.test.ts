import { test } from 'node:test';
import assert from 'node:assert/strict';
import { failureList, revertedComment } from './comment.ts';

const failure = (test: string, message = 'Failed asserting that 1 is identical to 2.') => ({ test, file: 'tests/A.php', message });

test('výpis nese název testu, soubor a znění aserce', () => {
  const text = failureList([failure('it spočítá cenu')]);
  assert.match(text, /Spadlé testy \(1\)/);
  assert.match(text, /\*\*it spočítá cenu\*\*/);
  assert.match(text, /tests\/A\.php/);
  assert.match(text, /Failed asserting that 1 is identical to 2\./);
});

test('zpětné apostrofy v aserci nerozbijí blok kódu', () => {
  const text = failureList([failure('a', 'x ``` y')]);
  assert.match(text, /````text\nx ``` y\n````/);
});

test('dlouhý výpis se zkrátí a řekne kolik testů vynechal', () => {
  const many = Array.from({ length: 40 }, (_, index) => failure(`t${index}`, 'x'.repeat(5000)));
  const text = failureList(many);
  assert.match(text, /a dalších 10 v logu/);
  assert.match(text, /\(zkráceno\)/);
  assert.ok(text.length < 65536);
});

test('komentář k vrácenému PR odkazuje na nové PR a běh', () => {
  const text = revertedComment('https://x/pull/9', 'https://x/run/1', [failure('a')]);
  assert.match(text, /https:\/\/x\/pull\/9/);
  assert.match(text, /https:\/\/x\/run\/1/);
});
