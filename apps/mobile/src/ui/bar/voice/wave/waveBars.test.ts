import { expect, it } from 'vitest';
import { waveBars } from './waveBars';

it('v tichu sloupky klesnou všechny stejně nízko', () => {
  const silence = waveBars(0);

  expect(new Set(silence).size).toBe(1);
});

it('hlas sloupky zvedne: každý je výš než v tichu a hlasitější hlas víc', () => {
  const [silence, quiet, loud] = [waveBars(0), waveBars(0.3), waveBars(1)];

  silence.forEach((height, index) => {
    expect(quiet[index]).toBeGreaterThan(height);
    expect(loud[index]).toBeGreaterThan(quiet[index]);
  });
});

it('hlasitost mimo 0–1 sloupky nevyhodí z lišty ani nepropadne', () => {
  expect(waveBars(3)).toEqual(waveBars(1));
  expect(waveBars(-1)).toEqual(waveBars(0));
});
