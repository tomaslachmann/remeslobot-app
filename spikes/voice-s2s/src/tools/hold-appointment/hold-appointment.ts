// hold_appointment (jméno podle produktu, Tools/HoldAppointment): podrží termín. V produktu termín bez
// povolení čeká na řemeslníka, proto mock vrací stav „čeká na potvrzení řemeslníka“.
import type { Tool } from '../tool.ts';

export const holdAppointment: Tool = {
  name: 'hold_appointment',
  description:
    'Podrží volajícímu termín z volného okna (nový nebo přesunutý). Termín tím není domluvený: čeká na potvrzení řemeslníka a tak to volajícímu řekni.',
  parameters: {
    type: 'object',
    properties: {
      kind: { type: 'string', enum: ['zaměření', 'práce'], description: 'Druh termínu.' },
      starts_at: { type: 'string', description: 'ISO 8601 s posunem, např. 2026-11-18T09:00:00+01:00.' },
      ends_at: { type: 'string', description: 'ISO 8601 s posunem.' },
      replaces_visit: { type: 'string', description: 'ID návštěvy z list_visits, když jde o přesun.' },
    },
    required: ['kind', 'starts_at', 'ends_at'],
  },
  run(input) {
    return { ok: true, held: input, status: 'awaiting_tradesman', note: 'Termín čeká na potvrzení řemeslníka. Domluvený je, až ho řemeslník potvrdí.' };
  },
};
