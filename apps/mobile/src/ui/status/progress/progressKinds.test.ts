import { expect, it } from 'vitest';
import { progressShare } from './progressKinds';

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
