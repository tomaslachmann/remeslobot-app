import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';
import { alternativeRows, appointmentRows } from '@/conversation/proposals/kinds/question/contents/appointmentRows/appointmentRows';
import { labelsFrom } from '@/conversation/proposals/kinds/question/contents/optionLabels/labelsFrom';

const texts = proposalTexts.appointmentTime;

const labelOf = labelsFrom({ confirm: texts.confirm });

/**
 * Jiný čas podržení, který Bára vybrala po „Jiný čas“ (#1073): věta, karta s podrženým termínem a pod ním
 * nový čas (`parts`), Potvrdit, nebo oprava vlastními slovy. Jen minimální modul, ať karta jde přečíst;
 * TODO(#1073): celé UX karty patří do mobilního ticketu fáze 17.
 */
export const appointmentTimeContent: QuestionContent<'appointment_time'> = ({ appointment_id, parts }, { appointments }) => ({
  sentence: texts.sentence,
  widget: {
    kind: 'card',
    content: {
      header: { icon: 'calendar', title: texts.title, badge: 'waitingForYou' },
      rows: [...appointmentRows(appointments, [{ id: appointment_id, caption: texts.held }]), ...alternativeRows(parts)],
    },
  },
  primary: 'confirm',
  labelOf,
});
