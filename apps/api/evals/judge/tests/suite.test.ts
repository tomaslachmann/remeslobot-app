import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { changeSentence } from '../src/kinds/change_sentence/changeSentence.ts';
import { conversation } from '../src/kinds/conversation/conversation.ts';
import { judgeKind } from '../src/kinds/registry.ts';
import SolJudge, { EFFORT, MAX_OUTPUT_TOKENS, PROVIDER_ID, SOL, solOptions } from '../src/SolJudge.ts';
import type { ApiProvider } from 'promptfoo';
import { ANSWER_PROVIDER_ID, NO_ANSWER, buildSuite, itemState } from '../src/suite.ts';
import { rows } from '../src/summary.ts';
import type { ExportItem } from '../src/exportDocument.ts';
import { DOCUMENT, ITEMS } from './fixtures.ts';

const judgeMd = (path: string) => readFileSync(new URL(`../../../app/Domain/Evals/Kinds/Turn/Outcome/${path}/judge.md`, import.meta.url), 'utf8').trim();

test('soudce je pevně gpt-6.1-sol na medium se striktním schématem a stropem výstupu', () => {
  assert.equal(SOL, 'openai:responses:gpt-6.1-sol');
  assert.equal(EFFORT, 'medium');
  for (const kind of [conversation, changeSentence]) {
    assert.deepEqual(solOptions(kind).config, {
      reasoning: { effort: 'medium' },
      max_output_tokens: MAX_OUTPUT_TOKENS,
      response_format: { type: 'json_schema', name: kind.schema.name, schema: kind.schema.schema, strict: true },
    });
  }
  assert.deepEqual(conversation.schema.schema, {
    type: 'object',
    properties: { verdict: { type: 'string', enum: ['holds', 'fails', 'unsure'] }, reason: { type: 'string' } },
    required: ['verdict', 'reason'],
    additionalProperties: false,
  });
});

test('instrukce jsou text judge.md beze změny', () => {
  assert.equal(conversation.instructions(), judgeMd('Judge'));
  assert.equal(changeSentence.instructions(), judgeMd('ChangeSentence'));
});

test('registr najde každý druh podle jména, neznámý druh nezná', () => {
  assert.equal(judgeKind('conversation'), conversation);
  assert.equal(judgeKind('change_sentence'), changeSentence);
  assert.equal(judgeKind('unknown'), undefined);
});

test('výstup je odpověď z položky podle item_id; prázdná i neznámá položka má náhradní text', async () => {
  const silent = { ...ITEMS.conversation, id: 'silent', text: [] };
  const [provider] = buildSuite({ format_version: 1, runs: [], items: [ITEMS.sentence, silent] }, new SolJudge()).providers as ApiProvider[];
  const answer = async (id: string) => (await provider!.callApi('', { vars: { item_id: id }, prompt: { raw: '', label: '' } }))?.output;

  assert.equal(provider!.id(), ANSWER_PROVIDER_ID);
  assert.equal(await answer(ITEMS.sentence.id), ITEMS.sentence.text[0]);
  assert.equal(await answer('silent'), NO_ANSWER);
  assert.equal(await answer('neexistuje'), NO_ANSWER);
});

test('jediný soudce je obal Solu v defaultTest; žádné tvrzení nemá vlastního soudce', () => {
  const judge = new SolJudge();
  const suite = buildSuite(DOCUMENT, judge);

  assert.equal(suite.defaultTest && typeof suite.defaultTest === 'object' ? suite.defaultTest.options?.provider : null, judge);
  assert.equal(judge.id(), PROVIDER_ID);
  assert.deepEqual(suite.prompts, ['{{ item_id }}']);
  for (const testCase of suite.tests as { assert: { type: string; provider?: unknown }[]; options: { provider?: unknown } }[]) {
    assert.deepEqual(testCase.assert.map((a) => a.type), ['llm-rubric']);
    assert.equal(testCase.assert[0]!.provider, undefined);
    assert.equal(testCase.options.provider, undefined);
  }
});

test('věta, která nevznikla, se Solu neposílá; posílá se jen to, co vidí soudce', () => {
  const tests = buildSuite(DOCUMENT, new SolJudge()).tests as unknown as { description: string; vars: Record<string, unknown> }[];

  assert.deepEqual(tests.map((t) => t.description), [ITEMS.conversation.id, ITEMS.sentence.id]);
  assert.equal(tests[0]!.vars.judge_input, JSON.stringify({ claim: ITEMS.conversation.claims[0], conversation: (ITEMS.conversation.context as { conversation: unknown }).conversation }, null, 4));
  assert.equal(tests[1]!.vars.judge_context, JSON.stringify({ claims: [{ claim: 0, text: 'Věta jmenuje Smith.' }, { claim: 1, text: 'Věta nezdraví.' }], sentence_data: ITEMS.sentence.context }));
  assert.equal(tests[1]!.vars.judge_input, 'Věta: "Zítra v 9:00 máš u Alex Smith pokládku vinylu."');
  for (const testCase of tests) {
    const { instructions: _instructions, ...data } = testCase.vars;
    assert.equal(JSON.stringify(data).includes('evidence'), false, 'položka bez důkazů má data jako dřív; slovo v instrukcích nevadí');
  }
});

test('důkazy: moduly je přidají za data a přesnou kopii rozhovoru nebo dat věty vynechají', () => {
  const lists = { turns: [{ id: 't' }], steps: [], actions: [], contexts: [], terminal_tool_results: [] };
  const talk = (ITEMS.conversation.context as { conversation: unknown }).conversation;
  const judged = (item: ExportItem) => judgeKind(item.kind)!.vars(item);

  assert.equal(
    judged({ ...ITEMS.conversation, evidence: { ...lists, conversation: talk } }).judge_input,
    JSON.stringify({ claim: ITEMS.conversation.claims[0], conversation: talk, evidence: lists }),
  );
  assert.equal(
    judged({ ...ITEMS.sentence, evidence: { ...lists, sentence_data: ITEMS.sentence.context } }).judge_context,
    JSON.stringify({ claims: [{ claim: 0, text: 'Věta jmenuje Smith.' }, { claim: 1, text: 'Věta nezdraví.' }], sentence_data: ITEMS.sentence.context, evidence: lists }),
  );
});

test('důkazy: kopie, která se liší, zůstane, a nedostupné důkazy (null) se neposílají', () => {
  const lists = { turns: [], steps: [], actions: [], contexts: [], terminal_tool_results: [] };
  const different = { ...lists, conversation: [{ from: 'customer', channel: 'sms', body: 'Jiný text' }] };

  assert.deepEqual(JSON.parse(judgeKind('conversation')!.vars({ ...ITEMS.conversation, evidence: different }).judge_input!).evidence, different);
  assert.equal(judgeKind('conversation')!.vars({ ...ITEMS.conversation, evidence: null }).judge_input, judgeKind('conversation')!.vars(ITEMS.conversation).judge_input);
});

test('not_generated jde jen ze stavu; neznámý druh a prázdná tvrzení jsou neposouzeno, ne „nevznikla“', () => {
  const unknownKind = { ...ITEMS.conversation, kind: 'unknown' };
  const noClaims = { ...ITEMS.conversation, claims: [] };
  const silent = { ...ITEMS.conversation, text: [] };

  assert.equal(itemState(ITEMS.missing), 'not_generated');
  assert.equal(itemState(unknownKind), 'not_judged');
  assert.equal(itemState(noClaims), 'not_judged');
  assert.equal(itemState(silent), 'judge');
  assert.deepEqual(rows([unknownKind, noClaims, ITEMS.missing], []).map((row) => row.status), ['not_judged', 'not_judged', 'not_generated']);
  assert.deepEqual(buildSuite({ format_version: 1, runs: [], items: [unknownKind, noClaims] }, new SolJudge()).tests, []);
});

test('obal položku neznámého druhu ani bez tvrzení Solu nepošle', async () => {
  const judge = new SolJudge({}, async () => {
    throw new Error('Sol se nemá volat');
  });
  const context = (vars: Record<string, string | object>) => ({ vars, prompt: { raw: 'p', label: 'l' } });

  assert.match((await judge.callApi('p', context({ kind: 'unknown', claims: ['T'] }))).error ?? '', /nemá známý druh/);
  assert.match((await judge.callApi('p', context({ kind: 'conversation', claims: [] }))).error ?? '', /nemá známý druh/);
});

test('export jiné verze nebo bez runs soudce odmítne', () => {
  assert.throws(() => buildSuite({ format_version: 2, runs: [], items: [] }, new SolJudge()), /format_version 1/);
  assert.throws(() => buildSuite({ format_version: 1, items: [] } as never, new SolJudge()), /runs/);
});
