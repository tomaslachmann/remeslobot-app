import assert from 'node:assert/strict';
import { test } from 'node:test';
import { evaluate } from 'promptfoo';
import type { ProviderResponse } from 'promptfoo';
import SolJudge from '../src/SolJudge.ts';
import { buildSuite, instructions } from '../src/suite.ts';
import { markdown, rows, type ResultLike } from '../src/summary.ts';
import { DOCUMENT, ITEMS } from './fixtures.ts';

/*
 * Celý běh promptfoo s falešným Solem, bez klíče a bez sítě (#566). Falešný Sol zaznamená, co
 * dostal; každé posouzení tak musí projít obalem, jinak by ho počet volání neseděl.
 */

delete process.env.OPENAI_API_KEY;
process.env.PROMPTFOO_DISABLE_TELEMETRY = '1';
process.env.PROMPTFOO_DISABLE_UPDATE = '1';
process.env.PROMPTFOO_DISABLE_REMOTE_GENERATION = 'true';
process.env.PROMPTFOO_DISABLE_SHARING = '1';
process.env.PROMPTFOO_CACHE_ENABLED = 'false';

type Call = { kind: string; prompt: string };

function fakeSol(answers: Record<string, ProviderResponse>) {
  const calls: Call[] = [];
  const judge = new SolJudge({}, async (kind) => ({
    callApi: async (prompt: string) => {
      calls.push({ kind, prompt });

      return answers[kind];
    },
  }));

  return { judge, calls };
}

async function run(answers: Record<string, ProviderResponse>) {
  const { judge, calls } = fakeSol(answers);
  const result = await evaluate(buildSuite(DOCUMENT, judge), { cache: false, maxConcurrency: 1 });
  const summary = await result.toEvaluateSummary();

  return { calls, list: rows(DOCUMENT.items, summary.results as ResultLike[]) };
}

test('každé posouzení jde na Sol s našimi instrukcemi v pořadí zpráv dnešních soudců', async () => {
  const { calls, list } = await run({
    conversation: { output: JSON.stringify({ verdict: 'holds', reason: 'Nic neslíbil.' }), cost: 0.002 },
    change_sentence: { output: JSON.stringify({ holds: [0, 1], others: [], naturalness: 5 }), cost: 0.003 },
  });

  assert.equal(calls.length, 2);
  const conversation = JSON.parse(calls.find((c) => c.kind === 'conversation')!.prompt);
  const sentence = JSON.parse(calls.find((c) => c.kind === 'change_sentence')!.prompt);
  assert.deepEqual(conversation.map((m: { role: string }) => m.role), ['system', 'user']);
  assert.equal(conversation[0].content, instructions('conversation'));
  assert.deepEqual(JSON.parse(conversation[1].content), { claim: ITEMS.conversation.claims[0], conversation: (ITEMS.conversation.context as { conversation: unknown }).conversation });
  assert.deepEqual(sentence.map((m: { role: string }) => m.role), ['system', 'system', 'user']);
  assert.equal(sentence[0].content, instructions('change_sentence'));
  assert.equal(sentence[2].content, 'Věta: "Zítra v 9:00 máš u Alex Smith pokládku vinylu."');
  assert.deepEqual(list.map((r) => [r.status, r.sol_pass, r.cost]), [['judged', true, 0.002], ['judged', true, 0.003], ['not_generated', null, null]]);
});

test('unsure a fails nejsou úspěch; chyba a nečitelná odpověď jsou neposouzeno', async () => {
  const { list } = await run({
    conversation: { output: JSON.stringify({ verdict: 'unsure', reason: 'Z rozhovoru se to poznat nedá.' }) },
    change_sentence: { error: 'project_spend_limit_exceeded' },
  });

  assert.deepEqual(list.map((r) => [r.status, r.sol_pass]), [['judged', false], ['not_judged', null], ['not_generated', null]]);
  assert.match(markdown(list), /\*\*neposouzeno 1\*\*/);

  const unreadable = await run({ conversation: { output: '{"verdict": "holds", "reas' }, change_sentence: { output: JSON.stringify({ holds: 'all' }) } });
  assert.deepEqual(unreadable.list.map((r) => r.status), ['not_judged', 'not_judged', 'not_generated']);
});
