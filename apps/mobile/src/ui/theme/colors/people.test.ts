import { expect, it } from 'vitest';
import { oklch, toHex } from './oklch';
import { peopleColors, peopleHues, personColor } from './people';

const ids = Array.from({ length: 60 }, (_, index) => `0192f0c1-7a3e-7000-8000-${String(index).padStart(12, '0')}`);

/** Barvu dostane člověk jednou a navždy (8a): změna přiřazení by lidi přebarvila, proto pevné hodnoty. */
it.each([
  ['0192f0c1-7a3e-7000-8000-000000000001', 355],
  ['0192f0c1-7a3e-7000-8000-000000000002', 325],
  ['0192f0c1-7a3e-7000-8000-000000000003', 295],
  ['0192f0c1-7a3e-7000-8000-000000000004', 325],
])('člověk %s má vždy odstín %i°', (id, hue) => {
  expect(personColor(id)).toBe(peopleColors[peopleHues.indexOf(hue as (typeof peopleHues)[number])]);
});

it('barvy se rozdělí mezi všech šest odstínů lidí', () => {
  const used = new Set(ids.map((id) => personColor(id).background));

  expect(used).toEqual(new Set(peopleColors.map((color) => color.background)));
});

it('převod z OKLCH sedí s CSS na známých barvách', () => {
  expect(toHex(oklch(1, 0, 0))).toBe('#ffffff');
  expect(toHex(oklch(0, 0, 0))).toBe('#000000');
  expect(toHex(oklch(0.6279554, 0.2576833, 29.2338851))).toBe('#ff0000');
  expect(toHex(oklch(0.5197, 0.1767, 142.5))).toBe('#008000');
});
