import { useState } from 'react';
import { MonthGrid } from '@/ui/calendar/month/MonthGrid';
import type { SlotLookName } from '@/ui/calendar/slotLook/slotLooks';
import { weekdaysFromMonday } from '@/time/weekdays';
import { calendarDetailTexts } from '@/calendar/detail/calendarDetailTexts';
import type { BlockContext, BlockModule } from '@/conversation/blocks/blockModule';
import { blockTexts } from '@/conversation/blocks/blockTexts';
import { DayAppointments } from '@/conversation/blocks/calendar/DayAppointments';
import { appointmentPress, lookOf, spokenHeadlineOf, type AppointmentPart } from '@/conversation/blocks/calendar/appointmentParts';
import { dateOf, daysOfMonth, mondayIndex, monthTitle, spokenDate } from '@/time/calendar/calendarDates';

/** Den s aspoň jedním domluveným termínem je plný, jen s návrhy obrys, bez termínů bez kolečka. */
export function dayLook(parts: readonly AppointmentPart[]): SlotLookName | null {
  const looks = parts.map(lookOf);

  return looks.includes('agreed') ? 'agreed' : (looks[0] ?? null);
}

/** Čí barvu má kolečko dne: člověka prvního termínu se vzhledem dne; termín bez člověka žádnou. */
export const dayPerson = (parts: readonly AppointmentPart[], look: SlotLookName | null) => parts.find((part) => lookOf(part) === look)?.person_id;

type Props = { month: string; appointments: readonly AppointmentPart[]; context: BlockContext };

/**
 * Mřížka měsíce s rozbalitelným dnem (#606, návrh B): den s jedním termínem otevře jeho detail, den s víc termíny
 * se vybere (tmavý kroužek) a jeho termíny a „Shrň mi den“ stojí pod mřížkou; klepnutí na jiný den seznam vymění,
 * na vybraný ho sbalí. Výběr je místní stav bloku.
 */
export function MonthDays({ month, appointments, context }: Props) {
  const [selected, setSelected] = useState<string | null>(null);
  const days = daysOfMonth(month);
  const empty = appointments.length === 0;
  const partsOf = (date: string) => appointments.filter((part) => dateOf(part.start) === date);
  const open = selected === null ? [] : partsOf(selected);

  return (
    <>
      <MonthGrid
        title={monthTitle(month)}
        weekdays={weekdaysFromMonday}
        leadingBlanks={mondayIndex(days[0])}
        note={empty ? blockTexts.emptyMonth : blockTexts.monthNote}
        reader={empty ? 'note' : 'days'}
        days={days.map((day) => {
          const parts = partsOf(day.date);
          const look = dayLook(parts);
          const [only, second] = parts;
          const multiple = second !== undefined;
          const press = only === undefined || multiple ? {} : appointmentPress(context.openDetail, only);

          return {
            key: day.date,
            number: String(day.day),
            look,
            personId: dayPerson(parts, look),
            ...press,
            ...(multiple
              ? {
                  onPress: () => setSelected((current) => (current === day.date ? null : day.date)),
                  selected: selected === day.date,
                  hint: selected === day.date ? calendarDetailTexts.hints.dayExpanded : calendarDetailTexts.hints.dayCollapsed,
                }
              : {}),
            spoken: [spokenDate(day), ...(parts.length === 0 ? [blockTexts.emptyMonthDay] : parts.map(spokenHeadlineOf))].join(', '),
          };
        })}
      />
      {selected === null || open.length < 2 ? null : <DayAppointments date={selected} parts={open} context={context} titled />}
    </>
  );
}

/**
 * Měsíc (návrh 7f, „Jak vypadá listopad?“): mřížka dnů s plným kolečkem u domluvených dnů
 * a obrysem u návrhů, obojí v barvě člověka, pod ní věta. Čtečka přečte každý den se jmény
 * a časy, den bez termínů jako „nic v kalendáři“; prázdný měsíc jen jednou větou. Klepnutí na den s jedním termínem otevře jeho detail,
 * na den s víc termíny ho rozbalí pod mřížkou (#606), den bez termínů nic.
 */
export const scheduleMonthBlock: BlockModule<'schedule_month'> = ({ month, appointments }, context) => ({
  rows: [<MonthDays key="month" month={month} appointments={appointments} context={context} />],
});
