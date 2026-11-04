import { expect, it } from 'vitest';
import { progressAccessibilityValue, progressShare } from './progressKinds';

it.each([
  [45, 100, 0.45],
  [43400, 58530, 43400 / 58530],
  [0, 100, 0],
  [120, 100, 1],
  [-5, 100, 0],
  [5, 0, 0],
])('hotovo %i z %i je podíl %d', (done, total, share) => {
  expect(progressShare(done, total)).toBeCloseTo(share, 10);
});

it('čtečka dostane hotový podíl v procentech', () => {
  expect(progressAccessibilityValue(43400, 58530)).toEqual({ min: 0, max: 100, now: 74 });
  expect(progressAccessibilityValue(0, 0)).toEqual({ min: 0, max: 100, now: 0 });
});
