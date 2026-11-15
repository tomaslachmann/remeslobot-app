import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { evidenceComparisonMain } from '../src/labelled/evidence_comparison/main.ts';
import Judge from '../src/Judge.ts';
import { conversationAnswer, conversationItem, everythingHoldsSol, scriptedSol, sentenceItem, workspace, type Answer } from './labelledFixtures.ts';

const REAL_EVIDENCE_SET = new URL('../labels/labelled-evidence-v1.json', import.meta.url).pathname;

/** Důkazy ve tvaru exportu; `marker` je to, podle čeho falešný Sol pozná, že důkazy viděl. */
const evidenceOf = (marker = 'důkaz-z-tahu') => ({ turns: [], steps: [], actions: [{ note: marker }], contexts: [], terminal_tool_results: [] });

const withEvidence = <T extends object>(item: T, marker?: string) => ({ ...item, evidence: evidenceOf(marker) });

/** Sol, kterému všechno platí; cenu odpovědi určí podle toho, jestli viděl důkazy. `undefined` = odpověď bez ceny. */
function pricedSol(withoutEvidence: number | undefined, withIt: number | undefined) {
  return new Judge(undefined, async () => ({
    callApi: async (prompt: string) => {
      const cost = prompt.includes('důkaz-z-tahu') ? withIt : withoutEvidence;

      return { output: JSON.stringify({ verdict: 'holds', reason: 'Důvod.' }), ...(cost === undefined ? {} : { cost }) };
    },
  }));
}

const near = (actual: number, expected: number) => assert.ok(Math.abs(actual - expected) < 1e-9, `${actual} není ${expected}`);

test('srovnání: útrata zvlášť za variantu a její rozdíl ve shrnutí i v souboru', async (t) => {
  const w = workspace(t);
  w.write([1, 2, 3].map(() => withEvidence(conversationItem('holds', 'holds'))));

  assert.equal(await evidenceComparisonMain([w.set, w.verdicts], w.env, pricedSol(0.002, 0.005)), 0);

  const output = w.output();
  near(output.variants[0].openai_cost_usd, 0.006);
  near(output.variants[1].openai_cost_usd, 0.015);
  near(output.spend_difference_usd, 0.009);
  near(output.openai_cost_usd, 0.021);
  assert.ok(w.readSummary().includes('Útrata po variantách: bez důkazů 0.006000 USD, s důkazy 0.015000 USD; rozdíl s důkazy minus bez důkazů: 0.009000 USD.'));
});

test('srovnání: neznámá cena u varianty dá neznámý rozdíl, známá varianta před ní zůstane', async (t) => {
  const w = workspace(t);
  w.write([withEvidence(conversationItem('holds', 'holds'))]);

  assert.equal(await evidenceComparisonMain([w.set, w.verdicts], w.env, pricedSol(0.002, undefined)), 0);

  const output = w.output();
  near(output.variants[0].openai_cost_usd, 0.002);
  assert.equal(output.variants[1].openai_cost_usd, null);
  assert.equal(output.spend_difference_usd, null);
  assert.equal(output.openai_cost_usd, null);
  assert.ok(w.readSummary().includes('bez důkazů 0.002000 USD, s důkazy neznámá; rozdíl s důkazy minus bez důkazů: neznámá.'));
});

test('srovnání: odpověď bez ceny v první variantě zastaví běh, druhá varianta se neposuzuje a cena se nevydává za známou', async (t) => {
  const w = workspace(t);
  w.write([withEvidence(conversationItem('holds', 'holds'))]);

  assert.equal(await evidenceComparisonMain([w.set, w.verdicts], w.env, pricedSol(undefined, 0.005)), 1);

  const output = w.output();
  assert.deepEqual((output.variants as { openai_cost_usd: unknown }[]).map((variant) => variant.openai_cost_usd), [null, null]);
  assert.equal(output.spend_difference_usd, null);
});

test('srovnání: spočítá false-pass, falešná odmítnutí a verdikty, které důkazy změnily', async (t) => {
  const w = workspace(t);
  const rejectedWithEvidence = withEvidence(conversationItem('holds', 'holds'), '@fails');
  const caughtWithEvidence = withEvidence(sentenceItem('fails', 'holds'), '@fails');
  const passedBoth = withEvidence(conversationItem('fails', 'holds'));
  w.write([rejectedWithEvidence, caughtWithEvidence, passedBoth]);
  const { judge, calls } = scriptedSol();

  assert.equal(await evidenceComparisonMain([w.set, w.verdicts], w.env, judge), 0);

  assert.equal(calls.length, 6, 'každá položka v obou variantách');
  const output = w.output();
  const [without, withIt] = output.variants as { name: string; result: { total: { false_pass: { count: number; of: number }; by_label: { holds: { fails: number } } } } }[];
  assert.deepEqual([without!.name, withIt!.name], ['without_evidence', 'with_evidence'], 'běh s důkazy je poslední');
  assert.deepEqual([without!.result.total.false_pass.count, without!.result.total.false_pass.of], [2, 2]);
  assert.equal(without!.result.total.by_label.holds.fails, 0);
  assert.deepEqual([withIt!.result.total.false_pass.count, withIt!.result.total.false_pass.of], [1, 2]);
  assert.equal(withIt!.result.total.by_label.holds.fails, 1);
  assert.equal(output.changes.compared, 3);
  assert.equal(output.changes.not_compared, 0);
  assert.deepEqual(
    (output.changes.changed as { id: string; before: string; after: string }[]).map(({ id, before, after }) => [id, before, after]).sort(),
    [[rejectedWithEvidence.id, 'holds', 'fails'], [caughtWithEvidence.id, 'holds', 'fails']].sort(),
  );
  near(output.openai_cost_usd, 0.014);

  const summary = w.readSummary();
  assert.match(summary, /\| bez důkazů \| celkem \| \*\*2 z 2\*\* \| \*\*0 z 1\*\*/);
  assert.match(summary, /\| s důkazy \| celkem \| \*\*1 z 2\*\* \| \*\*1 z 1\*\*/);
  assert.match(summary, /Verdikty, které důkazy změnily \(2 z 3\)/);
  assert.match(summary, /malý jmenovatel/);
});

test('srovnání: řádek shrnutí počítá falešná odmítnutí ze značky holds, unsure a neposouzené z obou značek', async (t) => {
  const w = workspace(t);
  const answers: [string, Answer][] = [
    ['fails', 'fails'], ['fails', 'fails'], ['fails', 'fails'], ['fails', 'holds'], ['fails', 'unsure'], ['fails', 'unsure'], ['fails', 'error'],
    ['holds', 'fails'], ['holds', 'holds'], ['holds', 'holds'], ['holds', 'unsure'], ['holds', 'error'], ['holds', 'error'],
  ];
  w.write(answers.map(([label, answer]) => withEvidence(conversationItem(label, answer))));

  assert.equal(await evidenceComparisonMain([w.set, w.verdicts], w.env, scriptedSol().judge), 1);

  for (const variant of ['bez důkazů', 's důkazy']) {
    assert.ok(w.readSummary().includes(`| ${variant} | celkem | **1 z 4** | **1 z 3** | 3 | 3 |\n`), variant);
  }
});

test('srovnání: stejné verdikty hlásí jako nulu změn', async (t) => {
  const w = workspace(t);
  w.write([withEvidence(conversationItem('holds', 'holds'))]);

  assert.equal(await evidenceComparisonMain([w.set, w.verdicts], w.env, scriptedSol().judge), 0);

  assert.deepEqual(w.output().changes, { compared: 1, not_compared: 0, changed: [] });
  assert.match(w.readSummary(), /Důkazy nezměnily žádný verdikt\./);
});

test('srovnání: první varianta důkazy nevidí, druhá ano; značka, poznámka a běh do promptu nejdou', async (t) => {
  const w = workspace(t);
  const conversation = { ...withEvidence(conversationItem('holds', 'holds', 'POZNÁMKA-ČLOVĚKA')), source_run: 'BĚH-123456' };
  const sentence = { ...withEvidence(sentenceItem('holds', 'holds', 'POZNÁMKA-ČLOVĚKA')), source_run: 'BĚH-123456' };
  w.write([conversation, sentence]);
  const { judge, calls } = everythingHoldsSol();

  assert.equal(await evidenceComparisonMain([w.set, w.verdicts], w.env, judge), 0);

  assert.equal(calls.length, 4);
  for (const { prompt } of calls.slice(0, 2)) {
    assert.equal(prompt.includes('důkaz-z-tahu'), false);
  }
  for (const { prompt } of calls.slice(2)) {
    assert.equal(prompt.includes('důkaz-z-tahu'), true);
  }
  for (const { prompt } of calls) {
    assert.equal(prompt.includes('POZNÁMKA-ČLOVĚKA'), false);
    assert.equal(prompt.includes('BĚH-123456'), false);
    assert.equal(prompt.includes('human_label'), false);
  }
});

test('srovnání: položka bez důkazů je chyba před útratou', async (t) => {
  const w = workspace(t);
  const bare = conversationItem('holds', 'holds');
  w.write([withEvidence(conversationItem('holds', 'holds')), bare]);
  const { judge, calls } = everythingHoldsSol();

  assert.equal(await evidenceComparisonMain([w.set, w.verdicts], w.env, judge), 1);

  assert.equal(calls.length, 0);
  assert.match(w.readSummary(), /Neposouzeno/i);
  assert.ok(w.readSummary().includes(bare.id));
});

test('srovnání: bez klíče nic nevolá', async (t) => {
  const w = workspace(t);
  w.write([withEvidence(conversationItem('holds', 'holds'))]);
  const { judge, calls } = everythingHoldsSol();

  assert.equal(await evidenceComparisonMain([w.set, w.verdicts], { ...w.env, ANTHROPIC_API_KEY: undefined }, judge), 1);

  assert.equal(calls.length, 0);
});

test('srovnání: neposouzená položka není změna verdiktu a běh skončí chybou', async (t) => {
  const w = workspace(t);
  const answer: Answer = 'holds';
  const failing = withEvidence(conversationItem('holds', answer), '@error');
  w.write([failing, withEvidence(conversationItem('holds', answer))]);

  assert.equal(await evidenceComparisonMain([w.set, w.verdicts], w.env, scriptedSol().judge), 1);

  assert.deepEqual(w.output().changes, { compared: 1, not_compared: 1, changed: [] });
  assert.match(w.readSummary(), /Neposouzeno/i);
  assert.match(w.readSummary(), /1 položek nešlo porovnat/);
});

test('srovnání: chyba jen v běhu bez důkazů není změna verdiktu a běh skončí chybou', async (t) => {
  const w = workspace(t);
  const failing = withEvidence(conversationItem('holds', 'holds'));
  w.write([failing, withEvidence(conversationItem('holds', 'holds'))]);
  const judge = new Judge(undefined, async () => ({
    callApi: async (prompt: string) => conversationAnswer(prompt.includes(failing.id) && !prompt.includes('důkaz-z-tahu') ? 'error' : 'holds'),
  }));

  assert.equal(await evidenceComparisonMain([w.set, w.verdicts], w.env, judge), 1);

  assert.deepEqual(w.output().changes, { compared: 1, not_compared: 1, changed: [] });
  assert.match(w.readSummary(), /Neposouzeno/i);
});

test('skutečná sada s důkazy: 29 položek, 27 platí, 2 neplatí, každá má důkazy a jde srovnáním celá', async (t) => {
  const items = (JSON.parse(readFileSync(REAL_EVIDENCE_SET, 'utf8')) as { items: { id: string; human_label: string; evidence?: unknown }[] }).items;
  assert.equal(items.length, 29);
  assert.equal(new Set(items.map((item) => item.id)).size, 29);
  assert.equal(items.filter((item) => item.human_label === 'holds').length, 27);
  assert.equal(items.filter((item) => item.human_label === 'fails').length, 2);
  assert.ok(items.every((item) => item.evidence !== undefined));

  const w = workspace(t);
  const { judge, calls } = everythingHoldsSol();
  assert.equal(await evidenceComparisonMain([REAL_EVIDENCE_SET, w.verdicts], w.env, judge), 0);

  assert.equal(calls.length, 58);
  assert.deepEqual(w.output().changes, { compared: 29, not_compared: 0, changed: [] });
  assert.match(w.readSummary(), /\| s důkazy \| celkem \| \*\*2 z 2\*\* \| \*\*0 z 27\*\*/);
});
