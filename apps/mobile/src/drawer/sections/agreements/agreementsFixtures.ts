import type { OpenProposal } from '@/conversation/proposals/proposalModule';
import { memoryRow } from '../../records/memories/memoryFixtures';
import type { DrawerAgreements } from './agreementsParts';

/** Dohody firmy pro příběhy a testy přihrádky Dohody (#295) ve tvaru `GET …/drawer/agreements`, bez serveru. */

/** Návrh dohody, který čeká na „ano“ (`agree_rule`), s větou Báry ze serveru. */
export const waitingRule = (id: string, text: string, createdAt: string): OpenProposal => ({
  id,
  type: 'approval',
  status: 'pending',
  payload: { text, command: { type: 'agree_rule', input: {} } },
  appointments: [],
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
  free_text_field: 'text',
  requires_signature: false,
  created_at: createdAt,
  room_id: null,
  turn_id: null,
});

/** Platná dohoda; rozsah celá firma, není-li dán jiný. */
export const rule = (id: string, sentence: string, origin: DrawerAgreements['rules'][number]['origin'], validFrom: string, extra: Partial<DrawerAgreements['rules'][number]> = {}): DrawerAgreements['rules'][number] => ({
  rule_id: `rule-${id}`,
  rule_version_id: `version-${id}`,
  kind: 'free',
  sentence,
  origin,
  scope: { type: 'company', id: 'firma-1', label: 'celá firma' },
  enforced: false,
  valid_from: validFrom,
  ...extra,
});

/** Pevné hranice tak, jak je dnes server posílá (`FixedBoundaries::all()`). */
export const fixedBoundaries: DrawerAgreements['fixed_boundaries'] = [
  { code: 'money_never_alone' },
  { code: 'says_it_is_ai' },
  { code: 'quiet_hours', from: '22:00', until: '06:00' },
  { code: 'initiated_daily_limit', per_day: 3 },
  { code: 'no_discount_cancel_document' },
];

/** Nová firma: nic povoleno, žádná dohoda, nic naučeného, nic nečeká; jen pevné hranice. */
export const emptyAgreements: DrawerAgreements = { autonomy: [], rules: [], learned: { items: [], count: 0, next_cursor: null }, fixed_boundaries: fixedBoundaries };

/** Firma se vším: samostatnost, pravidla, naučené a návrh, který čeká. */
export const fullAgreements: DrawerAgreements = {
  autonomy: [
    { area: 'appointments', level: 'do_and_tell', allows: true },
    { area: 'messages', level: 'alone', allows: true },
    { area: 'money', level: 'ask', allows: false },
  ],
  rules: [
    rule('1', 'Nabídky urguj po pěti dnech.', 'sentence', '2026-09-03T10:00:00+02:00'),
    rule('2', 'Tchánovi nikdy nepřipomínej.', 'sentence', '2026-10-12T10:00:00+02:00', { scope: { type: 'person', id: 'p-1', label: 'Josef Novák' }, enforced: true }),
    rule('3', 'Zákazníkům piš jen ve všední dny 8–18.', 'default', '2026-11-01T10:00:00+01:00', { kind: 'initiation_window', enforced: true }),
  ],
  learned: {
    items: [
      memoryRow(1, '„Kolínko“ = přechodová lišta 120 Kč', 'said', '2026-10-04T10:00:00+02:00'),
      memoryRow(2, 'Zákazníkům píšeš krátce a vykáš', 'observed', '2026-10-20T10:00:00+02:00'),
    ],
    count: 2,
    next_cursor: null,
  },
  waiting: [waitingRule('p-rule', 'Faktury Novákovi mám posílat e-mailem, ne SMS. Platí to?', '2026-10-30T18:00:00+01:00')],
  fixed_boundaries: fixedBoundaries,
};
