import { DateRow } from '../../../ui/calendar/dateRow/DateRow';
import { calendarDay, clockSpan, dateOf, spokenDate, spokenRange } from './calendarDates';
import { dayTileOf } from './dayTile';

/** Časové okno: volno v kalendáři, jiný čas v návrhu. */
export type TimeWindow = { readonly start: string; readonly end: string };

/** Řádek okna: dlaždice dne a čas, čtečce den slovy a rozmezí větou. */
export function timeWindowRow({ start, end }: TimeWindow, today?: string) {
  const day = calendarDay(dateOf(start));

  return <DateRow key={start} {...dayTileOf(day, today)} spoken={`${spokenDate(day)}, ${spokenRange(start, end)}`} title={clockSpan(start, end)} />;
}
