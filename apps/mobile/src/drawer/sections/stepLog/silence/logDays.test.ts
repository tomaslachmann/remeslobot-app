import { expect, it } from 'vitest';
import type { LoggedStep } from '../useSteps';
import { logDays } from './logDays';
import type { SilentDay } from './useSilentDays';

const step = (id: string, at: string, dayCount: number | null = 1): LoggedStep => ({ id, kind: 'did', at, command: null, command_outcome: null, proposal: null, room_id: null, message: null, undoable: false, dayCount });
const silent = (date: string): SilentDay => ({ date, considered: 2, silent: 1, decisions: [] });
const shape = (days: ReturnType<typeof logDays>) => days.map(({ date, count, steps, silence }) => [date, count, steps.map(({ id }) => id), silence?.date ?? null]);

it('mlčení dne patří ke krokům téhož dne; kroky zůstávají v pořadí ze serveru', () => {
  const days = logDays([step('s-3', '2026-11-09T15:00:00+01:00', 2), step('s-2', '2026-11-09T08:00:00+01:00', 2), step('s-1', '2026-11-05T08:00:00+01:00')], [silent('2026-11-09')], true);

  expect(shape(days)).toEqual([
    ['2026-11-09', 2, ['s-3', 's-2'], '2026-11-09'],
    ['2026-11-05', 1, ['s-1'], null],
  ]);
});

it('den, kdy parťák jen mlčel, má vlastní řádek mezi dny s kroky, bez počtu kroků', () => {
  const days = logDays([step('s-2', '2026-11-09T15:00:00+01:00'), step('s-1', '2026-11-05T08:00:00+01:00')], [silent('2026-11-10'), silent('2026-11-07')], true);

  expect(shape(days)).toEqual([
    ['2026-11-10', null, [], '2026-11-10'],
    ['2026-11-09', 1, ['s-2'], null],
    ['2026-11-07', null, [], '2026-11-07'],
    ['2026-11-05', 1, ['s-1'], null],
  ]);
});

it('dokud nejsou načtené všechny kroky, den s mlčením starší než nejstarší načtený krok počká', () => {
  const steps = [step('s-1', '2026-11-05T08:00:00+01:00')];
  const silence = [silent('2026-11-07'), silent('2026-11-05'), silent('2026-11-03')];

  expect(shape(logDays(steps, silence, false))).toEqual([
    ['2026-11-07', null, [], '2026-11-07'],
    ['2026-11-05', 1, ['s-1'], '2026-11-05'],
  ]);
  expect(shape(logDays(steps, silence, true)).map(([date]) => date)).toEqual(['2026-11-07', '2026-11-05', '2026-11-03']);
});

it('deník bez kroků ukáže dny s mlčením, až když je jisté, že žádné kroky nejsou', () => {
  expect(shape(logDays([], [silent('2026-11-07')], true))).toEqual([['2026-11-07', null, [], '2026-11-07']]);
  expect(logDays([], [silent('2026-11-07')], false)).toEqual([]);
});
