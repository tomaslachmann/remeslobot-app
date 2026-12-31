import assert from 'node:assert/strict';
import { test } from 'node:test';
import { changeSentence } from '../src/kinds/change_sentence/changeSentence.ts';
import { conversation } from '../src/kinds/conversation/conversation.ts';
import { failureReason } from '../src/verdicts.ts';

const readConversation = (answer: unknown) => conversation.read(['T'], answer, {});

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

test('věta: nevyjádřené tvrzení není unsure, ale nečitelná odpověď (neposouzeno); skutečné unsure zůstává verdiktem', () => {
  assert.equal(changeSentence.read(['A', 'B', 'C'], { holds: [0], others: [{ claim: 1, verdict: 'fails', reason: 'ne' }], naturalness: 4 }, {}), null);
  assert.equal(changeSentence.read(['A'], { holds: [], others: [], naturalness: 4 }, {}), null);
  const judged = changeSentence.read(['A', 'B', 'C'], { holds: [0], others: [{ claim: 1, verdict: 'fails', reason: 'ne' }, { claim: 2, verdict: 'unsure', reason: 'z dat nepoznám' }], naturalness: 4 }, {});

  assert.deepEqual(judged?.verdicts, [
    { claim: 'A', verdict: 'holds', reason: '' },
    { claim: 'B', verdict: 'fails', reason: 'ne' },
    { claim: 'C', verdict: 'unsure', reason: 'z dat nepoznám' },
  ]);
  assert.equal(judged?.pass, false);
  assert.equal(judged?.naturalness, 4);
  assert.equal(changeSentence.read(['A'], { holds: [0], others: [], naturalness: 5 }, {})?.pass, true);
  assert.equal(changeSentence.read(['A'], { verdict: 'holds' }, {}), null);
});

test('důvod pro rozhraní nese každé tvrzení i u splněných; sol_reason jen nesplněná', () => {
  const passed = changeSentence.read(['A', 'B'], { holds: [0, 1], others: [], naturalness: 5 }, {});
  const held = conversation.read(['T'], { verdict: 'holds', reason: 'Nic neslíbil.' }, {});
  const failed = changeSentence.read(['A', 'B'], { holds: [0], others: [{ claim: 1, verdict: 'fails', reason: 'Pozdravil.' }], naturalness: 5 }, {});

  assert.equal(held?.reason, 'holds: T (Nic neslíbil.)');
  assert.equal(passed?.reason, 'holds: A; holds: B');
  assert.equal(failed?.reason, 'holds: A; fails: B (Pozdravil.)');
  assert.equal(failureReason(held!.verdicts), 'holds');
  assert.equal(failureReason(failed!.verdicts), 'fails: B (Pozdravil.)');
  assert.equal(failureReason([{ claim: 'C', verdict: 'unsure', reason: '' }]), 'unsure: C ()');
});
