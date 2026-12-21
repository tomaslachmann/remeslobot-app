import type { ReactElement } from 'react';
import { TimeSlot } from '@/ui/calendar/timeSlot/TimeSlot';
import { appointmentRow } from '@/conversation/blocks/calendar/appointmentRow';
import type { BlockContext, BlockModule, BlockSlots } from '@/conversation/blocks/blockModule';
import { blockTexts } from '@/conversation/blocks/blockTexts';
import { windowPress, type AppointmentPart } from '@/conversation/blocks/calendar/appointmentParts';
import { calendarDay, clockOf, dayTitle } from '@/time/calendar/calendarDates';

type FreeWindow = NonNullable<BlockSlots<'schedule_day'>['free']>[number];

/** Řádek dne a kdy začíná, ať termíny a mezery stojí v pořadí času. */
type DayRow = { readonly start: string; readonly row: ReactElement };

/** Termín s časem začátku, ať stojí v pořadí času mezi mezerami. */
const appointmentDayRow = (part: AppointmentPart, openDetail: BlockContext['openDetail']): DayRow => ({ start: part.start, row: appointmentRow(part, openDetail) });

/** Mezera mezi termíny („Volno do večera“): jen začátek a do kdy. */
function freeRow(window: FreeWindow, openDetail: BlockContext['openDetail']): DayRow {
  return {
    start: window.start,
    row: <TimeSlot key={`free:${window.start}`} start={clockOf(window.start)} title={blockTexts.freeUntil(window.extent, clockOf(window.end))} look="free" {...windowPress(openDetail, window)} />,
  };
}

/**
 * Den (návrh 7f, „Co mám zítra?“): nadpis dne s poznámkou „z kalendáře“ a termíny v pořadí
 * začátku, mezi nimi volno (`free`). Server mezery posílá, jen když kalendář zná všechny zdroje
 * a den ještě neskončil; starší blok je nemá. Den bez termínů to řekne. Ikona v hlavičce zůstává
 * (rozhodnutí orchestrátora k #602). Klepnutí na termín nebo mezeru otevře detail (#606).
 */
export const scheduleDayBlock: BlockModule<'schedule_day'> = ({ date, appointments, free = [] }, { openDetail }) => {
  const header = { icon: 'calendar', title: dayTitle(calendarDay(date)), note: blockTexts.fromCalendar } as const;
  const rows = [...appointments.map((part) => appointmentDayRow(part, openDetail)), ...free.map((window) => freeRow(window, openDetail))].sort((first, second) => Date.parse(first.start) - Date.parse(second.start));

  return {
    header,
    ...(appointments.length === 0 ? { text: { body: blockTexts.emptyDay } } : {}),
    ...(rows.length === 0 ? {} : { rows: rows.map(({ row }) => row) }),
  };
};
