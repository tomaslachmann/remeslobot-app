import type { OpenProposal } from '@/conversation/proposals/proposalModule';

const base = { status: 'pending', free_text_field: null, requires_signature: false, created_at: '2026-11-08T09:00:00Z', turn_id: null, appointments: [] as OpenProposal['appointments'] } as const;

export const notice = (room_id: string | null): OpenProposal => ({ ...base, room_id, id: 'p-notice', type: 'notice', payload: { text: 'Znovu píše zákazník.' }, answer_options: [{ acknowledged: true }] });
export const question = (room_id: string | null): OpenProposal => ({ ...base, room_id, id: 'p-question', type: 'question', payload: { kind: 'text', text: 'Dám mu devět, nebo čtyři?', options: ['V devět.', 'Ve čtyři.'] }, answer_options: [{ option: 'V devět.' }, { option: 'Ve čtyři.' }] });
export const approval = (room_id: string | null, initiated_by: string = 'tradesman'): OpenProposal => ({
  ...base,
  room_id,
  id: 'p-approval',
  type: 'approval',
  payload: { command: { type: 'customer_reply', input: { initiated_by, reply: { text: 'Dobrý den, přijedu ve čtvrtek.' } } }, text: 'Pošlu mu tohle?' },
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
});

/** Po jednom z každého druhu, který registr zná: tichá karta, otázka větou bez karty, karta schválení. */
export const proposalKinds = [
  ['oznámení', notice],
  ['otázka větou', question],
  ['schválení', approval],
] as const;
