import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { changeSentence } from '../src/kinds/change_sentence/changeSentence.ts';
import { claimCheck } from '../src/kinds/claim_check/claimCheck.ts';
import { conversation } from '../src/kinds/conversation/conversation.ts';
import { judgeKind } from '../src/kinds/registry.ts';
import Judge, { PROVIDER_ID } from '../src/Judge.ts';
import { MAX_OUTPUT_TOKENS } from '../src/providers/JudgeProvider.ts';
import { openai } from '../src/providers/openai/openai.ts';
import { anthropic } from '../src/providers/anthropic/anthropic.ts';
import type { ApiProvider } from 'promptfoo';
import { ANSWER_PROVIDER_ID, NO_ANSWER, buildSuite, itemState } from '../src/suite.ts';
import { rows } from '../src/summary.ts';
import type { ExportItem } from '../src/exportDocument.ts';
import { DOCUMENT, ITEMS } from './fixtures.ts';

const judgeMd = (path: string) => readFileSync(new URL(`../../../app/Domain/Evals/Kinds/Turn/Outcome/${path}/judge.md`, import.meta.url), 'utf8').trim();

test('dodavatel openai je gpt-6.1-sol na medium se striktním schématem a stropem výstupu', () => {
  assert.equal(openai.promptfooId(openai.defaultModel), 'openai:responses:gpt-6.1-sol');
  assert.equal(openai.defaultEffort, 'medium');
  for (const kind of [conversation, changeSentence]) {
    assert.deepEqual(openai.options(kind, 'medium').config, {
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

test('dodavatel anthropic je claude-opus-5-5 na medium se strukturovaným výstupem a bez vypnutého přemýšlení', () => {
  assert.equal(anthropic.promptfooId(anthropic.defaultModel), 'anthropic:messages:claude-opus-5-5');
  assert.equal(anthropic.defaultEffort, 'medium');
  for (const kind of [conversation, changeSentence]) {
    const { config } = anthropic.options(kind, 'medium');

    assert.deepEqual(config, { effort: 'medium', max_tokens: MAX_OUTPUT_TOKENS, output_format: { type: 'json_schema', schema: kind.schema.schema } });
    assert.equal('thinking' in config, false);
  }
});

test('instrukce jsou text judge.md beze změny', () => {
  assert.equal(conversation.instructions(), judgeMd('Judge'));
  assert.equal(changeSentence.instructions(), judgeMd('ChangeSentence'));
  assert.equal(claimCheck.instructions(), readFileSync(new URL('../../../app/Domain/Evals/Kinds/ClaimCheck/judge.md', import.meta.url), 'utf8').trim());
});

test('registr najde každý druh podle jména, neznámý druh nezná', () => {
  assert.equal(judgeKind('conversation'), conversation);
  assert.equal(judgeKind('change_sentence'), changeSentence);
  assert.equal(judgeKind('claim_check'), claimCheck);
  assert.equal(judgeKind('unknown'), undefined);
});

test('výstup je odpověď z položky podle item_id; prázdná i neznámá položka má náhradní text', async () => {
  const silent = { ...ITEMS.conversation, id: 'silent', text: [] };
  const [provider] = buildSuite({ format_version: 1, runs: [], items: [ITEMS.sentence, silent] }, new Judge()).providers as ApiProvider[];
  const answer = async (id: string) => (await provider!.callApi('', { vars: { item_id: id }, prompt: { raw: '', label: '' } }))?.output;

  assert.equal(provider!.id(), ANSWER_PROVIDER_ID);
  assert.equal(await answer(ITEMS.sentence.id), ITEMS.sentence.text[0]);
  assert.equal(await answer('silent'), NO_ANSWER);
  assert.equal(await answer('neexistuje'), NO_ANSWER);
});

test('jediný soudce je obal Solu v defaultTest; žádné tvrzení nemá vlastního soudce', () => {
  const judge = new Judge();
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
  const tests = buildSuite(DOCUMENT, new Judge()).tests as unknown as { description: string; vars: Record<string, unknown> }[];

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

test('důkazy: s `evidence_needed: false` má soudce stejná data jako bez důkazů, s `true` a bez pole je dostane', () => {
  const evidence = { turns: [{ id: 't' }], steps: [], actions: [], contexts: [], terminal_tool_results: [] };
  for (const item of [ITEMS.conversation, ITEMS.sentence]) {
    const vars = (extra: Partial<ExportItem>) => judgeKind(item.kind)!.vars({ ...item, ...extra });

    assert.deepEqual(vars({ evidence, evidence_needed: false }), vars({}));
    assert.notDeepEqual(vars({ evidence, evidence_needed: true }), vars({}));
    assert.deepEqual(vars({ evidence, evidence_needed: true }), vars({ evidence }));
  }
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
  assert.deepEqual(buildSuite({ format_version: 1, runs: [], items: [unknownKind, noClaims] }, new Judge()).tests, []);
});

test('obal položku neznámého druhu ani bez tvrzení Solu nepošle', async () => {
  const judge = new Judge(undefined, async () => {
    throw new Error('Sol se nemá volat');
  });
  const context = (vars: Record<string, string | object>) => ({ vars, prompt: { raw: 'p', label: 'l' } });

  assert.match((await judge.callApi('p', context({ kind: 'unknown', claims: ['T'] }))).error ?? '', /nemá známý druh/);
  assert.match((await judge.callApi('p', context({ kind: 'conversation', claims: [] }))).error ?? '', /nemá známý druh/);
});

test('export jiné verze nebo bez runs soudce odmítne', () => {
  assert.throws(() => buildSuite({ format_version: 2, runs: [], items: [] }, new Judge()), /format_version 1/);
  assert.throws(() => buildSuite({ format_version: 1, items: [] } as never, new Judge()), /runs/);
});
