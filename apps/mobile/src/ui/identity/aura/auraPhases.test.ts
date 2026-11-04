import { describe, expect, it } from 'vitest';
import { auraAt } from './auraAt';
import { auraBlend, auraPhases } from './auraPhases';

/** Okamžik v den pruhu 8c (čas UTC, na pásmu tu nezáleží). */
const time = (hour: number, minute = 0) => Date.UTC(2026, 9, 15, hour, minute);

/** Den, který kreslí pruh 8c: východ v 7:00, západ v 17:30. */
const stripDay = { sunrise: time(7), noon: time(12, 15), sunset: time(17, 30) };

const blendAt = (hour: number, minute = 0) => {
  const blend = auraBlend(time(hour, minute), [stripDay]);

  return [blend.from.sky, blend.to.sky, Number(blend.mix.toFixed(3))];
};

describe('v den pruhu 8c má aura v hraničních časech čistou oblohu fáze', () => {
  it.each([
    [5, 0, 'night'],
    [7, 0, 'sunrise'],
    [10, 0, 'morning'],
    [13, 0, 'noon'],
    [17, 30, 'sunset'],
    [19, 30, 'blueHour'],
  ])('v %i:%i je čistá obloha %s', (hour, minute, sky) => {
    expect(blendAt(hour, minute)).toEqual([sky, expect.any(String), 0]);
  });

  it.each([
    [0, 0],
    [4, 59],
    [22, 0],
    [23, 59],
  ])('v %i:%i je čistá noc', (hour, minute) => {
    expect(blendAt(hour, minute)).toEqual(['night', 'night', 0]);
  });
});

it('mezi body se oblohy plynule prolínají', () => {
  expect(blendAt(8, 30)).toEqual(['sunrise', 'morning', 0.5]);
  expect(blendAt(6, 59)).toEqual(['night', 'sunrise', 0.992]);
  expect(blendAt(18, 30)).toEqual(['sunset', 'blueHour', 0.5]);
  expect(blendAt(21, 59)).toEqual(['blueHour', 'night', 0.993]);
});

it('fází je šest a body dne jdou po sobě', () => {
  expect(new Set(auraPhases.map((phase) => phase.sky)).size).toBe(6);
  const times = auraPhases.map((phase) => phase.at(stripDay));

  expect(times).toEqual([...times].sort((first, second) => first - second));
});

it('aura v Praze se řídí skutečným sluncem: v 18:00 je v zimě skoro modrá hodina, v létě den', () => {
  const winter = auraAt(new Date('2026-12-21T18:00:00+01:00'));
  const summer = auraAt(new Date('2026-06-21T18:00:00+02:00'));

  expect([winter.from.sky, winter.to.sky]).toEqual(['sunset', 'blueHour']);
  expect(winter.mix).toBeGreaterThan(0.9);
  expect([summer.from.sky, summer.to.sky]).toEqual(['noon', 'sunset']);
});
