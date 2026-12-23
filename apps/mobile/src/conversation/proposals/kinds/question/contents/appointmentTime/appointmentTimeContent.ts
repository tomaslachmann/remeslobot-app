import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';
import { alternativeRows, appointmentRows } from '@/conversation/proposals/kinds/question/contents/appointmentRows/appointmentRows';
import { labelsFrom } from '@/conversation/proposals/kinds/question/contents/optionLabels/labelsFrom';

const texts = proposalTexts.appointmentTime;

const labelOf = labelsFrom({ confirm: texts.confirm });

/**
 * Jiný čas podržení, který Bára vybrala po „Jiný čas“ (#1073): věta, karta s podrženým termínem a pod ním
 * nový čas (`parts`, u práce na víc částí řádek na část) a jediné schválení Potvrdit. Potvrzení přesune
 * podržení na nový čas a Bára ho nabídne zákazníkovi; opravu vlastními slovy bere server v `free_text_field`
 * a Bára podle ní dá novou kartu. Podržený termín, který ve výpisu chybí, řádek nemá.
 * Na čas, který řekl on sám, karta jen upozorní, když na něj nestihne cestu (`misses_travel`, #143); potvrdit jde dál.
 */
export const appointmentTimeContent: QuestionContent<'appointment_time'> = ({ appointment_id, parts, misses_travel }, { appointments }) => ({
  sentence: texts.sentence,
  ...(misses_travel === true ? { note: texts.missesTravel } : {}),
  widget: {
    kind: 'card',
    content: {
      header: { icon: 'calendar', title: texts.title, badge: 'waitingForYou' },
      rows: [...appointmentRows(appointments, [{ id: appointment_id, caption: texts.held }]), ...alternativeRows(parts, texts.proposed)],
    },
  },
  primary: 'confirm',
  labelOf,
});
