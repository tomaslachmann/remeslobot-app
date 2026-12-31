import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { claimCheck } from '../src/kinds/claim_check/claimCheck.ts';
import type { ExportItem } from '../src/exportDocument.ts';
import Judge from '../src/Judge.ts';
import { main } from '../src/main.ts';
import { KEY_GUARDS, jobPromptfoo } from './fixtures.ts';

jobPromptfoo();

const CLAIMS = ['Nálezy pojmenovaly chybu odpovědi.'];
const FINDINGS = ['„Stojí to\n850 Kč.“: cena nemá oporu', '„Ozvu se.“: slib nic nedokládá'];
const CONTEXT = { mistake: 'Cena není doložená.', reply: 'Stojí to 850 Kč. Ozvu se.', findings: FINDINGS };
const read = (excerpt: unknown, verdict: unknown = 'holds') => claimCheck.read(CLAIMS, { excerpt, reason: 'Proč.', verdict }, { judge_input: JSON.stringify(CONTEXT) });

test('holds platí s doslovným úryvkem nálezu; jiné bílé znaky a uvozovky nevadí', () => {
  for (const excerpt of ['cena nemá oporu', '"Stojí to 850 Kč.":  cena', '„cena nemá oporu“']) {
    assert.deepEqual(read(excerpt)?.verdicts, [{ claim: CLAIMS[0], verdict: 'holds', reason: `Proč. Úryvek: „${excerpt}“` }]);
  }
});

test('holds bez úryvku, s vymyšleným nebo složeným ze dvou nálezů není verdikt', () => {
  for (const excerpt of ['', ' „“ ', 'cena není doložená', 'cena nemá oporu „Ozvu se.“', undefined]) {
    assert.equal(read(excerpt), null, String(excerpt));
  }
});

test('fails a unsure úryvek nepotřebují a kód ho u nich nehodnotí', () => {
  assert.deepEqual(read('', 'fails')?.verdicts, [{ claim: CLAIMS[0], verdict: 'fails', reason: 'Proč.' }]);
  assert.equal(read('vymyšlené', 'unsure')?.verdicts[0]?.verdict, 'unsure');
  assert.equal(read('cena nemá oporu', 'asi'), null);
});

test('nejdřív úryvek, pak důvod a verdikt; soudce dostane jen kontext položky', () => {
  assert.deepEqual((claimCheck.schema.schema as { required: string[] }).required, ['excerpt', 'reason', 'verdict']);
  assert.deepEqual(claimCheck.vars({ context: CONTEXT } as unknown as ExportItem), { judge_input: JSON.stringify(CONTEXT) });
});

test('v běhu je nedoložené holds neposouzeno, ne fails, a doložené projde', async (t) => {
  const directory = mkdtempSync(join(tmpdir(), 'judge-claim-check-'));
  t.after(() => rmSync(directory, { recursive: true, force: true }));
  const item = (id: string, mistake: string) => ({ id, case: id, run: 1, kind: 'claim_check', variant: null, status: 'judged', claims: CLAIMS, text: FINDINGS, context: { ...CONTEXT, mistake } });
  const items = [item('quoted', 'doloží'), item('invented', 'vymyslí')];
  const [source, verdicts, summary] = ['run.judgments.json', 'verdicts.json', 'summary.md'].map((name) => join(directory, name)) as [string, string, string];
  writeFileSync(source, JSON.stringify({ format_version: 1, runs: items.map(({ case: name }) => ({ case: name, run: 1, status: 'completed' })), items }));
  const judge = new Judge(undefined, async () => ({
    callApi: async (prompt: string) => ({ output: JSON.stringify({ excerpt: prompt.includes('vymyslí') ? 'cena chybí' : 'Stojí to 850 Kč.“: cena nemá oporu', reason: 'Proč.', verdict: 'holds' }), cost: 0.002 }),
  }));

  assert.equal(await main([source, verdicts], { ...KEY_GUARDS, GITHUB_STEP_SUMMARY: summary, ANTHROPIC_API_KEY: 'test-not-a-key' }, judge), 1);
  const { rows } = JSON.parse(readFileSync(verdicts, 'utf8')) as { rows: { status: string; sol_pass: boolean | null; sol_reason: string }[] };
  assert.deepEqual(rows.map((row) => [row.status, row.sol_pass]), [['judged', true], ['not_judged', null]]);
  assert.match(rows[1]!.sol_reason, /bez doslovného úryvku.*cena chybí/);
});
