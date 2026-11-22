import type { OpenProposal, ProposalOf } from '@/conversation/proposals/proposalModule';

/**
 * Společná data příběhů návrhů (`Proposals.stories.tsx`) a testů obsahů: základ návrhu, termín
 * z výpisu a karta řešení srážky.
 */
export const base = {
  status: 'pending',
  free_text_field: null,
  requires_signature: false,
  created_at: '2026-11-07T09:00:00Z',
  room_id: null,
  turn_id: null,
  appointments: [] as OpenProposal['appointments'],
} as const;

/** Termín z výpisu: jako ze serveru, čas v pásmu firmy. */
export const appointment = (appointment_id: string, customer: string | null, customer_short: string | undefined, start: string, end: string, job: string): OpenProposal['appointments'][number] => ({
  appointment_id,
  start: `${start}:00+01:00`,
  end: `${end}:00+01:00`,
  kind: 'survey',
  state: 'awaiting_tradesman',
  customer,
  job,
  ...(customer_short ? { customer_short } : {}),
});

/** Řešení srážky od Báry (#352): čas dostane Nováková, Dvořák o něj přijde; věta a důvod jsou ze serveru. */
export const collisionResolution: ProposalOf<'question'> = {
  ...base,
  id: 'p-collision',
  type: 'question',
  payload: {
    kind: 'collision_resolution',
    text: 'Čas ve středu 11. listopadu od 9:00 do 10:00 dostane Nováková. Druhý zákazník (Dvořák) o něj přijde.',
    reason: 'Nováková byla první.',
    appointment_id: 'a-1',
    version: 1,
    other_appointment_id: 'a-2',
    other_version: 1,
    command: { type: 'confirm_appointment', input: { appointment_id: 'a-1', version: 1 } },
  },
  appointments: [
    appointment('a-1', 'Marie Nováková', 'Nováková', '2026-11-11T09:00', '2026-11-11T10:00', 'Koupelna'),
    appointment('a-2', 'Petr Dvořák', 'Dvořák', '2026-11-11T09:30', '2026-11-11T10:30', 'Kuchyně'),
  ],
  answer_options: [{ option: 'accept' }, { option: 'decline' }],
  free_text_field: 'text',
};
