// list_visits (jméno podle produktu, apps/api/.../Tools/Visits): domluvené návštěvy volajícího. Mock vrací
// zaměření z profilu testovacího volajícího. Produktový nástroj vrací i proběhlé návštěvy; tady jen domluvené.
import type { Tool } from '../tool.ts';

export const listVisits: Tool = {
  name: 'list_visits',
  description: 'Domluvené návštěvy řemeslníka u volajícího (zaměření, práce), s datem a stavem. Použij, když volající mluví o svém termínu.',
  parameters: { type: 'object', properties: {} },
  run() {
    return {
      visits: [{ id: 'visit-1', job: 'nová podlaha v kuchyni, Chánov', kind: 'zaměření', starts_at: '2026-11-14T09:00:00+01:00', status: 'domluveno' }],
    };
  },
};
