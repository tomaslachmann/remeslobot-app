import { expect, it } from 'vitest';
import { mixHex } from './mix';

it('krycí barvy se míchají v sRGB a zůstanou krycí', () => {
  expect(mixHex('#ff0000', '#0000ff', 0.5)).toBe('#800080');
  expect(mixHex('#ff0000', '#0000ff', 0)).toBe('#ff0000');
  expect(mixHex('#ff0000', '#0000ff', 1)).toBe('#0000ff');
});

it('průhledná barva neobarví sousední (vynásobená průhlednost jako v prohlížeči)', () => {
  expect(mixHex('#ff000000', '#0000ff', 0.5)).toBe('#0000ff80');
  expect(mixHex('#ffffff00', '#ffffff00', 0.5)).toBe('#ffffff00');
});
