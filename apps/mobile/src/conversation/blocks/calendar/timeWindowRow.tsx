import { DateRow } from '@/ui/calendar/dateRow/DateRow';
import { calendarDay, clockSpan, dateOf, spokenDate, spokenRange } from '@/time/calendar/calendarDates';
import { dayTileOf } from '@/time/calendar/dayTile';

/** Časové okno volna v kalendáři. */
type TimeWindow = { readonly start: string; readonly end: string };

/** Řádek okna: dlaždice dne a čas, čtečce den slovy a rozmezí větou. */
export function timeWindowRow({ start, end }: TimeWindow, today: string | null) {
  const day = calendarDay(dateOf(start));

  return <DateRow key={start} {...dayTileOf(day, today)} spoken={[spokenDate(day), spokenRange(start, end)].join(', ')} title={clockSpan(start, end)} />;
}
