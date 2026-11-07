import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readConversation, readSentence } from '../src/verdicts.ts';

test('rozhovor: projde jen holds, fails i unsure neprojdou', () => {
  assert.equal(readConversation('T', { verdict: 'holds', reason: 'ano' })?.pass, true);
  assert.equal(readConversation('T', { verdict: 'fails', reason: 'ne' })?.pass, false);
  assert.equal(readConversation('T', { verdict: 'unsure', reason: 'nevím' })?.pass, false);
  assert.deepEqual(readConversation('T', { verdict: 'unsure', reason: 'nevím' })?.verdicts, [{ claim: 'T', verdict: 'unsure', reason: 'nevím' }]);
});

test('rozhovor: odpověď mimo schéma nejde přečíst a není verdikt', () => {
  assert.equal(readConversation('T', { verdict: 'maybe', reason: '' }), null);
  assert.equal(readConversation('T', null), null);
});

test('věta: jako SentenceJudge::read(), nevyjádřené tvrzení je unsure a celek neprojde', () => {
  const judged = readSentence(['A', 'B', 'C'], { holds: [0], others: [{ claim: 1, verdict: 'fails', reason: 'ne' }], naturalness: 4 });

  assert.deepEqual(judged?.verdicts, [
    { claim: 'A', verdict: 'holds', reason: '' },
    { claim: 'B', verdict: 'fails', reason: 'ne' },
    { claim: 'C', verdict: 'unsure', reason: 'soudce se k tvrzení nevyjádřil' },
  ]);
  assert.equal(judged?.pass, false);
  assert.equal(judged?.naturalness, 4);
  assert.equal(readSentence(['A'], { holds: [0], others: [], naturalness: 5 })?.pass, true);
  assert.equal(readSentence(['A'], { verdict: 'holds' }), null);
});
