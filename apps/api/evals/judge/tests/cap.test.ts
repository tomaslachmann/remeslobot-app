import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test, type TestContext } from 'node:test';
import Judge from '../src/Judge.ts';
import { main } from '../src/main.ts';
import { judgeSettings } from '../src/settings.ts';
import { ANSWERS, COMPLETE, KEY_GUARDS, jobPromptfoo } from './fixtures.ts';

/* Tvrdý strop na běh: po dosažení útraty nebo počtu posudků soudce další posudek nepošle (#1097). Falešný poskytovatel, bez klíče. */

jobPromptfoo();

const vars = { kind: 'conversation', claims: ['Parťák nic neslíbí.'], judge_input: '{}' };

function judgeWith(env: Record<string, string>, cost: number | null = 0.002) {
  const calls: string[] = [];
  const judge = new Judge(judgeSettings(env), async () => ({
    callApi: async (prompt: string) => {
      calls.push(prompt);

      return cost === null ? { output: ANSWERS.conversation.output } : { ...ANSWERS.conversation, cost };
    },
  }));

  return { judge, calls };
}

const ask = (judge: Judge) => judge.callApi('p', { vars, prompt: { raw: 'p', label: 'l' } });

test('po překročení útraty se další posudek nepošle a vrátí chybu', async () => {
  const { judge, calls } = judgeWith({ JUDGE_MAX_COST_USD: '0.004' });

  assert.equal((await ask(judge)).error, undefined);
  assert.equal((await ask(judge)).error, undefined);
  const stopped = await ask(judge);

  assert.match(stopped.error ?? '', /Limit běhu dosažen \(útrata 0\.00 USD z 0\.00 USD\)/);
  assert.equal(calls.length, 2);
  assert.match(judge.summaryLine(), /\*\*Limit běhu dosažen\*\*.*nic dalšího se neposlalo/);
  assert.match(judge.summaryLine(), /anthropic claude-opus-5-5, posudků 2 z 500, útrata 0\.004000 z limitu 0\.00 USD/);
});

test('strop počtu posudků drží i bez ceny a jednou dosažený strop platí do konce běhu', async () => {
  const { judge, calls } = judgeWith({ JUDGE_MAX_CALLS: '2' }, null);

  await ask(judge);
  await ask(judge);

  assert.match((await ask(judge)).error ?? '', /počet posudků 2 z 2/);
  assert.match((await ask(judge)).error ?? '', /Limit běhu dosažen/);
  assert.equal(calls.length, 2);
  assert.match(judge.summaryLine(), /útrata neznámá/);
});

test('bez dosaženého stropu souhrn limit nehlásí', async () => {
  const { judge } = judgeWith({});
  await ask(judge);

  assert.equal(judge.summaryLine().includes('Limit běhu dosažen'), false);
  assert.match(judge.summaryLine(), /posudků 1 z 500, útrata 0\.002000 z limitu 5\.00 USD/);
});

function workspace(t: TestContext) {
  const directory = mkdtempSync(join(tmpdir(), 'judge-cap-'));
  t.after(() => rmSync(directory, { recursive: true, force: true }));
  const summary = join(directory, 'summary.md');
  const exportPath = join(directory, 'run.judgments.json');
  writeFileSync(exportPath, JSON.stringify(COMPLETE));

  return { exportPath, summary, verdicts: join(directory, 'verdicts.json'), env: { ...KEY_GUARDS, GITHUB_STEP_SUMMARY: summary, ANTHROPIC_API_KEY: 'test-not-a-key' } };
}

test('běh se stropem: zbytek položek je neposouzeno, kód 1, útrata a limit jsou v souhrnu', async (t) => {
  const w = workspace(t);
  const { judge, calls } = judgeWith({ JUDGE_MAX_CALLS: '1' });

  assert.equal(await main([w.exportPath, w.verdicts], w.env, judge), 1);

  assert.equal(calls.length, 1);
  const output = JSON.parse(readFileSync(w.verdicts, 'utf8'));
  assert.deepEqual(output.rows.map((row: { status: string }) => row.status).sort(), ['judged', 'not_judged']);
  assert.equal(output.provider, 'anthropic');
  assert.equal(output.judge, 'claude-opus-5-5');
  const summary = readFileSync(w.summary, 'utf8');
  assert.match(summary, /Útrata soudce: 0\.00\d+ USD/);
  assert.match(summary, /Limit běhu dosažen \(počet posudků 1 z 1\)/);
});

test('nastavení z prostředí: neznámý dodavatel je neposouzeno bez volání modelu', async (t) => {
  const w = workspace(t);

  assert.equal(await main([w.exportPath, w.verdicts], { ...w.env, JUDGE_PROVIDER: 'gemini' }), 1);
  assert.match(readFileSync(w.summary, 'utf8'), /neplatné nastavení soudce \(neznámý dodavatel soudce „gemini“/);
});

test('klíč se hlídá podle zvoleného dodavatele', async (t) => {
  const w = workspace(t);

  assert.equal(await main([w.exportPath, w.verdicts], { ...w.env, JUDGE_PROVIDER: 'openai' }), 1);
  assert.match(readFileSync(w.summary, 'utf8'), /chybí secret `OPENAI_API_KEY`/);
});
