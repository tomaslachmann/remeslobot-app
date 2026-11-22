import type { OpenProposal } from '@/conversation/proposals/proposalModule';

/**
 * Společná data příběhů návrhů (`Proposals.stories.tsx`): základ návrhu a termín z výpisu.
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
