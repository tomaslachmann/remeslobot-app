import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';
import { labelsFrom } from '@/conversation/proposals/kinds/question/contents/optionLabels/labelsFrom';

const texts = proposalTexts.accessOffer;

/**
 * „Povolit“ zatím bez popisku, takže se neukáže: přístup udělí jen telefon po oprávnění systému a odešle ho na server
 * (`POST …/access-grants/{kind}/grant`), až to aplikace umí. TODO(#1635): „Povolit“ s žádostí o oprávnění systému.
 */
const labelOf = labelsFrom({ not_now: texts.notNow });

/**
 * Nabídka přístupu (#1634): věta Báry, co z přístupu bude, a pod ní, co s ním uvidí a co ne (obojí ze serveru).
 * „Teď ne“ zapíše server jako odmítnutí na dva týdny.
 */
export const accessOfferContent: QuestionContent<'access_offer'> = (payload) => ({ sentence: payload.text, note: payload.sees, labelOf });
