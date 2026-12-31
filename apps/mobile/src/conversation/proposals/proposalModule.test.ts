import { expect, it } from 'vitest';
import { choicesFrom, sameAnswer, writtenChoice, type ProposalAnswer, type ProposalTarget } from '@/conversation/proposals/proposalModule';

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

it('odpověď na kartu dohod se pozná podle hodnot, ne podle toho, že jde o týž seznam (#2538)', () => {
  const answer = { decision: 'approve', parts: [0, 2] };

  expect(sameAnswer(answer, { decision: 'approve', parts: [0, 2] })).toBe(true);
  expect(sameAnswer(answer, { decision: 'approve', parts: [0, 1] })).toBe(false);
  expect(sameAnswer(answer, { decision: 'approve', parts: [0] })).toBe(false);

  const settled = (decision: string) => ({ decision: 'approve', crossings: [{ between: ['0', 'v1'], decision }] });
  expect(sameAnswer(settled('act'), { crossings: [{ decision: 'act', between: ['0', 'v1'] }], decision: 'approve' })).toBe(true);
  expect(sameAnswer(settled('act'), settled('ask'))).toBe(false);
});
