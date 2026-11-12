// ask_tradesman (jméno podle produktu, Tools/AskTradesman): otázka na řemeslníka, kterou Bára sama nerozhodne.
import type { Tool } from '../tool.ts';

export const askTradesman: Tool = {
  name: 'ask_tradesman',
  description:
    'Položí řemeslníkovi otázku, když bez jeho rozhodnutí nemůžeš pokračovat (cena, sleva, výjimka). Odpověď zatím nemáš: volajícímu řekni, že se ho zeptáš a ozve se.',
  parameters: {
    type: 'object',
    properties: { question: { type: 'string', description: 'Otázka pro řemeslníka, stručně; co volající chce, řekni přesně.' } },
    required: ['question'],
  },
  run() {
    return { ok: true, status: 'waiting_for_tradesman', note: 'Otázka čeká na řemeslníka, odpověď zatím není.' };
  },
};
