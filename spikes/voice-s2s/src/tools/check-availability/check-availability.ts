// check_availability: vrací pevný mock volných oken řemeslníka. Jiné termíny model říkat nemá.
import type { Tool } from '../tool.ts';

export const checkAvailability: Tool = {
  name: 'check_availability',
  description: 'Vrátí volná okna řemeslníka v nejbližších dnech. Termín finálně potvrzuje řemeslník.',
  parameters: {
    type: 'object',
    properties: { preferred: { type: 'string', description: 'Kdy se to volajícímu hodí, pokud to řekl.' } },
  },
  run() {
    return {
      free_windows: ['čtvrtek 14. listopadu dopoledne, 8 až 12 hodin', 'pátek 15. listopadu odpoledne, 13 až 17 hodin'],
      note: 'Okno je jen návrh, termín potvrdí řemeslník. Cenu nástroj nezná.',
    };
  },
};
