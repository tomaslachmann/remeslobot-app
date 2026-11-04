import { expect, it } from 'vitest';
import { conicWedges } from './conicWedges';

const ring = ['#ff0000', '#00ff00', '#0000ff', '#000000'];

it('výseč má barvu přechodu ve svém středu a poslední navazuje zpět na první barvu', () => {
  const wedges = conicWedges(ring, 8);

  expect(wedges[0].fill).toBe('#bf4000');
  expect(wedges[2].fill).toBe('#00bf40');
  expect(wedges[7].fill).toBe('#bf0000');
});

it('výseče pokryjí celý kruh bez mezer', () => {
  const wedges = conicWedges(ring, 8);

  expect(wedges[0].from).toBe(0);
  expect(wedges.at(-1)?.to).toBe(360);
  wedges.slice(1).forEach((wedge, index) => expect(wedge.from).toBe(wedges[index].to));
});
