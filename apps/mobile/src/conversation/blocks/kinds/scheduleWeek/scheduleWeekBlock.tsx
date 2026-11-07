import { DateRow } from '../../../../ui/calendar/dateRow/DateRow';
import { WeekGrid } from '../../../../ui/calendar/week/WeekGrid';
import type { BlockModule } from '../../blockModule';
import { blockTexts } from '../../blockTexts';
import { labelledHeadlineOf } from '../../calendar/appointmentParts';
import { calendarDay, dateOf, daysBetween, shortDate, spokenDate, weekdayShort } from '../../calendar/calendarDates';
import { weekBars } from './weekBars';

/**
 * Týden (návrh 7f, „Co mám tenhle týden?“): obrázek týdne s pruhy termínů a pod ním dny, které
 * něco mají, se jmény a časy („Horáková 13:00“). Prázdný týden to řekne.
 */
export const scheduleWeekBlock: BlockModule<'schedule_week'> = ({ from, to, appointments }, { today }) => {
  const barOf = weekBars(appointments);
  const days = daysBetween(from, to).map((day) => ({ day, parts: appointments.filter((part) => dateOf(part.start) === day.date) }));
  const grid = (
    <WeekGrid
      key="grid"
      legend={['agreed', 'proposed']}
      days={days.map(({ day, parts }) => ({
        key: day.date,
        dayName: weekdayShort(day),
        dayNumber: String(day.day),
        today: day.date === today,
        bars: parts.map(barOf),
      }))}
    />
  );
  const busy = days.filter(({ parts }) => parts.length > 0);

  return {
    header: { icon: 'calendar', title: `${shortDate(calendarDay(from))} – ${shortDate(calendarDay(to))}` },
    ...(busy.length === 0 ? { text: { body: blockTexts.emptyWeek } } : {}),
    rows: [
      grid,
      ...busy.map(({ day, parts }) => (
        <DateRow
          key={day.date}
          when={day.date === today ? 'today' : 'earlier'}
          tile={{ label: weekdayShort(day).toUpperCase(), number: String(day.day) }}
          spokenDate={spokenDate(day)}
          title={parts.map(labelledHeadlineOf).join(', ')}
        />
      )),
    ],
  };
};
