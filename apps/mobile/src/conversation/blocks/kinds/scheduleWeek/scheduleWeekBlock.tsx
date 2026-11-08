import { DateRow } from '@/ui/calendar/dateRow/DateRow';
import { WeekGrid } from '@/ui/calendar/week/WeekGrid';
import type { BlockModule } from '@/conversation/blocks/blockModule';
import { blockTexts } from '@/conversation/blocks/blockTexts';
import { labelledHeadlineOf, spokenHeadlineOf } from '@/conversation/blocks/calendar/appointmentParts';
import { dateOf, daysBetween, rangeTitle, spokenDate, spokenDays, weekdayShort } from '@/conversation/blocks/calendar/calendarDates';
import { dayTileOf } from '@/conversation/blocks/calendar/dayTile';
import { weekBars } from './weekBars';

/**
 * Týden (návrh 7f, „Co mám tenhle týden?“): obrázek týdne s pruhy termínů a pod ním dny, které
 * něco mají, se jmény a časy („Horáková 13:00“). Prázdný týden to řekne.
 * TODO(#602): barvy lidí a legenda se jmény; řádky dnů pod obrázkem je zatím nahrazují.
 * TODO(#602): hlavičku s rozsahem a ikonou návrh nemá; rozhodnout, jestli zůstane.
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
    header: { icon: 'calendar', title: rangeTitle(from, to), spoken: spokenDays(from, to) },
    ...(busy.length === 0 ? { text: { body: blockTexts.emptyWeek } } : {}),
    rows: [
      grid,
      ...busy.map(({ day, parts }) => (
        <DateRow key={day.date} {...dayTileOf(day, today)} spoken={[spokenDate(day), ...parts.map(spokenHeadlineOf)].join(', ')} title={parts.map(labelledHeadlineOf).join(', ')} />
      )),
    ],
  };
};
