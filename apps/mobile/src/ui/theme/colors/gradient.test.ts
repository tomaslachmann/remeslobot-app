import { expect, it } from 'vitest';
import { gradientColorAt } from './gradient';

const fade = [
  { color: '#ff0000', at: 0 },
  { color: '#ffffff00', at: 0.5 },
];

/** Kruh jako u koule: barvy rovnoměrně dokola, první znovu na konci. */
const ring = ['#ff0000', '#00ff00', '#0000ff', '#000000', '#ff0000'].map((color, index) => ({ color, at: index / 4 }));

it('mezi body je přechod sousedních bodů, mimo body krajní barva', () => {
  expect(gradientColorAt(fade, 0.25)).toBe('#ff000080');
  expect(gradientColorAt(fade, 0.8)).toBe('#ffffff00');
  expect(gradientColorAt(fade, -0.1)).toBe('#ff0000');
});

it('uzavřený kruh začíná první barvou, v čtvrtinách má další a na konci navazuje na první', () => {
  expect(gradientColorAt(ring, 0)).toBe('#ff0000');
  expect(gradientColorAt(ring, 0.25)).toBe('#00ff00');
  expect(gradientColorAt(ring, 0.5)).toBe('#0000ff');
  expect(gradientColorAt(ring, 0.875)).toBe('#800000');
});
