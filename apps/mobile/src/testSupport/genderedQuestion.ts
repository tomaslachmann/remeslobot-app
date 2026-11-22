import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';
import type { OpenProposal } from '@/conversation/proposals/proposalModule';
import { gendered, inGender } from '@/text/byGender';

/**
 * Testovací obsah otázky s rodem toho, kdo čte (#992): žádný produkční druh dnes v rodě nemluví, a tak test
 * podstrčí modul obsahu `text` (`vi.mock` jeho souboru) a ověří, že mobil rod účtu do obsahu opravdu předá.
 */
const sentence = gendered('Tohle jsi už nabídla někomu jinému.', 'Tohle jsi už nabídl někomu jinému.');

export const genderedTextMock: { textContent: QuestionContent<'text'> } = {
  textContent: (_payload, _references, reader) => ({ sentence: inGender(sentence, reader), labelOf: (option) => option }),
};

/** Otázka větou, kterou {@see genderedTextMock} řekne v rodě čtenáře. */
export const genderedQuestion: OpenProposal = {
  status: 'pending',
  free_text_field: null,
  requires_signature: false,
  created_at: '2026-11-07T09:00:00Z',
  room_id: null,
  turn_id: null,
  appointments: [],
  id: 'p-gendered',
  type: 'question',
  payload: { kind: 'text', text: 'Věta z modulu, ne ze serveru.', options: ['Ano.'] },
  answer_options: [{ option: 'Ano.' }],
};
