import { expect, it } from 'vitest';
import { peopleHues, peopleTones } from './people';
import { statusTones } from './status';

/** Odstíny lidí leží v rozsahu 200–355 (návrh 8a). */
const peopleRange = { from: 200, to: 355 };

it('odstíny lidí jsou chladné a leží v rozsahu z návrhu', () => {
  expect(Math.min(...peopleHues)).toBe(peopleRange.from);
  expect(Math.max(...peopleHues)).toBe(peopleRange.to);
  expect(peopleTones.map((tone) => tone.background.h)).toEqual([...peopleHues]);
  expect(peopleTones.map((tone) => tone.foreground.h)).toEqual([...peopleHues]);
});

it.each(Object.entries(statusTones))('odstín stavu %s leží mimo odstíny lidí, takže se s nimi neplete', (_status, tone) => {
  for (const hue of [tone.background.h, tone.foreground.h]) {
    expect(hue >= peopleRange.from && hue <= peopleRange.to, `odstín ${hue}° padá mezi lidi`).toBe(false);
  }
});
