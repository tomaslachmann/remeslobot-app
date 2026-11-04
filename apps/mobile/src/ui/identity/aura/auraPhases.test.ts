import { expect, it } from 'vitest';
import { auraPhaseAt, auraPhases } from './auraPhases';

/** Hraniční časy z pruhu 8c: minutu před hranicí platí předchozí fáze, na hranici už nová. */
it.each([
  [0, 0, 'night'],
  [5, 0, 'night'],
  [6, 59, 'night'],
  [7, 0, 'sunrise'],
  [9, 59, 'sunrise'],
  [10, 0, 'morning'],
  [12, 59, 'morning'],
  [13, 0, 'noon'],
  [17, 29, 'noon'],
  [17, 30, 'sunset'],
  [19, 29, 'sunset'],
  [19, 30, 'blueHour'],
  [21, 59, 'blueHour'],
  [22, 0, 'night'],
  [23, 59, 'night'],
])('v %i:%i je aura %s', (hour, minute, sky) => {
  expect(auraPhaseAt({ hour, minute }).sky).toBe(sky);
});

it('fází je šest a každá má svou oblohu i slovo', () => {
  expect(auraPhases.map((phase) => phase.word)).toEqual(['východ', 'ráno', 'poledne', 'západ', 'modrá hodina', 'noc']);
  expect(new Set(auraPhases.map((phase) => phase.sky)).size).toBe(6);
});

it.each([
  [24, 0],
  [-1, 0],
  [12, 60],
  [7.5, 0],
])('%i:%i není čas dne', (hour, minute) => {
  expect(() => auraPhaseAt({ hour, minute })).toThrow(RangeError);
});
