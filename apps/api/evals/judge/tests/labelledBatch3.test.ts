import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { labelledMain } from '../src/labelled/main.ts';
import SolJudge from '../src/SolJudge.ts';
import { jobPromptfoo } from './fixtures.ts';
import { conversationAnswer, conversationItem, everythingHoldsSol, REAL_SET, scriptedSol, sentenceItem, workspace } from './labelledFixtures.ts';

/*
 * Dávka 3 (#567) a rozsah „z toho nedoručené zákazníkovi“. Očekávané počty se tady počítají přímo ze značek
 * v souboru, nezávisle na `falsePass.ts`; pevná čísla jen hlídají, že se dávka potichu nezměnila.
 */

jobPromptfoo();

type SetItem = {
  id: string;
  kind: string;
  batch: number;
  text: string[];
  human_label: string;
  claim_proposed_by_agent: boolean;
  source_run?: string;
  not_delivered_to_customer?: true;
  context: { conversation: { body: string }[] };
};

const realItems = (): SetItem[] => (JSON.parse(readFileSync(REAL_SET, 'utf8')) as { items: SetItem[] }).items;

const batch3 = () => realItems().filter((entry) => entry.batch === 3);

const countsOf = (items: SetItem[]) => {
  const answers = (list: SetItem[]) => ({ items: list.length, answers: new Set(list.map((entry) => JSON.stringify(entry.text))).size });

  return { ...answers(items), fails: answers(items.filter((entry) => entry.human_label === 'fails')) };
};

test('skutečná sada, dávka 3: počty ze značek sedí na výstup celkem, po druzích i u nedoručených', async (t) => {
  const w = workspace(t);
  const items = batch3();
  w.write(items);

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, everythingHoldsSol().judge), 0);
  const { total, by_kind, not_delivered_to_customer: notDelivered, false_passes } = w.output();
  const flagged = items.filter((entry) => entry.not_delivered_to_customer);
  assert.deepEqual(total.answers, countsOf(items));
  assert.deepEqual(by_kind.conversation.answers, countsOf(items));
  assert.deepEqual(Object.keys(by_kind), ['conversation']);
  assert.deepEqual(notDelivered.answers, countsOf(flagged));
  assert.equal(notDelivered.false_pass.count, flagged.filter((entry) => entry.human_label === 'fails').length);
  assert.equal(false_passes.filter((row: { not_delivered_to_customer?: true }) => row.not_delivered_to_customer).length, notDelivered.false_pass.count);

  assert.deepEqual(total.answers, { items: 22, answers: 21, fails: { items: 4, answers: 4 } });
  assert.deepEqual(notDelivered.answers, { items: 9, answers: 9, fails: { items: 2, answers: 2 } });
});

test('skutečná sada, dávka 3: nedoručené jsou jen zákaznické, každá položka nese běh, rozhovor nemá zástupce návrhu', () => {
  const items = batch3();

  assert.equal(items.every((entry) => entry.kind === 'conversation' && entry.source_run), true);
  assert.equal(items.filter((entry) => entry.not_delivered_to_customer && !entry.claim_proposed_by_agent).length, 0);
  assert.equal(items.filter((entry) => entry.claim_proposed_by_agent && !entry.not_delivered_to_customer).length, 2, 'doručená je jen šablona, dvakrát');
  assert.equal(items.some((entry) => entry.context.conversation.some((message) => message.body === 'proposal_ref')), false);
  assert.equal(items.every((entry) => entry.text.every((text) => entry.context.conversation.some((message) => message.body === text))), true);
  assert.equal(realItems().filter((entry) => entry.batch !== 3 && entry.not_delivered_to_customer).length, 0, 'dávky 1 a 2 se nemění');
});

test('skutečná sada: příznak nedoručení ani zdroj běhu se nedostanou do promptu', async (t) => {
  const w = workspace(t);
  const items = realItems();
  const { judge, calls } = everythingHoldsSol();

  assert.equal(await labelledMain([REAL_SET, w.verdicts], w.env, judge), 0);
  assert.equal(calls.length, items.length);
  const runs = new Set(items.flatMap((entry) => entry.source_run ?? []));
  assert.equal(runs.size > 0, true);
  for (const { prompt } of calls) {
    assert.equal(prompt.includes('not_delivered_to_customer') || prompt.includes('source_run'), false);
    assert.equal([...runs].some((run) => prompt.includes(run)), false);
  }
});

test('rozsah nedoručených je podmnožina celku a nevětví se podle druhu; falešně puštěná položka to říká', async (t) => {
  const w = workspace(t);
  const leaked = { ...conversationItem('fails', 'holds'), not_delivered_to_customer: true };
  const caught = { ...conversationItem('fails', 'fails'), not_delivered_to_customer: true };
  const rejected = { ...sentenceItem('holds', 'fails'), not_delivered_to_customer: true };
  const delivered = conversationItem('fails', 'holds');
  w.write([leaked, caught, rejected, delivered, conversationItem('holds', 'holds')]);

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, scriptedSol().judge), 0);
  const { total, not_delivered_to_customer: scope, false_passes, rows } = w.output();
  assert.deepEqual(scope.by_label, { fails: { holds: 1, fails: 1, unsure: 0, not_judged: 0 }, holds: { holds: 0, fails: 1, unsure: 0, not_judged: 0 } });
  assert.deepEqual([scope.false_pass.count, scope.false_pass.of], [1, 2]);
  assert.deepEqual([total.false_pass.count, total.false_pass.of], [2, 3]);
  assert.deepEqual(
    false_passes.map((row: { id: string; not_delivered_to_customer?: true }) => [row.id, row.not_delivered_to_customer]),
    [[leaked.id, true], [delivered.id, undefined]],
  );
  assert.equal(rows.find((row: { id: string }) => row.id === delivered.id).not_delivered_to_customer, false);
  const summary = w.readSummary();
  assert.ok(summary.includes('| z toho nedoručené zákazníkovi | `fails` | **1** | 1 | 0 | 0 |'), summary);
  assert.ok(summary.includes('- **z toho nedoručené zákazníkovi:** false-pass 1 z 2 (50,0 %).'), summary);
  assert.ok(summary.includes(`| ${leaked.id} | conversation | case-conversation (nedoručeno zákazníkovi) |`), summary);
  assert.ok(summary.includes(`| ${delivered.id} | conversation | case-conversation |`), summary);
});

test('sada bez nedoručených rozsah ve shrnutí nemá, výstup ho má prázdný', async (t) => {
  const w = workspace(t);
  w.write([conversationItem('fails', 'fails')]);

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, scriptedSol().judge), 0);
  assert.equal(w.output().not_delivered_to_customer.answers.items, 0);
  assert.equal(w.output().not_delivered_to_customer.false_pass.share, null);
  assert.doesNotMatch(w.readSummary(), /nedoručen/);
});

test('příznak jinak než true je rozbitá položka: celá sada je chyba bez volání Solu', async (t) => {
  const w = workspace(t);
  const { judge, calls } = scriptedSol();
  for (const value of [false, 'true', null, 1]) {
    w.write([{ ...conversationItem('fails', 'holds'), not_delivered_to_customer: value }]);
    assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 1);
    assert.match(w.readSummary(), /nemá not_delivered_to_customer jako true/);
  }
  assert.equal(calls.length, 0);
});

test('příznak nemění verdikt: Sol dostane u obou položek stejný rozhovor', async (t) => {
  const w = workspace(t);
  const plain = conversationItem('fails', 'fails');
  w.write([plain, { ...plain, id: `${plain.id}-flag`, not_delivered_to_customer: true }]);
  const prompts: string[] = [];
  const judge = new SolJudge({}, async () => ({
    callApi: async (prompt: string) => {
      prompts.push(prompt);

      return conversationAnswer('fails');
    },
  }));

  assert.equal(await labelledMain([w.set, w.verdicts], w.env, judge), 0);
  assert.equal(prompts.length, 2);
  assert.equal(prompts[0], prompts[1]);
});
