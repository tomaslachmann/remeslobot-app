import { expect, it } from 'vitest';
import { choicesFrom, writtenChoice, type ProposalAnswer, type ProposalTarget } from '@/conversation/proposals/proposalModule';

/*
 * Volba nese odpověď jako data (`answer`, #1811, review #1860 kolo 2 S1): stopa vyřízené karty podle ní pozná volbu,
 * takže `send` nesmí poslat nic jiného.
 */

const target = (sent: ProposalAnswer[]): ProposalTarget => ({
  answer: async (answer) => void sent.push(answer),
  confirmCancel: async () => undefined,
});

it('volba z answer_options nese odpověď a send pošle právě ji', async () => {
  const sent: ProposalAnswer[] = [];
  const { approval, replies } = choicesFrom([{ decision: 'approve' }, { decision: 'decline' }], (answer) => String(answer['decision']), (answer) => answer['decision'] === 'approve');

  expect(approval?.answer).toEqual({ decision: 'approve' });
  expect(replies.map(({ answer }) => answer)).toEqual([{ decision: 'decline' }]);
  await approval?.send(target(sent), { 'Idempotency-Key': 'k' });
  expect(sent).toEqual([{ decision: 'approve' }]);
});

it('odpověď vlastními slovy nese pole s textem a send pošle totéž', async () => {
  const sent: ProposalAnswer[] = [];
  const choice = writtenChoice('text', 'Dobře.');

  expect(choice.answer).toEqual({ text: 'Dobře.' });
  await choice.send(target(sent), { 'Idempotency-Key': 'k' });
  expect(sent).toEqual([{ text: 'Dobře.' }]);
});
