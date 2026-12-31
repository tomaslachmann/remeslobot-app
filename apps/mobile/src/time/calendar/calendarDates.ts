/**
 * Data a časy kalendáře česky, pro bloky rozhovoru i šuplík. Server posílá dny `YYYY-MM-DD` a časy ISO 8601 s posunem
 * pásma firmy (`2026-11-09T13:00:00+01:00`): hodina a den se čtou přímo ze zápisu, takže blok
 * ukáže čas firmy, ne telefonu. Jde o strukturovaný zápis, ne o přirozený jazyk.
 */

import { weekdaysShort } from '@/time/weekdays';

const weekdays = ['neděle', 'pondělí', 'úterý', 'středa', 'čtvrtek', 'pátek', 'sobota'] as const;
/** Dny v druhém pádě, po „od“ a „do“. */
const weekdaysOf = ['neděle', 'pondělí', 'úterý', 'středy', 'čtvrtka', 'pátku', 'soboty'] as const;
const monthsOf = ['ledna', 'února', 'března', 'dubna', 'května', 'června', 'července', 'srpna', 'září', 'října', 'listopadu', 'prosince'] as const;
const months = ['Leden', 'Únor', 'Březen', 'Duben', 'Květen', 'Červen', 'Červenec', 'Srpen', 'Září', 'Říjen', 'Listopad', 'Prosinec'] as const;
const monthsShort = ['led', 'úno', 'bře', 'dub', 'kvě', 'čer', 'čvc', 'srp', 'zář', 'říj', 'lis', 'pro'] as const;

/** Den firmy rozložený na části; `weekday` je 0 neděle až 6 sobota. */
export type CalendarDay = { readonly date: string; readonly year: number; readonly month: number; readonly day: number; readonly weekday: number };

const DAY = 24 * 60 * 60 * 1000;

/** Den `YYYY-MM-DD` po částech (den v týdnu přes UTC, ať ho neposune pásmo telefonu). */
export function calendarDay(date: string): CalendarDay {
  const [year, month, day] = date.split('-').map(Number);

  return { date, year, month, day, weekday: new Date(Date.UTC(year, month - 1, day)).getUTCDay() };
}

/** Půlnoc dne v UTC, ať rozdíl dnů neposune pásmo telefonu ani změna času. */
function utcMidnight(date: string): number {
  const { year, month, day } = calendarDay(date);

  return Date.UTC(year, month - 1, day);
}

/** Kolik dní je `to` po `from` (zítra 1, včera −1), bez vyrábění dnů mezi nimi. */
export const daysApart = (from: string, to: string) => Math.round((utcMidnight(to) - utcMidnight(from)) / DAY);

/** Den před `date` (den před návratem je poslední den nepřítomnosti). */
export const dayBefore = (date: string): CalendarDay => calendarDay(new Date(utcMidnight(date) - DAY).toISOString().slice(0, 10));

/** Dny od `from` do `to` včetně. */
export function daysBetween(from: string, to: string): readonly CalendarDay[] {
  const first = utcMidnight(from);

  return Array.from({ length: Math.max(daysApart(from, to) + 1, 0) }, (_, index) => calendarDay(new Date(first + index * DAY).toISOString().slice(0, 10)));
}

/** Den a měsíc slovem („6. listopadu“), stejně pro oko i čtečku. */
export const longDate = ({ day, month }: Pick<CalendarDay, 'day' | 'month'>) => `${day}. ${monthsOf[month - 1]}`;

const dateIn =
  (names: readonly string[]) =>
  (day: CalendarDay) =>
    `${names[day.weekday]} ${longDate(day)}`;

/** Datum slovy pro čtečku („pátek 30. října“). */
export const spokenDate = dateIn(weekdays);

const spokenDateOf = dateIn(weekdaysOf);

/** Den v druhém pádě a datum číslem po „do“ a „od“ („pátku 6. 11.“), jak je píše návrh. */
export const shortDateOf = (day: CalendarDay) => `${weekdaysOf[day.weekday]} ${shortDate(day)}`;

/** Rozsah dnů slovy pro čtečku („od pondělí 26. října do neděle 1. listopadu“); jeden den jen jako ten den. */
export const spokenDays = (from: string, to: string) => (from === to ? spokenDate(calendarDay(from)) : `od ${spokenDateOf(calendarDay(from))} do ${spokenDateOf(calendarDay(to))}`);

/** Nadpis dne („Pátek 30. října“). */
export const dayTitle = (day: CalendarDay) => capitalized(spokenDate(day));

/** Den a měsíc číslem („29. 10.“). */
export const shortDate = ({ day, month }: CalendarDay) => `${day}. ${month}.`;

/** Rozsah dnů v hlavičce bloku („29. 10. – 4. 11.“). */
export const rangeTitle = (from: string, to: string) => `${shortDate(calendarDay(from))} – ${shortDate(calendarDay(to))}`;

/** Zkratka dne („pá“). */
export const weekdayShort = ({ weekday }: CalendarDay) => weekdaysShort[weekday];

/** Měsíc a rok krátce pod číslem dne návštěvy („říj 26“). */
export const monthShortYear = ({ month, year }: CalendarDay) => `${monthsShort[month - 1]} ${String(year).slice(2)}`;

/** Nadpis měsíce z `YYYY-MM` („Listopad 2026“). */
export function monthTitle(month: string): string {
  const [year, number] = month.split('-').map(Number);

  return `${months[number - 1]} ${year}`;
}

/** Dny měsíce `YYYY-MM` od prvního. */
export function daysOfMonth(month: string): readonly CalendarDay[] {
  const [year, number] = month.split('-').map(Number);
  const last = new Date(Date.UTC(year, number, 0)).getUTCDate();

  return daysBetween(`${month}-01`, `${month}-${String(last).padStart(2, '0')}`);
}

/** Pořadí dne v týdnu od pondělí (pondělí 0, neděle 6). */
export const mondayIndex = ({ weekday }: CalendarDay) => (weekday + 6) % 7;

/** Den firmy, ve kterém okamžik je („2026-11-09“). */
export const dateOf = (instant: string) => instant.slice(0, 10);

/** Hodiny a minuty okamžiku v čase firmy („13:00“, „7:30“). */
export const clockOf = (instant: string) => clockFromTime(instant.slice(11, 16));

/** Hodiny a minuty z času dne bez data („08:00“ je „8:00“), jak je píše API u pracovní doby. */
export const clockFromTime = (time: string) => `${Number(time.slice(0, 2))}${time.slice(2, 5)}`;

/** Minuta dne okamžiku v čase firmy (13:00 = 780). */
export const minuteOf = (instant: string) => Number(instant.slice(11, 13)) * 60 + Number(instant.slice(14, 16));

/** Rozmezí časů v jednom dni, jak ho návrh píše („8:00–10:30“). */
export const clockRange = (start: string, end: string) => `${clockOf(start)}–${clockOf(end)}`;

/** Rozmezí časů; přes půlnoc i se dnem konce („16:00 – út 8:00“). */
export const clockSpan = (start: string, end: string) =>
  dateOf(end) === dateOf(start) ? clockRange(start, end) : `${clockOf(start)} – ${weekdayShort(calendarDay(dateOf(end)))} ${clockOf(end)}`;

/** Rozmezí, jak ho řekne čtečka; přes půlnoc i se dnem konce („od 16:00 do úterý 8:00“). */
export function spokenRange(start: string, end: string): string {
  const endDay = dateOf(end) === dateOf(start) ? '' : `${weekdaysOf[calendarDay(dateOf(end)).weekday]} `;

  return `od ${clockOf(start)} do ${endDay}${clockOf(end)}`;
}

/** Rozmezí termínu, který může trvat i týdny; v jiný den má konec celé datum („8:00 – pá 20. 11. 15:00“). */
export function appointmentSpan(start: string, end: string): string {
  if (dateOf(end) === dateOf(start)) return clockRange(start, end);
  const endDay = calendarDay(dateOf(end));

  return `${clockOf(start)} – ${weekdayShort(endDay)} ${shortDate(endDay)} ${clockOf(end)}`;
}

/** Rozmezí termínu, jak ho řekne čtečka; v jiný den s celým datem konce („od 8:00 do pátku 20. listopadu 15:00“). */
export const spokenAppointmentRange = (start: string, end: string) =>
  dateOf(end) === dateOf(start) ? spokenRange(start, end) : `od ${clockOf(start)} do ${spokenDateOf(calendarDay(dateOf(end)))} ${clockOf(end)}`;

/** Den začátku před rozmezím, jeden řádek karty návrhu („út 10. 11. · 9:00–10:00“). */
export function datedSpan(start: string, span: string): string {
  const day = calendarDay(dateOf(start));

  return `${weekdayShort(day)} ${shortDate(day)} · ${span}`;
}

export function capitalized(text: string): string {
  return text.charAt(0).toUpperCase() + text.slice(1);
}
