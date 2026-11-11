import type { QuestionPayloadOf } from '@/conversation/proposals/kinds/question/questionProposal';
import type { OpenProposal, ProposalOf } from '@/conversation/proposals/proposalModule';

/**
 * Společná data příběhů návrhů (`Proposals.stories.tsx`): základ návrhu, termín z výpisu a srážky
 * termínů, včetně srážky s už nabídnutým časem (#992).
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

const collisionPayload: QuestionPayloadOf<'appointment_collision'> = {
  kind: 'appointment_collision',
  appointment_id: 'a-2',
  version: 1,
  kept_appointment_id: 'a-1',
  kept_version: 2,
  alternatives: [
    { starts_at: '2026-11-11T09:00:00+01:00', ends_at: '2026-11-11T10:00:00+01:00' },
    { starts_at: '2026-11-12T14:00:00+01:00', ends_at: '2026-11-12T15:00:00+01:00' },
  ],
};

/** Srážka dvou podržení s jinými časy pro toho, kdo čas nedostane. */
export const collision: ProposalOf<'question'> = {
  ...base,
  id: 'p-collision',
  type: 'question',
  payload: collisionPayload,
  appointments: [
    appointment('a-2', 'Petr Dvořák', 'Dvořák', '2026-11-10T09:00', '2026-11-10T10:00', 'Koupelna'),
    appointment('a-1', 'Jana Horáková', 'Horáková', '2026-11-10T09:00', '2026-11-10T10:00', 'Podlaha'),
  ],
  answer_options: [{ option: 'accept' }, { option: 'decline' }],
  free_text_field: 'text',
};

/** Totéž, ale termín, kterému čas zůstane, byl mezitím smazaný: druhý si nechá svůj popisek. */
export const collisionKeptGone: ProposalOf<'question'> = { ...collision, id: 'p-collision-gone', appointments: collision.appointments.filter(({ appointment_id }) => appointment_id !== 'a-1') };

/** Totéž, ale jiné časy nejsou: druhý termín říká jen „Uvolním termín“. */
export const collisionNoAlternatives: ProposalOf<'question'> = {
  ...collision,
  id: 'p-collision-no-alternatives',
  payload: { kind: 'appointment_collision', appointment_id: 'a-2', version: 1, kept_appointment_id: 'a-1', kept_version: 2, alternatives: [] },
};

/** Totéž, ale čas, o který jde, už řemeslník nabídl jinému zákazníkovi: věta mluví o něm (#992). */
export const offerCollision: ProposalOf<'question'> = { ...collision, id: 'p-offer-collision', payload: { ...collisionPayload, kind: 'appointment_offer_collision' } };
