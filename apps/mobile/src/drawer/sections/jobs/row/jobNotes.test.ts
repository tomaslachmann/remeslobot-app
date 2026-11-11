import { expect, it } from 'vitest';
import { progressNote } from './jobNotes';

const progress = (nextAt: string) => ({ day: 1, days: 3, next_at: nextAt }) as Parameters<typeof progressNote>[0];

it('pokračování dnes a zítra slovem, i přes konec měsíce a roku a změnu času', () => {
  expect(progressNote(progress('2026-11-11T07:30:00+01:00'), '2026-11-11')[1]).toBe('dnes 7:30');
  expect(progressNote(progress('2026-11-12T07:30:00+01:00'), '2026-11-11')[1]).toBe('zítra 7:30');
  expect(progressNote(progress('2027-01-01T07:30:00+01:00'), '2026-12-31')[1]).toBe('zítra 7:30');
  expect(progressNote(progress('2026-10-26T07:30:00+01:00'), '2026-10-25')[1]).toBe('zítra 7:30');
});

it('další, minulé i vzdálené dny zkratkou dne a datem; bez dneška vždy datem', () => {
  expect(progressNote(progress('2026-11-12T07:30:00+01:00'), '2026-11-10')[1]).toBe('čt 12. 11. 7:30');
  expect(progressNote(progress('2026-11-10T07:30:00+01:00'), '2026-11-11')[1]).toBe('út 10. 11. 7:30');
  expect(progressNote(progress('2036-11-12T07:30:00+01:00'), '2026-11-11')[1]).toBe('st 12. 11. 7:30');
  expect(progressNote(progress('2026-11-12T07:30:00+01:00'), null)[1]).toBe('čt 12. 11. 7:30');
});
