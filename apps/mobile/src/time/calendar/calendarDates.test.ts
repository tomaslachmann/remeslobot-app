import { expect, it } from 'vitest';
import { appointmentSpan, calendarDay, clockOf, clockRange, clockSpan, datedSpan, dayBefore, daysApart, daysBetween, daysOfMonth, dayTitle, longDate, mondayIndex, monthShortYear, monthTitle, rangeTitle, spokenAppointmentRange, spokenDate, spokenDateOf, spokenDays, spokenRange } from './calendarDates';

it('čas i den čte ze zápisu serveru v pásmu firmy, ne v pásmu telefonu', () => {
  expect(clockOf('2026-11-09T07:05:00+01:00')).toBe('7:05');
  expect(clockOf('2026-11-09T23:30:00+01:00')).toBe('23:30');
});

it('rozmezí v jednom dni i přes půlnoc; čtečka řekne „od“ a „do“ a celý den konce', () => {
  expect(clockRange('2026-11-09T07:05:00+01:00', '2026-11-09T14:00:00+01:00')).toBe('7:05–14:00');
  expect(spokenRange('2026-11-09T07:05:00+01:00', '2026-11-09T14:00:00+01:00')).toBe('od 7:05 do 14:00');
  expect(spokenRange('2026-11-09T22:00:00+01:00', '2026-11-10T06:00:00+01:00')).toBe('od 22:00 do úterý 6:00');
});

it('termín přes víc dní má u konce celé datum, volné okno dál jen den', () => {
  const [start, end] = ['2026-11-11T08:00:00+01:00', '2026-11-20T15:00:00+01:00'];

  expect(appointmentSpan(start, end)).toBe('8:00 – pá 20. 11. 15:00');
  expect(spokenAppointmentRange(start, end)).toBe('od 8:00 do pátku 20. listopadu 15:00');
  expect(clockSpan(start, end)).toBe('8:00 – pá 15:00');
  expect(spokenRange(start, end)).toBe('od 8:00 do pátku 15:00');
});

it('termín v jednom dni je jen rozmezí a řádek návrhu přidá den začátku', () => {
  const [start, end] = ['2026-11-10T09:00:00+01:00', '2026-11-10T10:00:00+01:00'];

  expect(appointmentSpan(start, end)).toBe('9:00–10:00');
  expect(spokenAppointmentRange(start, end)).toBe('od 9:00 do 10:00');
  expect(datedSpan(start, appointmentSpan(start, end))).toBe('út 10. 11. · 9:00–10:00');
});

it('přechod na zimní čas: čas se čte ze zápisu firmy, jak ho server poslal, posun se nepřepočítává', () => {
  expect(clockRange('2026-10-25T01:30:00+02:00', '2026-10-25T04:00:00+01:00')).toBe('1:30–4:00');
  expect(spokenRange('2026-10-25T01:30:00+02:00', '2026-10-25T04:00:00+01:00')).toBe('od 1:30 do 4:00');
});

it('rozsah dnů v hlavičce přes konec měsíce', () => {
  expect(rangeTitle('2026-10-26', '2026-11-01')).toBe('26. 10. – 1. 11.');
});

it('rozsah dnů pro čtečku: po „od“ a „do“ jsou všechny dny v druhém pádě', () => {
  expect(spokenDays('2026-10-26', '2026-11-01')).toBe('od pondělí 26. října do neděle 1. listopadu');
  expect(spokenDays('2026-11-03', '2026-11-04')).toBe('od úterý 3. listopadu do středy 4. listopadu');
  expect(spokenDays('2026-11-05', '2026-11-06')).toBe('od čtvrtka 5. listopadu do pátku 6. listopadu');
  expect(spokenDays('2026-11-07', '2026-11-08')).toBe('od soboty 7. listopadu do neděle 8. listopadu');
  expect(spokenRange('2026-11-03T22:00:00+01:00', '2026-11-04T06:00:00+01:00')).toBe('od 22:00 do středy 6:00');
});

it('rozsah jednoho dne přečte čtečka jen jako ten den', () => {
  expect(spokenDays('2026-11-10', '2026-11-10')).toBe('úterý 10. listopadu');
});

it('datum slovy, nadpis dne, měsíc a krátký měsíc s rokem', () => {
  const day = calendarDay('2026-10-30');

  expect([spokenDate(day), dayTitle(day), monthTitle('2026-11'), monthShortYear(calendarDay('2025-06-03'))]).toEqual([
    'pátek 30. října',
    'Pátek 30. října',
    'Listopad 2026',
    'čer 25',
  ]);
});

it('den a měsíc slovem bez dne v týdnu, i první den měsíce', () => {
  expect([longDate(calendarDay('2026-11-06')), longDate(calendarDay('2027-01-01'))]).toEqual(['6. listopadu', '1. ledna']);
});

it('dny přes konec měsíce a měsíc od prvního dne s pořadím od pondělí', () => {
  expect(daysBetween('2026-10-30', '2026-11-02').map((day) => day.date)).toEqual(['2026-10-30', '2026-10-31', '2026-11-01', '2026-11-02']);
  expect(daysOfMonth('2028-02')).toHaveLength(29);
  expect(mondayIndex(daysOfMonth('2026-11')[0])).toBe(6);
});

it('rozdíl dnů přes konec měsíce, roku i změnu času, dopředu i dozadu', () => {
  expect([daysApart('2026-11-11', '2026-11-11'), daysApart('2026-11-11', '2026-11-12'), daysApart('2026-11-12', '2026-11-11')]).toEqual([0, 1, -1]);
  expect([daysApart('2026-10-24', '2026-10-26'), daysApart('2026-12-31', '2027-01-01'), daysApart('2026-01-01', '2028-01-01')]).toEqual([2, 1, 730]);
});

it('den před návratem je poslední den nepřítomnosti, i přes konec měsíce a roku; druhý pád po „do“', () => {
  expect(dayBefore('2026-11-07').date).toBe('2026-11-06');
  expect(dayBefore('2026-12-01').date).toBe('2026-11-30');
  expect(dayBefore('2027-01-01').date).toBe('2026-12-31');
  expect(spokenDateOf(dayBefore('2026-11-07'))).toBe('pátku 6. listopadu');
});
