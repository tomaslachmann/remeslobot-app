import { dateOf } from '@/conversation/blocks/calendar/calendarDates';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';
import { alternativeRows, appointmentOf, appointmentRows } from '@/conversation/proposals/kinds/question/contents/appointmentRows/appointmentRows';
import { labelsFrom } from '@/conversation/proposals/kinds/question/contents/optionLabels/labelsFrom';
import { inGender } from '@/text/byGender';

const texts = proposalTexts.appointmentCollision;

/**
 * Srážka dvou čekajících termínů (obě otázky mají v kontraktu stejný tvar): návrh řešení a tlačítka.
 * Pod sebou vždy stejně, význam řekne popisek: komu čas zůstane, co bude s druhým termínem a jiné časy
 * (`alternatives`). „Nabídnu jiný čas“ říká řádek jen tehdy, když jsou jiné časy opravdu pod ním.
 * Čtečka řekne roli u každého řádku, popisek „Jiné časy“ je vidět jen nad prvním. Věta i „Rozhodnu
 * sám.“ jsou v rodě toho, kdo čte (#992).
 */
export const appointmentCollisionContent: QuestionContent<'appointment_collision' | 'appointment_offer_collision'> = ({ kind, appointment_id, kept_appointment_id, alternatives }, { appointments }, reader) => {
  const losing = appointmentOf(appointments, appointment_id);
  // TODO(#639): jiné časy mají u práce délku jen první části; po opravě API je u termínu přes víc dní znovu ukázat.
  const shown = losing && dateOf(losing.start) !== dateOf(losing.end) ? [] : alternatives;

  return {
    sentence: inGender(texts.sentence[kind], reader),
    widget: {
      kind: 'card',
      content: {
        header: { icon: 'calendar', title: texts.title, badge: 'waitingForYou' },
        rows: [
          ...appointmentRows(appointments, [
            { id: kept_appointment_id, caption: texts.kept },
            { id: appointment_id, caption: shown.length > 0 ? texts.offered : texts.released },
          ]),
          ...alternativeRows(shown),
        ],
      },
    },
    primary: 'accept',
    labelOf: labelsFrom({ accept: texts.accept, decline: inGender(texts.decline, reader) }),
  };
};
