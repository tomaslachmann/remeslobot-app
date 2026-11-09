import { proposalPerson } from '@/conversation/proposals/customer/proposalPerson';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';
import { customerQuote } from '@/conversation/proposals/kinds/question/contents/customerQuote/customerQuote';
import { labelsFrom } from '@/conversation/proposals/kinds/question/contents/optionLabels/labelsFrom';

const texts = proposalTexts.customerNote;

const labelOf = labelsFrom({ remember: texts.remember, discard: texts.discard });

/**
 * Poznámka od zákazníka: věta a v kartě jeho slova tak, jak je server poslal, v uvozovkách jako
 * citát (rozhodnutí zakladatele 8. 11. 2026). Pod kartou Zapamatovat a Zahodit jako dvě rovnocenné
 * bubliny, žádná není hlavní (rozhodnutí zakladatele 7. 11. 2026).
 * Do paměti se nedostane bez „Zapamatovat“.
 * TODO(#284): server odpověď „Zapamatovat“ zatím jen uloží, paměť nevznikne.
 * V hlavičce kdo to řekl jako na kartě předání (20a): jméno stojí samo, nic se neskloňuje; bez místnosti
 * obecný popisek.
 */
export const customerNoteContent: QuestionContent<'customer_note'> = ({ text }, references) => ({
  sentence: texts.sentence,
  widget: { kind: 'card', content: { header: { icon: 'chatText', title: proposalPerson(references)?.shown ?? texts.title, badge: 'waitingForYou' }, text: { body: customerQuote(text) } } },
  labelOf,
});
