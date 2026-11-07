import { clockSpan, datedSpan } from '../../../../../blocks/calendar/calendarDates';
import { timeWindowRow } from '../../../../../blocks/calendar/timeWindowRow';
import { proposalTexts } from '../../../../proposalTexts';
import type { QuestionContent } from '../../questionProposal';
import { appointmentRows } from '../appointmentRows/appointmentRows';

const texts = proposalTexts.appointmentCollision;

const labels = new Map([
  ['accept', texts.accept],
  ['decline', texts.decline],
]);

/**
 * Srážka dvou čekajících termínů (obě otázky mají v kontraktu stejný tvar): návrh řešení a tlačítka.
 * Pod sebou vždy stejně, význam řekne popisek: komu čas zůstane, komu se nabídne jiný, a jiné časy
 * (`alternatives`). Čtečka řekne roli u každého řádku, popisek „Jiné časy“ je vidět jen nad prvním.
 */
export const appointmentCollisionContent: QuestionContent<'appointment_collision' | 'appointment_offer_collision'> = ({ kind, appointment_id, kept_appointment_id, alternatives }, appointments) => ({
  sentence: texts.sentence[kind],
  widget: {
    kind: 'card',
    content: {
      header: { icon: 'calendar', title: texts.title, badge: 'waitingForYou' },
      rows: [
        ...appointmentRows(appointments, [
          { id: kept_appointment_id, caption: texts.kept },
          { id: appointment_id, caption: texts.offered },
        ]),
        ...alternatives.map(({ starts_at: start, ends_at: end }, index) =>
          timeWindowRow({ start, end }, null, { role: texts.alternatives, ...(index === 0 ? { caption: texts.alternatives } : {}), title: datedSpan(start, clockSpan(start, end)) }),
        ),
      ],
    },
  },
  primary: 'accept',
  labelOf: (option) => labels.get(option),
});
