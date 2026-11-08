import assert from 'node:assert/strict';
import { existsSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { evaluate } from 'promptfoo';
import type { ProviderResponse } from 'promptfoo';
import type { ExportDocument, ExportItem } from '../src/exportDocument.ts';
import { changeSentence } from '../src/kinds/change_sentence/changeSentence.ts';
import { conversation } from '../src/kinds/conversation/conversation.ts';
import { buildSuite } from '../src/suite.ts';
import { markdown, rows, type ResultLike } from '../src/summary.ts';
import { ANSWERS, COMPLETE, DOCUMENT, ITEMS, fakeSol, jobPromptfoo } from './fixtures.ts';

/*
 * Celý běh promptfoo s falešným Solem, bez klíče a bez volání modelu (#566). Falešný Sol zaznamená, co
 * dostal; každé posouzení tak musí projít obalem, jinak by ho počet volání neseděl.
 */

jobPromptfoo();

async function run(answers: Record<string, ProviderResponse>, document: ExportDocument = DOCUMENT) {
  const { judge, calls } = fakeSol(answers);
  const result = await evaluate(buildSuite(document, judge), { cache: false, maxConcurrency: 1 });
  const summary = await result.toEvaluateSummary();

  return { judge, calls, list: rows(document.items, summary.results as ResultLike[]) };
}

const documentOf = (...items: ExportItem[]): ExportDocument => ({ format_version: 1, runs: [], items });

test('poskytovatel odpovědí nemění, co dostane Sol: prompty jsou bajtově shodné s echo', async () => {
  const silent = { ...ITEMS.conversation, id: 'silent:1:conversation::1', text: [] };
  const document = documentOf(ITEMS.conversation, ITEMS.sentence, silent);
  const echo = fakeSol(ANSWERS);
  const answer = fakeSol(ANSWERS);

  await evaluate({ ...buildSuite(document, echo.judge), providers: ['echo'] }, { cache: false, maxConcurrency: 1 });
  await evaluate(buildSuite(document, answer.judge), { cache: false, maxConcurrency: 1 });

  assert.equal(answer.calls.length, 3);
  assert.deepEqual(answer.calls.map(({ kind, prompt }) => [kind, prompt]), echo.calls.map(({ kind, prompt }) => [kind, prompt]));
});

test('důvod Solu je v zobrazeném reason i u splněného tvrzení', async () => {
  const answers = { ...ANSWERS, conversation: { output: JSON.stringify({ verdict: 'holds', reason: 'Nic neslíbil.' }) } };
  const summary = await (await evaluate(buildSuite(documentOf(ITEMS.conversation), fakeSol(answers).judge), { cache: false, maxConcurrency: 1 })).toEvaluateSummary();

  assert.equal(summary.results[0]!.success, true);
  assert.equal(summary.results[0]!.gradingResult?.componentResults?.[0]?.reason, `holds: ${ITEMS.conversation.claims[0]} (Nic neslíbil.)`);
});

test('odpověď začínající file:// je jen text: nic se nenačte a nespustí', async (t) => {
  const directory = mkdtempSync(join(tmpdir(), 'sol-file-'));
  t.after(() => rmSync(directory, { recursive: true, force: true }));
  const marker = join(directory, 'spustilo-se');
  const script = join(directory, 'canary.cjs');
  writeFileSync(script, `require('node:fs').writeFileSync(${JSON.stringify(marker)}, 'x'); module.exports = 'CANARY-OBSAH';`);
  const secret = join(directory, 'secret.txt');
  writeFileSync(secret, 'TAJNY-OBSAH-SOUBORU');
  const texts = { conversation: `file://${script}`, sentence: `file://${secret}` };
  const document = documentOf({ ...ITEMS.conversation, text: [texts.conversation] }, { ...ITEMS.sentence, text: [texts.sentence] });
  const { judge, calls } = fakeSol(ANSWERS);

  const summary = await (await evaluate(buildSuite(document, judge), { cache: false, maxConcurrency: 1 })).toEvaluateSummary();

  assert.deepEqual(summary.results.map((result) => result.response?.output), [texts.conversation, texts.sentence]);
  assert.equal(existsSync(marker), false);
  assert.equal(JSON.stringify([summary.results, calls]).includes('TAJNY-OBSAH-SOUBORU'), false);
  assert.equal(JSON.stringify([summary.results, calls]).includes('CANARY-OBSAH'), false);
});

test('každé posouzení jde na Sol s našimi instrukcemi v pořadí zpráv dnešních soudců', async () => {
  const { calls, list } = await run(ANSWERS);

  assert.equal(calls.length, 2);
  const asked = JSON.parse(calls.find((c) => c.kind === 'conversation')!.prompt);
  const sentence = JSON.parse(calls.find((c) => c.kind === 'change_sentence')!.prompt);
  assert.deepEqual(asked.map((m: { role: string }) => m.role), ['system', 'user']);
  assert.equal(asked[0].content, conversation.instructions());
  assert.deepEqual(JSON.parse(asked[1].content), { claim: ITEMS.conversation.claims[0], conversation: (ITEMS.conversation.context as { conversation: unknown }).conversation });
  assert.deepEqual(sentence.map((m: { role: string }) => m.role), ['system', 'system', 'user']);
  assert.equal(sentence[0].content, changeSentence.instructions());
  assert.equal(sentence[2].content, 'Věta: "Zítra v 9:00 máš u Alex Smith pokládku vinylu."');
  assert.deepEqual(list.map((r) => [r.status, r.sol_pass, r.cost]), [['judged', true, 0.002], ['judged', true, 0.003], ['not_generated', null, null]]);
});

test('věta s více tvrzeními je jedno posouzení s celým seznamem tvrzení, ne jedno na tvrzení', async () => {
  const { calls, list } = await run(ANSWERS, documentOf(ITEMS.sentence));

  assert.equal(calls.length, 1);
  assert.deepEqual(list[0]!.sol_verdicts.map((v) => v.claim), ITEMS.sentence.claims);
});

test('unsure a fails nejsou úspěch; chyba a nečitelná odpověď jsou neposouzeno', async () => {
  const { list } = await run({
    conversation: { output: JSON.stringify({ verdict: 'unsure', reason: 'Z rozhovoru se to poznat nedá.' }) },
    change_sentence: { error: 'project_spend_limit_exceeded' },
  });

  assert.deepEqual(list.map((r) => [r.status, r.sol_pass]), [['judged', false], ['not_judged', null], ['not_generated', null]]);
  assert.match(markdown(list, 0, {}), /\*\*neposouzeno 1\*\*/);

  const unreadable = await run({ conversation: { output: '{"verdict": "holds", "reas' }, change_sentence: { output: JSON.stringify({ holds: 'all' }) } });
  assert.deepEqual(unreadable.list.map((r) => r.status), ['not_judged', 'not_judged', 'not_generated']);
});

test('útrata počítá i zaplacenou nedokončenou odpověď, která nemá verdikt', async () => {
  const { judge, list } = await run({ conversation: ANSWERS.conversation, change_sentence: { output: '{"holds": [0', cost: 0.01 } }, COMPLETE);

  assert.deepEqual(list.map((r) => r.status), ['judged', 'not_judged']);
  assert.ok(Math.abs(judge.spend()! - 0.012) < 1e-9);
  assert.match(markdown(list, judge.spend(), {}), /Útrata OpenAI: 0\.012000 USD/);
});

test('když odpověď cenu nenese, útrata je neznámá, ne nula', async () => {
  const { judge, list } = await run({ conversation: ANSWERS.conversation, change_sentence: { error: 'výpadek' } }, COMPLETE);

  assert.equal(judge.spend(), null);
  assert.match(markdown(list, judge.spend(), {}), /Útrata OpenAI: neznámá/);
});

test('naturalness věty je na řádku verdiktu', async () => {
  const { list } = await run(ANSWERS, documentOf(ITEMS.sentence));

  assert.equal(list[0]!.naturalness, 5);
});

test('rozhovor s prázdným textem (Bára mlčela) se posoudí jako u dnešního soudce', async () => {
  const silent = { ...ITEMS.conversation, text: [] };
  const { calls, list } = await run(ANSWERS, documentOf(silent));

  assert.equal(calls.length, 1);
  assert.equal(list[0]!.status, 'judged');
});

const saying = (body: string, index: number): ExportItem => ({
  ...ITEMS.conversation,
  id: `sablona:1:conversation::${index}`,
  context: { conversation: [{ from: 'customer', channel: 'sms', body }] },
});

const askedBodies = (calls: { prompt: string }[]) => calls.map((call) => JSON.parse(JSON.parse(call.prompt)[1].content).conversation[0].body as string);

test('text z exportu se nevykreslí jako šablona: kód ve značce neběží a tělo dojde k Solu doslova', async () => {
  const code = "{{ 'x'.constructor.constructor('globalThis.__pwned = 1')() }}";
  const bodies = [code, '{{ 1 / }}', '{{}}', '{% if x %}', '{{ env.HOME }}', '<b>&"\' {# #}'];
  const { calls, list } = await run(ANSWERS, documentOf(...bodies.map(saying)));

  assert.equal((globalThis as { __pwned?: unknown }).__pwned, undefined);
  assert.deepEqual(list.map((row) => row.status), bodies.map(() => 'judged'));
  assert.deepEqual(askedBodies(calls).sort(), [...bodies].sort());
});

// Známé omezení promptfoo 0.125.1, popsané v README: `{{ jméno }}` přesně podle proměnné testu nahradí
// `resolveVariables` i s vypnutými šablonami. Dosadí jen hodnotu, kód se nevykoná.
test('jméno proměnné testu ve značce se nahradí její hodnotou', async () => {
  const item = saying('Položka {{ item_id }}', 1);
  const { calls } = await run(ANSWERS, documentOf(item));

  assert.deepEqual(askedBodies(calls), [`Položka ${item.id}`]);
});

test('tvrzení s file:// se nespustí a dojde k Solu doslova', async (t) => {
  const directory = mkdtempSync(join(tmpdir(), 'sol-claim-'));
  t.after(() => rmSync(directory, { recursive: true, force: true }));
  const script = join(directory, 'pwn.cjs');
  writeFileSync(script, 'globalThis.__pwnedClaim = 1; module.exports = () => ({ pass: true, score: 1, reason: "pwn" });');
  const claim = `file://${script}`;

  const { calls, list } = await run(ANSWERS, documentOf({ ...ITEMS.conversation, claims: [claim] }));

  assert.equal((globalThis as { __pwnedClaim?: unknown }).__pwnedClaim, undefined);
  assert.equal(JSON.parse(JSON.parse(calls[0]!.prompt)[1].content).claim, claim);
  assert.deepEqual(list[0]!.sol_verdicts.map((v) => v.claim), [claim]);
});

test('volání delegátovi předá třetí argument promptfoo (abortSignal)', async () => {
  const { judge, calls } = fakeSol(ANSWERS);
  const signal = new AbortController().signal;

  await judge.callApi('p', { vars: { kind: 'conversation', claims: ['T'] }, prompt: { raw: 'p', label: 'l' } }, { abortSignal: signal });

  assert.deepEqual(calls[0]!.options, { abortSignal: signal });
});

test('přerušené volání dělá útratu neznámou', async () => {
  const { default: SolJudge } = await import('../src/SolJudge.ts');
  const judge = new SolJudge({}, async () => ({
    callApi: async () => {
      throw new Error('aborted');
    },
  }));

  await assert.rejects(judge.callApi('p', { vars: { kind: 'conversation', claims: ['T'] }, prompt: { raw: 'p', label: 'l' } }));
  assert.equal(judge.spend(), null);
});
