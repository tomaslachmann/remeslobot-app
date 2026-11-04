import { expect, it } from 'vitest';
import { peopleHues, peopleTones } from './people';
import { statusTones } from './status';

/** Mezera mezi stavem a nejbližším člověkem z návrhu: Nevratné 25° a člověk 355° dělí 30°. */
const minimumHueGap = 30;

/** Vzdálenost dvou odstínů na barevném kruhu (0–180°): 355° a 25° dělí 30°, ne 330°. */
function hueDistance(from: number, to: number): number {
  const difference = Math.abs(from - to) % 360;

  return Math.min(difference, 360 - difference);
}

it('vzdálenost odstínů se měří na kruhu', () => {
  expect(hueDistance(355, 25)).toBe(30);
  expect(hueDistance(25, 355)).toBe(30);
  expect(hueDistance(358, 355)).toBe(3);
  expect(hueDistance(0, 180)).toBe(180);
});

it('odstíny lidí jsou chladné a leží v rozsahu z návrhu (200–355)', () => {
  expect(Math.min(...peopleHues)).toBe(200);
  expect(Math.max(...peopleHues)).toBe(355);
  expect(peopleTones.map((tone) => tone.background.h)).toEqual([...peopleHues]);
  expect(peopleTones.map((tone) => tone.foreground.h)).toEqual([...peopleHues]);
});

it.each(Object.entries(statusTones))('odstín stavu %s je od každého člověka aspoň 30°, takže se s lidmi neplete', (_status, tone) => {
  for (const hue of [tone.background.h, tone.foreground.h]) {
    const nearest = Math.min(...peopleHues.map((person) => hueDistance(hue, person)));

    expect(nearest, `odstín ${hue}° je jen ${nearest}° od člověka`).toBeGreaterThanOrEqual(minimumHueGap);
  }
});
