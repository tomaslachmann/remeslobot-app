import { expect, it } from 'vitest';
import { calendarDay, clockOf, daysBetween, daysOfMonth, dayTitle, mondayIndex, monthShortYear, monthTitle, spokenDate } from './calendarDates';

it('čas i den čte ze zápisu serveru v pásmu firmy, ne v pásmu telefonu', () => {
  expect(clockOf('2026-11-09T07:05:00+01:00')).toBe('7:05');
  expect(clockOf('2026-11-09T23:30:00+01:00')).toBe('23:30');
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
