import { DateRow } from '../../../ui/calendar/dateRow/DateRow';
import { calendarDay, clockSpan, dateOf, spokenDate, spokenRange } from './calendarDates';
import { dayTileOf } from './dayTile';

/** Časové okno: volno v kalendáři, jiný čas v návrhu. */
export type TimeWindow = { readonly start: string; readonly end: string };

/** Co řádek okna říká navíc, když je v kartě s jinými řádky: role pro čtečku, popisek nad časem a jiný zápis času. */
type WindowShown = { readonly role?: string; readonly caption?: string; readonly title?: string };

/** Řádek okna: dlaždice dne a čas, čtečce den slovy a rozmezí větou. */
export function timeWindowRow({ start, end }: TimeWindow, today: string | null, { role, caption, title = clockSpan(start, end) }: WindowShown = {}) {
  const day = calendarDay(dateOf(start));

  return <DateRow key={start} {...dayTileOf(day, today)} spoken={[role, spokenDate(day), spokenRange(start, end)].filter(Boolean).join(', ')} caption={caption} title={title} />;
}
