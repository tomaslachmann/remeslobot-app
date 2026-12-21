import { MonthGrid } from '@/ui/calendar/month/MonthGrid';
import type { SlotLookName } from '@/ui/calendar/slotLook/slotLooks';
import { weekdaysFromMonday } from '@/time/weekdays';
import type { BlockModule } from '@/conversation/blocks/blockModule';
import { blockTexts } from '@/conversation/blocks/blockTexts';
import { dayPress, lookOf, spokenHeadlineOf, type AppointmentPart } from '@/conversation/blocks/calendar/appointmentParts';
import { dateOf, daysOfMonth, mondayIndex, monthTitle, spokenDate } from '@/time/calendar/calendarDates';

/** Den s aspoň jedním domluveným termínem je plný, jen s návrhy obrys, bez termínů bez kolečka. */
export function dayLook(parts: readonly AppointmentPart[]): SlotLookName | null {
  const looks = parts.map(lookOf);

  return looks.includes('agreed') ? 'agreed' : (looks[0] ?? null);
}

/** Čí barvu má kolečko dne: člověka prvního termínu se vzhledem dne; termín bez člověka žádnou. */
export const dayPerson = (parts: readonly AppointmentPart[], look: SlotLookName | null) => parts.find((part) => lookOf(part) === look)?.person_id;

/**
 * Měsíc (návrh 7f, „Jak vypadá listopad?“): mřížka dnů s plným kolečkem u domluvených dnů
 * a obrysem u návrhů, obojí v barvě člověka, pod ní věta. Čtečka přečte každý den se jmény
 * a časy, den bez termínů jako „nic v kalendáři“; prázdný měsíc jen jednou větou. Klepnutí na den s jedním termínem otevře jeho detail, na den s víc termíny ho ukáže Bára po hodinách (#606), den bez termínů nic.
 */
export const scheduleMonthBlock: BlockModule<'schedule_month'> = ({ month, appointments }, context) => {
  const days = daysOfMonth(month);
  const empty = appointments.length === 0;

  return {
    rows: [
      <MonthGrid
        key="month"
        title={monthTitle(month)}
        weekdays={weekdaysFromMonday}
        leadingBlanks={mondayIndex(days[0])}
        note={empty ? blockTexts.emptyMonth : blockTexts.monthNote}
        reader={empty ? 'note' : 'days'}
        days={days.map((day) => {
          const parts = appointments.filter((part) => dateOf(part.start) === day.date);
          const look = dayLook(parts);

          return {
            key: day.date,
            number: String(day.day),
            look,
            personId: dayPerson(parts, look),
            ...dayPress(context, day, parts),
            spoken: [spokenDate(day), ...(parts.length === 0 ? [blockTexts.emptyMonthDay] : parts.map(spokenHeadlineOf))].join(', '),
          };
        })}
      />,
    ],
  };
};
