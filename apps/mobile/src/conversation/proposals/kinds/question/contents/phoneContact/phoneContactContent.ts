import { shownPhone } from '@/contacts/phone/normalizePhone';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';
import { labelsFrom } from '@/conversation/proposals/kinds/question/contents/optionLabels/labelsFrom';

const texts = proposalTexts.phoneContact;

const labelOf = labelsFrom({ customer: texts.customer, private: texts.private });

/**
 * Napsal někdo, koho má řemeslník jen v kontaktech telefonu (#238, zakladatel 23. 12. 2026): Bára řekne číslo, ne obsah
 * zprávy, a zeptá se, jestli je to zákazník. Jméno server nezná, dohledá ho telefon (`contactPhone`). Obě odpovědi jsou
 * rovnocenné. Odpověď vlastními slovy server nebere (`free_text_field` je `null`), takže kartu nejde připojit k liště.
 */
export const phoneContactContent: QuestionContent<'phone_contact'> = ({ phone }) => ({ sentence: texts.sentence(shownPhone(phone)), contactPhone: phone, note: texts.note, labelOf });
