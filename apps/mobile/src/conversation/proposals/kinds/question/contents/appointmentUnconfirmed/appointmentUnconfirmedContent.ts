import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';
import { heldAppointmentCard } from '@/conversation/proposals/kinds/question/contents/appointmentRows/heldAppointmentCard';
import { labelsFrom } from '@/conversation/proposals/kinds/question/contents/optionLabels/labelsFrom';

const texts = proposalTexts.appointmentUnconfirmed;

const labelOf = labelsFrom({ release: texts.release, wait: texts.wait });

/**
 * Zákazník termín do lhůty nepotvrdil: věta, karta s tím, kdo a kdy, a pod ní Uvolnit a Ještě
 * počkat jako dvě rovnocenné bubliny, žádná není hlavní (rozhodnutí zakladatele 7. 11. 2026).
 * Jméno je jen v kartě, ve větě by aplikace neznala rod („Kučerová nepotvrdila“). „Ještě počkat“
 * lhůtu jednou prodlouží a pak se termín uvolní sám, proto to karta říká dopředu.
 */
export const appointmentUnconfirmedContent: QuestionContent<'appointment_unconfirmed'> = ({ appointment_id }, { appointments }) => ({
  sentence: texts.sentence,
  widget: heldAppointmentCard(texts, appointments, appointment_id),
  labelOf,
});
