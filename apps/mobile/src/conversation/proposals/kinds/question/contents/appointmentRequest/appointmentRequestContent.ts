import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';
import { heldAppointmentCard } from '@/conversation/proposals/kinds/question/contents/appointmentRows/heldAppointmentCard';
import { labelsFrom } from '@/conversation/proposals/kinds/question/contents/optionLabels/labelsFrom';

const texts = proposalTexts.appointmentRequest;

const labelOf = labelsFrom({ confirm: texts.confirm, propose: texts.propose, decline: texts.decline });

/**
 * Podržení čeká na řemeslníka (28a): věta, karta s tím, kdo a kdy, a Potvrdit, Jiný čas, Odmítnout.
 * TODO(#639): odchylky od 28a: věta (zdroj rezervace a rod), adresa, lhůta, titulek, „podrženo“ nad
 * řádkem místo pod ním a šedá dlaždice místo tmavé.
 * TODO(#1084): „Jiný čas“ a vlastní slova spustí na serveru navazující tah (#1073); karta to zatím neukazuje.
 */
export const appointmentRequestContent: QuestionContent<'appointment_request'> = ({ appointment_id }, { appointments }) => ({
  sentence: texts.sentence,
  widget: heldAppointmentCard(texts, appointments, appointment_id),
  primary: 'confirm',
  labelOf,
});
