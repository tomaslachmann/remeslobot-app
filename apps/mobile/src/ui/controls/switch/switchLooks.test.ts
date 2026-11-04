import { expect, it } from 'vitest';
import { colors, shadows, switchSizes } from '../../theme';
import { switchLook, switchLooks } from './switchLooks';

it('zapnutý má inkoustovou dráhu a jezdec vpravo bez stínu', () => {
  expect(switchLook(true)).toBe(switchLooks.on);
  expect(switchLooks.on).toEqual({ track: colors.fill.ink, thumbSide: 'flex-end', thumbShadow: undefined });
});

it('vypnutý má světlou dráhu a jezdec vlevo se stínem z návrhu', () => {
  expect(switchLook(false)).toBe(switchLooks.off);
  expect(switchLooks.off).toEqual({ track: colors.fill.track, thumbSide: 'flex-start', thumbShadow: [shadows.thumb] });
  expect(shadows.thumb).toMatchObject({ offsetX: 0, offsetY: 1, blurRadius: 3 });
});

it('rozměry jsou z návrhu: dráha 51 × 31, jezdec 27 s odsazením 2 na všech stranách', () => {
  expect(switchSizes).toEqual({ width: 51, height: 31, padding: 2, thumb: 27 });
  expect(switchSizes.thumb + 2 * switchSizes.padding).toBe(switchSizes.height);
});
