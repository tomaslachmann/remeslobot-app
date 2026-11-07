import { MonthGrid } from '../../../../ui/calendar/month/MonthGrid';
import type { SlotLookName } from '../../../../ui/calendar/slotLook/slotLooks';
import type { BlockModule } from '../../blockModule';
import { blockTexts } from '../../blockTexts';
import { labelledHeadlineOf, lookOf, type AppointmentPart } from '../../calendar/appointmentParts';
import { dateOf, daysOfMonth, mondayIndex, monthTitle, spokenDate, weekdaysFromMonday } from '../../calendar/calendarDates';

/** Den s aspoň jedním domluveným termínem je plný, jen s návrhy obrys, bez termínů volný. */
function dayLook(parts: readonly AppointmentPart[]): SlotLookName | null {
  const looks = parts.map(lookOf);

  return looks.includes('agreed') ? 'agreed' : (looks[0] ?? null);
}

/**
 * Měsíc (návrh 7f, „Jak vypadá listopad?“): mřížka dnů s plným kolečkem u domluvených dnů
 * a obrysem u návrhů. Čtečka přečte každý den se jmény a časy, volný den slovem.
 */
export const scheduleMonthBlock: BlockModule<'schedule_month'> = ({ month, appointments }) => {
  const days = daysOfMonth(month);

  return {
    rows: [
      <MonthGrid
        key="month"
        title={monthTitle(month)}
        weekdays={weekdaysFromMonday}
        leadingBlanks={mondayIndex(days[0])}
        legend={['agreed', 'proposed']}
        days={days.map((day) => {
          const parts = appointments.filter((part) => dateOf(part.start) === day.date);

          return {
            key: day.date,
            number: String(day.day),
            look: dayLook(parts),
            spoken: [spokenDate(day), ...(parts.length === 0 ? [blockTexts.freeDay] : parts.map(labelledHeadlineOf))].join(', '),
          };
        })}
      />,
    ],
  };
};
