import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test, type TestContext } from 'node:test';
import type { ExportDocument } from '../src/exportDocument.ts';
import { main } from '../src/main.ts';
import { authFailed, providerError, redact } from '../src/redact.ts';
import { anthropic } from '../src/providers/anthropic/anthropic.ts';
import Judge from '../src/Judge.ts';
import { ANSWERS, COMPLETE, DOCUMENT, ITEMS, KEY_GUARDS, fakeSol, jobPromptfoo } from './fixtures.ts';

/* `main(argv, env)` přes soubory jako v jobu `judge`, s falešným Solem, bez klíče a bez volání modelu. */

jobPromptfoo();

function workspace(t: TestContext) {
  const directory = mkdtempSync(join(tmpdir(), 'judge-'));
  t.after(() => rmSync(directory, { recursive: true, force: true }));
  const summary = join(directory, 'summary.md');
  const verdicts = join(directory, 'judge-verdicts.json');
  const exportOf = (document: ExportDocument) => {
    const path = join(directory, 'run.judgments.json');
    writeFileSync(path, JSON.stringify(document));

    return path;
  };
  const env = { ...KEY_GUARDS, GITHUB_STEP_SUMMARY: summary, ANTHROPIC_API_KEY: 'test-not-a-key' };

  return { directory, summary, verdicts, exportOf, env, readSummary: () => readFileSync(summary, 'utf8') };
}

/** Doslovný obsah před #717: rozhraní dostalo delší důvod, `judge-verdicts.json` se nemění. */
test('judge-verdicts.json má stejný obsah: sol_reason jsou jen nesplněná tvrzení, ne důvod pro rozhraní', async (t) => {
  const w = workspace(t);
  const { judge } = fakeSol({
    conversation: { output: JSON.stringify({ verdict: 'holds', reason: 'Nic neslíbil.' }), cost: 0.002 },
    change_sentence: { output: JSON.stringify({ holds: [0], others: [{ claim: 1, verdict: 'unsure', reason: '' }], naturalness: 4 }), cost: 0.003 },
  });

  assert.equal(await main([w.exportOf(COMPLETE), w.verdicts], w.env, judge), 0);

  const verdict = (claim: string, value: string, reason: string) => ({ claim, verdict: value, reason });
  assert.deepEqual(JSON.parse(readFileSync(w.verdicts, 'utf8')).rows, [
    {
      id: ITEMS.conversation.id, case: ITEMS.conversation.case, kind: 'conversation', status: 'judged', sol_pass: true,
      sol_verdicts: [verdict(ITEMS.conversation.claims[0]!, 'holds', 'Nic neslíbil.')], sol_reason: 'holds', naturalness: null, cost: 0.002,
    },
    {
      id: ITEMS.sentence.id, case: ITEMS.sentence.case, kind: 'change_sentence', status: 'judged', sol_pass: false,
      sol_verdicts: [verdict('Věta jmenuje Smith.', 'holds', ''), verdict('Věta nezdraví.', 'unsure', '')], sol_reason: 'unsure: Věta nezdraví. ()', naturalness: 4, cost: 0.003,
    },
  ]);
});

test('bez klíče nic nevolá, napíše neposouzeno a skončí chybou', async (t) => {
  const w = workspace(t);
  const { judge, calls } = fakeSol(ANSWERS);

  assert.equal(await main([w.exportOf(COMPLETE), w.verdicts], { GITHUB_STEP_SUMMARY: w.summary }, judge), 1);
  assert.equal(calls.length, 0);
  assert.match(w.readSummary(), /\*\*Neposouzeno:\*\* v GitHubu chybí secret `ANTHROPIC_API_KEY`/);
  assert.equal(existsSync(w.verdicts), false);
});

test('bez ochrany klíče nic nevolá, napíše neposouzeno a skončí chybou', async (t) => {
  for (const [name, value] of Object.entries(KEY_GUARDS)) {
    for (const wrong of [undefined, value === 'true' ? 'false' : 'true']) {
      const w = workspace(t);
      const { judge, calls } = fakeSol(ANSWERS);

      assert.equal(await main([w.exportOf(COMPLETE), w.verdicts], { ...w.env, [name]: wrong }, judge), 1);
      assert.equal(calls.length, 0);
      assert.ok(w.readSummary().includes(`**Neposouzeno:** promptfoo nemá ochranu klíče, chybí ${name}=${value}.`), w.readSummary());
      assert.equal(existsSync(w.verdicts), false);
    }
  }
});

test('run.ts předá kód ukončení procesu: bez klíče skončí jedničkou', (t) => {
  const w = workspace(t);
  const result = spawnSync(process.execPath, ['--no-warnings', new URL('../src/run.ts', import.meta.url).pathname, w.exportOf(COMPLETE), w.verdicts], {
    encoding: 'utf8',
    timeout: 60_000,
    env: { ...KEY_GUARDS, HOME: w.directory, GITHUB_STEP_SUMMARY: w.summary, PROMPTFOO_DISABLE_TELEMETRY: '1', PROMPTFOO_DISABLE_UPDATE: '1' },
  });

  assert.equal(result.status, 1, result.stderr);
  assert.match(w.readSummary(), /\*\*Neposouzeno:\*\* v GitHubu chybí secret `ANTHROPIC_API_KEY`/);
});

test('bez exportu napíše neposouzeno a skončí chybou', async (t) => {
  const w = workspace(t);

  assert.equal(await main(['', w.verdicts], w.env), 1);
  assert.match(w.readSummary(), /\*\*Neposouzeno:\*\* export posudků chybí/);
});

test('rozbitý export je neposouzeno, ne pád bez shrnutí', async (t) => {
  const w = workspace(t);
  const path = join(w.directory, 'broken.json');
  writeFileSync(path, '{');

  assert.equal(await main([path, w.verdicts], w.env), 1);
  assert.match(w.readSummary(), /\*\*Neposouzeno:\*\* soudce spadl/);
});

test('pád po zaplacených odpovědích útratu neztratí', async (t) => {
  const w = workspace(t);
  const { judge } = fakeSol(ANSWERS);
  await judge.callApi('p', { vars: { kind: 'conversation', claims: ['T'] }, prompt: { raw: 'p', label: 'l' } });
  const path = join(w.directory, 'broken.json');
  writeFileSync(path, '{');

  assert.equal(await main([path, w.verdicts], w.env, judge), 1);
  assert.match(w.readSummary(), /\*\*Neposouzeno:\*\* soudce spadl[^\n]*\n\nÚtrata soudce: 0\.002000 USD\./);
});

test('pád po přerušeném volání napíše Útrata soudce: neznámá', async (t) => {
  const w = workspace(t);
  const judge = new Judge(undefined, async () => ({
    callApi: async () => {
      throw new Error('aborted');
    },
  }));
  await assert.rejects(judge.callApi('p', { vars: { kind: 'conversation', claims: ['T'] }, prompt: { raw: 'p', label: 'l' } }));
  const path = join(w.directory, 'broken.json');
  writeFileSync(path, '{');

  assert.equal(await main([path, w.verdicts], w.env, judge), 1);
  assert.match(w.readSummary(), /\*\*Neposouzeno:\*\* soudce spadl[^\n]*\n\nÚtrata soudce: neznámá\./);
});

test('úplný běh skončí nulou i s verdiktem neplatí; verdikty mají práva 0600 a shrnutí tabulku', async (t) => {
  const w = workspace(t);
  const { judge, calls } = fakeSol({ ...ANSWERS, conversation: { output: JSON.stringify({ verdict: 'fails', reason: 'Slíbil.' }), cost: 0.002 } });

  assert.equal(await main([w.exportOf(COMPLETE), w.verdicts], w.env, judge), 0);
  assert.equal(calls.length, 2);
  assert.equal(statSync(w.verdicts).mode & 0o777, 0o600);
  const output = JSON.parse(readFileSync(w.verdicts, 'utf8'));
  assert.deepEqual(output.rows.map((row: { status: string; sol_pass: boolean; naturalness: number | null }) => [row.status, row.sol_pass, row.naturalness]), [['judged', false, null], ['judged', true, 5]]);
  assert.equal(output.openai_cost_usd, 0.005);
  assert.equal(output.export_file, 'run.judgments.json');
  assert.doesNotMatch(w.readSummary(), /\*\*Neposouzeno:/);
  assert.match(w.readSummary(), /Posouzeno 2, \*\*neposouzeno 0\*\*.*Útrata soudce: 0\.005000 USD/);
});

test('neposouzená položka je chyba běhu', async (t) => {
  const w = workspace(t);
  const { judge } = fakeSol({ ...ANSWERS, change_sentence: { error: 'project_spend_limit_exceeded' } });

  assert.equal(await main([w.exportOf(COMPLETE), w.verdicts], w.env, judge), 1);
  assert.match(w.readSummary(), /\*\*Neposouzeno:\*\* položky bez verdiktu: 1/);
});

test('neúplný běh evalu je neposouzeno i s verdikty a vypíše počty běhů podle stavu', async (t) => {
  const w = workspace(t);
  const { judge, calls } = fakeSol(ANSWERS);
  const runs = [
    ...COMPLETE.runs,
    ...['not_started', 'not_started', 'failed', 'budget_exhausted', 'incomplete'].map((status, index) => ({ case: 'c', run: index, status })),
  ];

  assert.equal(await main([w.exportOf({ ...COMPLETE, runs }), w.verdicts], w.env, judge), 1);
  assert.equal(calls.length, 2);
  assert.match(w.readSummary(), /\*\*Neposouzeno:\*\* neúplné běhy evalu: not_started 2, failed 1, budget_exhausted 1, incomplete 1/);
  assert.deepEqual(JSON.parse(readFileSync(w.verdicts, 'utf8')).incomplete_runs, { not_started: 2, failed: 1, budget_exhausted: 1, incomplete: 1 });
});

test('nula posouzených položek je neposouzeno, Sol se nevolá', async (t) => {
  const w = workspace(t);
  const { judge, calls } = fakeSol(ANSWERS);

  assert.equal(await main([w.exportOf({ format_version: 1, runs: [], items: [] }), w.verdicts], w.env, judge), 1);
  assert.match(w.readSummary(), /\*\*Neposouzeno:\*\* žádná položka nemá verdikt soudce/);

  assert.equal(await main([w.exportOf({ format_version: 1, runs: [], items: [ITEMS.missing] }), w.verdicts], w.env, judge), 1);
  assert.equal(calls.length, 0);
});

test('prázdný export při dokončených bězích je úspěch „nic k posouzení“, s neúplným během chyba', async (t) => {
  const run = { case: 'claim-check-price-agreed', run: 1, status: 'completed' };
  const w = workspace(t);
  const { judge, calls } = fakeSol(ANSWERS);

  assert.equal(await main([w.exportOf({ format_version: 1, runs: [run], items: [] }), w.verdicts], w.env, judge), 0);
  assert.match(w.readSummary(), /Nic k posouzení/);
  assert.doesNotMatch(w.readSummary(), /Neposouzeno/);
  assert.deepEqual(JSON.parse(readFileSync(w.verdicts, 'utf8')).rows, []);

  for (const status of ['incomplete', 'failed', 'budget_exhausted', 'not_started']) {
    assert.equal(await main([w.exportOf({ format_version: 1, runs: [run, { ...run, run: 2, status }], items: [] }), w.verdicts], w.env, judge), 1, status);
  }
  assert.equal(calls.length, 0);
});

test('věta, která nevznikla, dělá běh neúplným', async (t) => {
  const w = workspace(t);
  const { judge } = fakeSol(ANSWERS);

  assert.equal(await main([w.exportOf(DOCUMENT), w.verdicts], w.env, judge), 1);
  assert.match(w.readSummary(), /neúplné běhy evalu: incomplete 1/);
});

test('klíč z chyby poskytovatele se nedostane do shrnutí, logu ani artefaktu; autentizace má pevnou hlášku', async (t) => {
  const w = workspace(t);
  const leaked = 'sk-proj-abc_DEF-123';
  const { judge } = fakeSol({
    conversation: { error: `API error: Incorrect key ${leaked}` },
    change_sentence: { error: `API error: 401 Unauthorized ${leaked}`, metadata: { http: { status: 401, statusText: 'Unauthorized' } } },
  });

  assert.equal(await main([w.exportOf(COMPLETE), w.verdicts], w.env, judge), 1);
  const texts = [w.readSummary(), readFileSync(w.verdicts, 'utf8')];
  for (const text of texts) {
    assert.equal(text.includes(leaked), false);
    assert.ok(text.includes(authFailed(anthropic)));
    assert.ok(text.includes('sk-***'));
  }
});

test('čištění chyb: jen token sk-…, slovo s „sk-“ uvnitř zůstává', () => {
  assert.equal(redact('task-1 a sk-abc_1-2.'), 'task-1 a sk-***.');
  assert.equal(providerError('x sk-abc', { http: { status: 403 } }, anthropic), authFailed(anthropic));
  assert.equal(providerError('x sk-abc', { http: { status: 429 } }, anthropic), 'x sk-***');
  assert.equal(providerError('x', undefined, anthropic), 'x');
});

test('notJudged.ts píše stejný text a běží bez promptfoo, tedy i po spadlé instalaci', (t) => {
  const w = workspace(t);
  const noPromptfoo = 'data:text/javascript,import{registerHooks}from"node:module";registerHooks({resolve(s,c,n){if(s==="promptfoo")throw new Error("promptfoo");return n(s,c)}})';
  const result = spawnSync(process.execPath, ['--no-warnings', '--import', noPromptfoo, new URL('../src/notJudged.ts', import.meta.url).pathname, 'instalace spadla'], {
    encoding: 'utf8',
    env: { GITHUB_STEP_SUMMARY: w.summary },
  });

  assert.equal(result.status, 0, result.stderr);
  assert.match(w.readSummary(), /## Soudce evalů \(promptfoo\)\n\n\*\*Neposouzeno:\*\* instalace spadla\. Nic z toho není úspěch\./);
});
