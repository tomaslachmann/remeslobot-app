import { expect, it } from 'vitest';
import { colorAt, conicWedges } from './conicWedges';

const ring = ['#ff0000', '#00ff00', '#0000ff', '#000000'];

it('přechod začíná první barvou, v čtvrtinách má další barvy a na konci navazuje na první', () => {
  expect(colorAt(ring, 0)).toBe('#ff0000');
  expect(colorAt(ring, 0.25)).toBe('#00ff00');
  expect(colorAt(ring, 0.5)).toBe('#0000ff');
  expect(colorAt(ring, 0.875)).toBe('#800000');
});

it('výseče pokryjí celý kruh bez mezer', () => {
  const wedges = conicWedges(ring, 8);

  expect(wedges[0].from).toBe(0);
  expect(wedges.at(-1)?.to).toBe(360);
  wedges.slice(1).forEach((wedge, index) => expect(wedge.from).toBe(wedges[index].to));
});
