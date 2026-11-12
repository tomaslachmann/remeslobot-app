// list_free_slots (jméno podle produktu, Tools/FreeSlots): pevná volná okna řemeslníka příští týden.
import type { Tool } from '../tool.ts';

export const listFreeSlots: Tool = {
  name: 'list_free_slots',
  description:
    'Podíváš se řemeslníkovi do kalendáře, kdy má ve dnech od–do volno. Vezmi období, na které se volající ptá. Okno je volno, ne domluvený termín.',
  parameters: {
    type: 'object',
    properties: {
      kind: { type: 'string', enum: ['zaměření', 'práce'], description: 'Druh termínu.' },
      from: { type: 'string', description: 'Den od (YYYY-MM-DD).' },
      to: { type: 'string', description: 'Den do (YYYY-MM-DD).' },
    },
    required: ['kind', 'from', 'to'],
  },
  run() {
    return {
      windows: [
        { id: 'w1', starts_at: '2026-11-18T08:00:00+01:00', ends_at: '2026-11-18T12:00:00+01:00' },
        { id: 'w2', starts_at: '2026-11-19T13:00:00+01:00', ends_at: '2026-11-19T17:00:00+01:00' },
        { id: 'w3', starts_at: '2026-11-21T08:00:00+01:00', ends_at: '2026-11-21T12:00:00+01:00' },
      ],
      minutes: 60,
      note: 'Okno je volno, ne domluvený termín.',
    };
  },
};
