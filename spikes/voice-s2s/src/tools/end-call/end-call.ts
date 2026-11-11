// end_call: ukončí hovor, až Bára domluví rozloučení.
import type { Tool } from '../tool.ts';

export const endCall: Tool = {
  name: 'end_call',
  description: 'Ukončí hovor. Volej, až se volající loučí nebo už nic nepotřebuje; rozluč se v téže odpovědi.',
  parameters: { type: 'object', properties: { reason: { type: 'string', description: 'Proč hovor končí.' } } },
  run(input, context) {
    context.hangUp(typeof input.reason === 'string' ? input.reason : 'end_call');
    return { ok: true, note: 'Hovor se ukončí po tvé poslední větě.' };
  },
};
