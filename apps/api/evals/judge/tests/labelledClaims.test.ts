import assert from 'node:assert/strict';
import { test } from 'node:test';
import { labelledMain } from '../src/labelled/main.ts';
import { readLabelledSet, toExportDocument } from '../src/labelled/labelledSet.ts';
import { jobPromptfoo } from './fixtures.ts';
import { scriptedSol, sentenceItem, workspace, type Answer } from './labelledFixtures.ts';

/* Sada se značkou ke každému tvrzení (`claim_labels`): každé tvrzení je jiná otázka a má vlastní výsledek. */

jobPromptfoo();

const NAMED = 'Chyba je pojmenovaná.';
const USABLE = 'Oprava je použitelná.';

/** Falešný Sol dá prvnímu tvrzení `answer`, druhému vždy `holds`; pozná to z textu odpovědi. */
function twoClaims(name: string, labels: string[], answer: Answer) {
  const item = sentenceItem(labels.includes('fails') ? 'fails' : 'holds', answer);

  return { ...item, case: name, claims: [NAMED, USABLE], text: [`${item.text[0]} @${answer}`], claim_labels: labels };
}

test('každé tvrzení má vlastní výsledek i chyby po případech a společný false-pass není', async (t) => {
  const w = workspace(t);
  w.write([
    twoClaims('case-a', ['fails', 'fails'], 'holds'),
    twoClaims('case-a', ['fails', 'fails'], 'fails'),
    twoClaims('case-b', ['holds', 'holds'], 'fails'),
    twoClaims('case-c', ['holds', 'fails'], 'unsure'),
  ]);
  const { judge } = scriptedSol();

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 0);
  const output = w.output();
  assert.equal(output.total, undefined);
  assert.equal(output.false_passes, undefined);
  assert.deepEqual(output.by_claim[NAMED].total.by_label, { holds: { holds: 0, fails: 1, unsure: 1, not_judged: 0 }, fails: { holds: 1, fails: 1, unsure: 0, not_judged: 0 } });
  assert.deepEqual(output.by_claim[USABLE].total.by_label, { holds: { holds: 1, fails: 0, unsure: 0, not_judged: 0 }, fails: { holds: 3, fails: 0, unsure: 0, not_judged: 0 } });

  const [, named, usable] = w.readSummary().split('## Tvrzení: ');
  assert.ok(named!.startsWith(NAMED) && usable!.startsWith(USABLE));
  assert.ok(named!.includes('| case-a | 1 z 2 | 1 | 0 | 0 | 0 |'), named);
  assert.ok(named!.includes('| case-b | 1 z 1 | 0 | 1 | 0 | 0 |'), named);
  assert.ok(named!.includes('| case-c | 1 z 1 | 0 | 0 | 1 | 0 |'), named);
  assert.ok(usable!.includes('| **case-a: všechny špatně** | 2 z 2 | 2 | 0 | 0 | 0 |'), usable);
  assert.doesNotMatch(usable!, /case-b.* z /);
});

test('neposouzená položka je neposouzená u každého tvrzení a mezi chyby případu nejde', async (t) => {
  const w = workspace(t);
  w.write([twoClaims('case-a', ['fails', 'holds'], 'error')]);
  const { judge } = scriptedSol();

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 1);
  const { by_claim } = w.output();
  assert.equal(by_claim[NAMED].total.by_label.fails.not_judged, 1);
  assert.equal(by_claim[USABLE].total.by_label.holds.not_judged, 1);
  assert.equal(w.readSummary().split('Žádná posouzená položka nemá chybu.').length, 3);
});

test('chyby případu se počítají z posouzených: všechny špatně platí až od dvou posouzených, neposouzené jsou zvlášť', async (t) => {
  const w = workspace(t);
  const labels = ['fails', 'fails'];
  w.write([twoClaims('case-a', labels, 'holds'), twoClaims('case-a', labels, 'holds'), twoClaims('case-a', labels, 'error'), twoClaims('case-b', labels, 'holds'), twoClaims('case-b', labels, 'error')]);
  const { judge } = scriptedSol();

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 1);
  const summary = w.readSummary();
  assert.ok(summary.includes('| **case-a: všechny špatně** | 2 z 2 | 2 | 0 | 0 | 1 |'), summary);
  assert.ok(summary.includes('| case-b | 1 z 1 | 1 | 0 | 0 | 1 |'), summary);
});

test('značky tvrzení se k soudci nedostanou', (t) => {
  const w = workspace(t);
  w.write([twoClaims('case-a', ['fails', 'holds'], 'fails')]);

  assert.doesNotMatch(JSON.stringify(toExportDocument(readLabelledSet(w.set))), /claim_labels|human_label/);
});

test('rozbité značky tvrzení zastaví sadu před útratou', async (t) => {
  const w = workspace(t);
  const { judge, calls } = scriptedSol();
  const good = twoClaims('case-a', ['fails', 'holds'], 'fails');
  const cases: [unknown[], RegExp][] = [
    [[{ ...good, claim_labels: ['fails'] }], /nemá claim_labels/],
    [[{ ...good, claim_labels: ['fails', 'nevím'] }], /nemá claim_labels/],
    [[{ ...good, human_label: 'holds' }], /neodpovídá human_label/],
    [[good, sentenceItem('fails', 'fails')], /všechny položky označené sady, nebo žádná/],
  ];
  for (const [items, message] of cases) {
    w.write(items);
    assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 1);
    assert.match(w.readSummary(), message);
  }
  assert.equal(calls.length, 0);
});
