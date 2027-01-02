import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';
import { heldAppointmentCard } from '@/conversation/proposals/kinds/question/contents/appointmentRows/heldAppointmentCard';
import { labelsFrom } from '@/conversation/proposals/kinds/question/contents/optionLabels/labelsFrom';
import { inGender } from '@/text/byGender';

const texts = proposalTexts.appointmentUnconfirmed;

const labelOf = labelsFrom({ release: texts.release, wait: texts.wait });

/**
 * Zákazník termín do lhůty nepotvrdil: věta, karta s tím, kdo a kdy, a pod ní Uvolnit a Ještě
 * počkat jako dvě rovnocenné bubliny, žádná není hlavní (rozhodnutí zakladatele 7. 11. 2026).
 * Jméno je jen v kartě, ve větě by aplikace neznala rod („Kučerová nepotvrdila“). „Ještě počkat“
 * lhůtu jednou prodlouží a termín pak zůstane rezervovaný (Bára ho sama uvolnit nesmí, #2540), proto to karta říká dopředu.
 */
export const appointmentUnconfirmedContent: QuestionContent<'appointment_unconfirmed'> = ({ appointment_id }, { appointments }, reader) => ({
  sentence: texts.sentence,
  widget: heldAppointmentCard({ title: texts.title, held: inGender(texts.held, reader) }, appointments, appointment_id),
  labelOf,
});
