import { weekdayShort, type CalendarDay } from './calendarDates';

/** Dlaždice dne v řádku bloku: zkratka dne nad číslem, dnešek firmy tmavý („PO 2“); s `null` žádný den dnešek není, všechny jsou šedé. */
export const dayTileOf = (day: CalendarDay, today: string | null) =>
  ({ when: day.date === today ? 'today' : 'earlier', tile: { label: weekdayShort(day).toUpperCase(), number: String(day.day) } }) as const;
