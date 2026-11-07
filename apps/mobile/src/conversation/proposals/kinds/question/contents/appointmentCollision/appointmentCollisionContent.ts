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
 * Pod sebou v pořadí věty: komu čas zůstane, komu se nabídne jiný, a jiné časy (`alternatives`).
 */
export const appointmentCollisionContent: QuestionContent<'appointment_collision' | 'appointment_offer_collision'> = ({ kind, appointment_id, kept_appointment_id, alternatives }, appointments) => ({
  sentence: texts.sentence[kind],
  widget: {
    kind: 'card',
    content: {
      header: { icon: 'calendar', title: texts.title, badge: 'waitingForYou' },
      rows: [...appointmentRows(appointments, [kept_appointment_id, appointment_id]), ...alternatives.map(({ starts_at, ends_at }) => timeWindowRow({ start: starts_at, end: ends_at }))],
    },
  },
  primary: 'accept',
  labelOf: (option) => labels.get(option),
});
