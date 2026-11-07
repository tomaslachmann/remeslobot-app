import { expect, it } from 'vitest';
import { calendarDay, clockOf, clockRange, daysBetween, daysOfMonth, dayTitle, mondayIndex, monthShortYear, monthTitle, rangeTitle, spokenDate, spokenDays, spokenRange } from './calendarDates';

it('čas i den čte ze zápisu serveru v pásmu firmy, ne v pásmu telefonu', () => {
  expect(clockOf('2026-11-09T07:05:00+01:00')).toBe('7:05');
  expect(clockOf('2026-11-09T23:30:00+01:00')).toBe('23:30');
});

it('rozmezí v jednom dni i přes půlnoc; čtečka řekne „od“ a „do“ a celý den konce', () => {
  expect(clockRange('2026-11-09T07:05:00+01:00', '2026-11-09T14:00:00+01:00')).toBe('7:05–14:00');
  expect(spokenRange('2026-11-09T07:05:00+01:00', '2026-11-09T14:00:00+01:00')).toBe('od 7:05 do 14:00');
  expect(spokenRange('2026-11-09T22:00:00+01:00', '2026-11-10T06:00:00+01:00')).toBe('od 22:00 do úterý 6:00');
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

it('dny přes konec měsíce a měsíc od prvního dne s pořadím od pondělí', () => {
  expect(daysBetween('2026-10-30', '2026-11-02').map((day) => day.date)).toEqual(['2026-10-30', '2026-10-31', '2026-11-01', '2026-11-02']);
  expect(daysOfMonth('2028-02')).toHaveLength(29);
  expect(mondayIndex(daysOfMonth('2026-11')[0])).toBe(6);
});
