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
        // úterý 17. 11. dopoledne, středa 18. 11. odpoledne, pátek 20. 11. dopoledne (scénář job chce úterý)
        { id: 'w1', starts_at: '2026-11-17T08:00:00+01:00', ends_at: '2026-11-17T12:00:00+01:00' },
        { id: 'w2', starts_at: '2026-11-18T13:00:00+01:00', ends_at: '2026-11-18T17:00:00+01:00' },
        { id: 'w3', starts_at: '2026-11-20T08:00:00+01:00', ends_at: '2026-11-20T12:00:00+01:00' },
      ],
      minutes: 60,
      note: 'Okno je volno, ne domluvený termín.',
    };
  },
};
