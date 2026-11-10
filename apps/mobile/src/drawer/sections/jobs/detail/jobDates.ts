// TODO(#889): kalendářní pomůcky do sdíleného modulu mimo rozhovor.
import { calendarDay, dateOf, shortDate } from '@/conversation/blocks/calendar/calendarDates';

/**
 * Den okamžiku v čase firmy číslem („29. 10.“); z jiného roku, než je `year`, i s rokem
 * („29. 10. 2025“). Rozhodnutí zakladatele: „Rok jen když je jiný“.
 */
export function dayOf(instant: string, year: number): string {
  const day = calendarDay(dateOf(instant));

  return day.year === year ? shortDate(day) : `${shortDate(day)} ${day.year}`;
}

/** Dny, přes které návštěva trvala: jeden den, nebo rozsah („8. 11. – 9. 11.“); rok jako u `dayOf`. */
export const daysOf = (start: string, end: string, year: number) => (dateOf(start) === dateOf(end) ? dayOf(start, year) : `${dayOf(start, year)} – ${dayOf(end, year)}`);
