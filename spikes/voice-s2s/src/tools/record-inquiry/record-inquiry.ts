// record_inquiry: zapíše poptávku (mock). Údaje jsou nepovinné, model je doplňuje dalšími voláními.
import type { Tool } from '../tool.ts';

const field = (description: string) => ({ type: 'string', description });

export const recordInquiry: Tool = {
  name: 'record_inquiry',
  description:
    'Zapíše poptávku volajícího pro řemeslníka. Volej, jakmile víš, co volající potřebuje, a znovu, když přibude další údaj. Posílej vždy všechny údaje, které zatím znáš.',
  parameters: {
    type: 'object',
    properties: {
      what: field('Co je potřeba udělat, vlastními slovy volajícího.'),
      where: field('Kde: adresa nebo místo.'),
      name: field('Jméno volajícího tak, jak ho řekl.'),
      phone: field('Telefon volajícího jen když ti sám nabídl jiné číslo; číslo, ze kterého volá, doplní server.'),
      when: field('Kdy se volajícímu hodí.'),
    },
    required: ['what'],
  },
  run(input, context) {
    // Číslo, ze kterého volá, se ukládá rovnou; jiné číslo jen když ho volající sám nabídl (model ho vyplní).
    const saved = { ...input, ...(input.phone || !context.callerNumber ? {} : { phone: context.callerNumber, phone_source: 'caller_id' }) };
    return { ok: true, inquiry_id: 'mock-1', saved, note: 'Řemeslník se volajícímu ozve sám.' };
  },
};
