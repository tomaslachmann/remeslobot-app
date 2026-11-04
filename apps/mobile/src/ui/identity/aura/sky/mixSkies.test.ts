import { expect, it } from 'vitest';
import { fillColor } from '../../../theme/colors/roles';
import { mixSkies, skyColorAt } from './mixSkies';

const sky = (...stops: [string, number][]) => ({ stops: stops.map(([hex, at]) => ({ color: fillColor(hex), at })) });

const red = sky(['#ff0000', 0], ['#ffffff00', 0.5]);
const blue = sky(['#0000ff', 0], ['#0000ff', 0.25], ['#ffffff00', 1]);

it('barva oblohy mezi body je přechod sousedních bodů, mimo body krajní barva', () => {
  expect(skyColorAt(red, 0.25)).toBe('#ff000080');
  expect(skyColorAt(red, 0.8)).toBe('#ffffff00');
  expect(skyColorAt(blue, 0.1)).toBe('#0000ff');
});

it('smíchaná obloha má body obou oblohy a na krajích je jednou z nich', () => {
  expect(mixSkies(red, blue, 0.5).stops.map((stop) => stop.at)).toEqual([0, 0.25, 0.5, 1]);
  expect(mixSkies(red, blue, 0).stops.map((stop) => stop.color)).toEqual([0, 0.25, 0.5, 1].map((at) => skyColorAt(red, at)));
  expect(mixSkies(red, blue, 1).stops.map((stop) => stop.color)).toEqual([0, 0.25, 0.5, 1].map((at) => skyColorAt(blue, at)));
  expect(skyColorAt(mixSkies(red, blue, 0.5), 0)).toBe('#800080');
});
