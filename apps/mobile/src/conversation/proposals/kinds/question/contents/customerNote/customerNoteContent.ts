import { proposalTexts } from '../../../../proposalTexts';
import type { QuestionContent } from '../../questionProposal';

const texts = proposalTexts.customerNote;

const labels = new Map([
  ['remember', texts.remember],
  ['discard', texts.discard],
]);

/**
 * Poznámka od zákazníka: věta a v kartě jeho slova tak, jak je server poslal. Do paměti se nedostane
 * bez „Zapamatovat“.
 * TODO(#284): server odpověď „Zapamatovat“ zatím jen uloží, paměť nevznikne.
 * TODO(#547): kdo to řekl; výpis nese jen `room_id`, ne jméno zákazníka.
 */
export const customerNoteContent: QuestionContent<'customer_note'> = ({ text }) => ({
  sentence: texts.sentence,
  widget: { kind: 'card', content: { header: { icon: 'chatText', title: texts.title, badge: 'waitingForYou' }, text: { body: text } } },
  primary: 'remember',
  labelOf: (option) => labels.get(option),
});
