import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import SolJudge, { EFFORT, MAX_OUTPUT_TOKENS, PROVIDER_ID, SCHEMAS, SOL, solOptions } from '../src/SolJudge.ts';
import { INSTRUCTIONS, buildSuite, instructions } from '../src/suite.ts';
import { DOCUMENT, ITEMS } from './fixtures.ts';

const judgeMd = (path: string) => readFileSync(new URL(`../../../${path}`, import.meta.url), 'utf8').trim();

test('soudce je pevně gpt-6-sol na medium se striktním dnešním schématem a stropem výstupu', () => {
  assert.equal(SOL, 'openai:responses:gpt-6-sol');
  assert.equal(EFFORT, 'medium');
  for (const kind of ['conversation', 'change_sentence'] as const) {
    assert.deepEqual(solOptions(kind).config, {
      reasoning: { effort: 'medium' },
      max_output_tokens: MAX_OUTPUT_TOKENS,
      response_format: { type: 'json_schema', name: SCHEMAS[kind].name, schema: SCHEMAS[kind].schema, strict: true },
    });
  }
  assert.deepEqual(SCHEMAS.conversation.schema, {
    type: 'object',
    properties: { verdict: { type: 'string', enum: ['holds', 'fails', 'unsure'] }, reason: { type: 'string' } },
    required: ['verdict', 'reason'],
    additionalProperties: false,
  });
});

test('instrukce jsou text dnešních judge.md beze změny', () => {
  assert.equal(instructions('conversation'), judgeMd(INSTRUCTIONS.conversation));
  assert.equal(instructions('change_sentence'), judgeMd(INSTRUCTIONS.change_sentence));
  assert.match(INSTRUCTIONS.conversation, /Judge\/judge\.md$/);
  assert.match(INSTRUCTIONS.change_sentence, /ChangeSentence\/judge\.md$/);
});

test('jediný soudce je obal Solu v defaultTest; žádné tvrzení nemá vlastního soudce', () => {
  const judge = new SolJudge();
  const suite = buildSuite(DOCUMENT, judge);

  assert.equal(suite.defaultTest && typeof suite.defaultTest === 'object' ? suite.defaultTest.options?.provider : null, judge);
  assert.equal(judge.id(), PROVIDER_ID);
  assert.deepEqual(suite.providers, ['echo']);
  for (const testCase of suite.tests as { assert: { type: string; provider?: unknown }[]; options: { provider?: unknown } }[]) {
    assert.deepEqual(testCase.assert.map((a) => a.type), ['llm-rubric']);
    assert.equal(testCase.assert[0].provider, undefined);
    assert.equal(testCase.options.provider, undefined);
  }
});

test('věta, která nevznikla, se Solu neposílá; posílá se jen to, co vidí dnešní soudce', () => {
  const tests = buildSuite(DOCUMENT, new SolJudge()).tests as { description: string; vars: Record<string, unknown> }[];

  assert.deepEqual(tests.map((t) => t.description), [ITEMS.conversation.id, ITEMS.sentence.id]);
  assert.equal(tests[0].vars.judge_input, JSON.stringify({ claim: ITEMS.conversation.claims[0], conversation: (ITEMS.conversation.context as { conversation: unknown }).conversation }, null, 4));
  assert.equal(tests[1].vars.judge_context, JSON.stringify({ claims: [{ claim: 0, text: 'Věta jmenuje Smith.' }, { claim: 1, text: 'Věta nezdraví.' }], sentence_data: ITEMS.sentence.context }));
  assert.equal(tests[1].vars.judge_input, 'Věta: "Zítra v 9:00 máš u Alex Smith pokládku vinylu."');
  for (const testCase of tests) {
    assert.equal('evidence' in testCase.vars, false);
  }
});

test('export jiné verze soudce odmítne', () => {
  assert.throws(() => buildSuite({ format_version: 2, items: [] }, new SolJudge()), /format_version 1/);
});
