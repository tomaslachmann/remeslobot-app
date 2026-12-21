import { DateRow } from '@/ui/calendar/dateRow/DateRow';
import type { LegendPerson } from '@/ui/calendar/legend/SlotLegend';
import type { SlotLookName } from '@/ui/calendar/slotLook/slotLooks';
import { WeekGrid } from '@/ui/calendar/week/WeekGrid';
import type { BlockModule } from '@/conversation/blocks/blockModule';
import { blockTexts } from '@/conversation/blocks/blockTexts';
import { ExpandableDayRow } from '@/conversation/blocks/calendar/ExpandableDayRow';
import { appointmentPress, customerOf, labelledHeadlineOf, lookOf, spokenHeadlineOf, type AppointmentPart } from '@/conversation/blocks/calendar/appointmentParts';
import { dateOf, daysBetween, rangeTitle, spokenDate, spokenDays, weekdayShort } from '@/time/calendar/calendarDates';
import { dayTileOf } from '@/time/calendar/dayTile';
import { weekBars } from './weekBars';

/**
 * Legenda týdne (návrh 7f): lidé týdne v pořadí, jak přijdou, se jménem, a „návrh“. Slovo
 * „domluveno“ jen tehdy, když nějaký domluvený termín nemá člověka (nebo starší blok lidi nenese):
 * jinak domluvené termíny řekne barva člověka.
 */
function legendOf(parts: readonly AppointmentPart[]): { readonly people: readonly LegendPerson[]; readonly looks: readonly SlotLookName[] } {
  const people = new Map<string, string>();
  for (const part of parts) {
    if (part.person_id !== undefined && !people.has(part.person_id)) {
      people.set(part.person_id, customerOf(part));
    }
  }
  const agreedWithoutPerson = people.size === 0 || parts.some((part) => part.person_id === undefined && lookOf(part) === 'agreed');

  return { people: Array.from(people, ([id, name]) => ({ id, name })), looks: agreedWithoutPerson ? ['agreed', 'proposed'] : ['proposed'] };
}

/**
 * Týden (návrh 7f, „Co mám tenhle týden?“): obrázek týdne s pruhy termínů v barvě člověka,
 * legenda se jmény a pod ní dny, které něco mají, se jmény a časy („Horáková 13:00“). Řádky
 * dnů, hlavička s rozsahem a sedm dnů zůstávají (rozhodnutí orchestrátora k #602): čtečka
 * z nich přečte, co obrázek ukazuje, a klepnutí na řádek dne s jedním termínem otevře jeho detail, den s víc termíny rozbalí pod sebou (#606). Prázdný týden to řekne.
 */
export const scheduleWeekBlock: BlockModule<'schedule_week'> = ({ from, to, appointments }, context) => {
  const { today } = context;
  const barOf = weekBars(appointments);
  const legend = legendOf(appointments);
  const days = daysBetween(from, to).map((day) => ({ day, parts: appointments.filter((part) => dateOf(part.start) === day.date) }));
  const grid = (
    <WeekGrid
      key="grid"
      legend={legend.looks}
      people={legend.people}
      days={days.map(({ day, parts }) => ({
        key: day.date,
        dayName: weekdayShort(day),
        dayNumber: String(day.day),
        today: day.date === today,
        bars: parts.map((part) => ({ ...barOf(part), personId: part.person_id })),
      }))}
    />
  );
  const busy = days.filter(({ parts }) => parts.length > 0);

  return {
    header: { icon: 'calendar', title: rangeTitle(from, to), spoken: spokenDays(from, to) },
    ...(busy.length === 0 ? { text: { body: blockTexts.emptyWeek } } : {}),
    rows: [
      grid,
      ...busy.map(({ day, parts }) =>
        parts.length > 1 ? (
          <ExpandableDayRow key={day.date} day={day} today={today} parts={parts} context={context} />
        ) : (
          <DateRow key={day.date} {...dayTileOf(day, today)} spoken={[spokenDate(day), ...parts.map(spokenHeadlineOf)].join(', ')} title={parts.map(labelledHeadlineOf).join(', ')} {...appointmentPress(context.openDetail, parts[0]!)} />
        ),
      ),
    ],
  };
};
