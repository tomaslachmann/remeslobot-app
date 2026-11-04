import { expect, it } from 'vitest';
import { gradientColorAt } from './gradient';
import { fillColor } from './roles';
import { mixSkies } from './skyMix';

const sky = (...stops: [string, number][]) => ({ stops: stops.map(([hex, at]) => ({ color: fillColor(hex), at })) });

const red = sky(['#ff0000', 0], ['#ffffff00', 0.5]);
const blue = sky(['#0000ff', 0], ['#0000ff', 0.25], ['#ffffff00', 1]);
const places = [0, 0.25, 0.5, 1];

it('smíchaná obloha má body obou oblohy a na krajích je jednou z nich', () => {
  expect(mixSkies(red, blue, 0.5).stops.map((stop) => stop.at)).toEqual(places);
  expect(mixSkies(red, blue, 0).stops.map((stop) => stop.color)).toEqual(places.map((at) => gradientColorAt(red.stops, at)));
  expect(mixSkies(red, blue, 1).stops.map((stop) => stop.color)).toEqual(places.map((at) => gradientColorAt(blue.stops, at)));
  expect(gradientColorAt(mixSkies(red, blue, 0.5).stops, 0)).toBe('#800080');
});
