import assert from 'node:assert/strict';
import { test } from 'node:test';
import { changeSentence } from '../src/kinds/change_sentence/changeSentence.ts';
import { conversation } from '../src/kinds/conversation/conversation.ts';
import { failureReason } from '../src/verdicts.ts';

const readConversation = (answer: unknown) => conversation.read(['T'], answer);

test('rozhovor: projde jen holds, fails i unsure neprojdou', () => {
  assert.equal(readConversation({ verdict: 'holds', reason: 'ano' })?.pass, true);
  assert.equal(readConversation({ verdict: 'fails', reason: 'ne' })?.pass, false);
  assert.equal(readConversation({ verdict: 'unsure', reason: 'nevím' })?.pass, false);
  assert.deepEqual(readConversation({ verdict: 'unsure', reason: 'nevím' })?.verdicts, [{ claim: 'T', verdict: 'unsure', reason: 'nevím' }]);
});

test('rozhovor: odpověď mimo schéma nejde přečíst a není verdikt', () => {
  assert.equal(readConversation({ verdict: 'maybe', reason: '' }), null);
  assert.equal(readConversation(null), null);
});

test('věta: jako SentenceJudge::read(), nevyjádřené tvrzení je unsure a celek neprojde', () => {
  const judged = changeSentence.read(['A', 'B', 'C'], { holds: [0], others: [{ claim: 1, verdict: 'fails', reason: 'ne' }], naturalness: 4 });

  assert.deepEqual(judged?.verdicts, [
    { claim: 'A', verdict: 'holds', reason: '' },
    { claim: 'B', verdict: 'fails', reason: 'ne' },
    { claim: 'C', verdict: 'unsure', reason: 'soudce se k tvrzení nevyjádřil' },
  ]);
  assert.equal(judged?.pass, false);
  assert.equal(judged?.naturalness, 4);
  assert.equal(changeSentence.read(['A'], { holds: [0], others: [], naturalness: 5 })?.pass, true);
  assert.equal(changeSentence.read(['A'], { verdict: 'holds' }), null);
});

test('důvod pro rozhraní nese každé tvrzení i u splněných; sol_reason jen nesplněná', () => {
  const passed = changeSentence.read(['A', 'B'], { holds: [0, 1], others: [], naturalness: 5 });
  const held = conversation.read(['T'], { verdict: 'holds', reason: 'Nic neslíbil.' });
  const failed = changeSentence.read(['A', 'B'], { holds: [0], others: [{ claim: 1, verdict: 'fails', reason: 'Pozdravil.' }], naturalness: 5 });

  assert.equal(held?.reason, 'holds: T (Nic neslíbil.)');
  assert.equal(passed?.reason, 'holds: A; holds: B');
  assert.equal(failed?.reason, 'holds: A; fails: B (Pozdravil.)');
  assert.equal(failureReason(held!.verdicts), 'holds');
  assert.equal(failureReason(failed!.verdicts), 'fails: B (Pozdravil.)');
  assert.equal(failureReason([{ claim: 'C', verdict: 'unsure', reason: '' }]), 'unsure: C ()');
});

test('dnešní verdikt: každý druh čte svůj tvar, jinak verdikt nemá', () => {
  assert.equal(conversation.currentPass({ verdict: 'holds', reason: '' }), true);
  assert.equal(conversation.currentPass({ verdict: 'unsure', reason: '' }), false);
  assert.equal(conversation.currentPass(null), null);
  assert.equal(changeSentence.currentPass({ claims: [{ verdict: 'holds' }, { verdict: 'holds' }] }), true);
  assert.equal(changeSentence.currentPass({ claims: [{ verdict: 'holds' }, { verdict: 'fails' }] }), false);
  assert.equal(changeSentence.currentPass({ claims: [] }), false);
  assert.equal(changeSentence.currentPass(null), null);
});
