import { DateRow } from '../../../../../../ui/calendar/dateRow/DateRow';
import { calendarDay, clockRange, dateOf, spokenDate, spokenRange } from '../../../../../blocks/calendar/calendarDates';
import { dayTileOf } from '../../../../../blocks/calendar/dayTile';
import { proposalTexts } from '../../../../proposalTexts';
import type { QuestionContent } from '../../questionProposal';

const texts = proposalTexts.appointmentCollision;

/** Návrh dnešek firmy nezná a jiné časy jsou vždy v budoucnu, žádná dlaždice se nezvýrazní. */
const NO_TODAY = '';

const labels = new Map([
  ['accept', texts.accept],
  ['decline', texts.decline],
]);

/**
 * Srážka dvou čekajících termínů (obě otázky mají v kontraktu stejný tvar): návrh řešení a jiné
 * časy pro zákazníka, který čas nedostane. Jména z návrhu číst nejde, nese jen ID termínů.
 * TODO(#171): kdo a kdy, až je API pošle.
 */
export const appointmentCollisionContent: QuestionContent<'appointment_collision' | 'appointment_offer_collision'> = ({ kind, alternatives }) => ({
  sentence: texts.sentence[kind],
  widget: {
    kind: 'card',
    content: {
      header: { icon: 'calendar', title: texts.title, badge: 'waitingForYou' },
      rows: alternatives.map(({ starts_at: start, ends_at: end }) => {
        const day = calendarDay(dateOf(start));

        return <DateRow key={start} {...dayTileOf(day, NO_TODAY)} spoken={`${spokenDate(day)}, ${spokenRange(start, end)}`} title={clockRange(start, end)} />;
      }),
    },
  },
  primary: 'accept',
  labelOf: (option) => labels.get(option),
});
