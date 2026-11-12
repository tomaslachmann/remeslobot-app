// relay_customer_note (jméno podle produktu, Tools/NoteFromCustomer): předá řemeslníkovi poznámku zákazníka.
import type { Tool } from '../tool.ts';

export const relayCustomerNote: Tool = {
  name: 'relay_customer_note',
  description: 'Předá řemeslníkovi poznámku nebo přání volajícího k zakázce (třeba „přineste vzorky“). Sama nic neslibuj, řemeslník to uvidí.',
  parameters: {
    type: 'object',
    properties: {
      text: { type: 'string', description: 'Co volající řekl, jeho slovy. Nic nepřidávej ani neměň.' },
      about_money: { type: 'boolean', description: 'true, když jde o peníze; když váháš, true.' },
    },
    required: ['text', 'about_money'],
  },
  run() {
    return { ok: true, note: 'Poznámka je u řemeslníka.' };
  },
};
