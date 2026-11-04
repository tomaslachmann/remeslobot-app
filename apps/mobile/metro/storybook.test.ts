import { expect, it } from 'vitest';
import { storybookOptions } from './storybook';

it.each([
  ['development', true],
  ['production', false],
  ['test', false],
  [undefined, false],
])('NODE_ENV %s → Storybook v balíčku: %s', (nodeEnv, enabled) => {
  expect(storybookOptions('/app', nodeEnv).enabled).toBe(enabled);
});

it('konfigurace Storybooku je v .rnstorybook projektu, s absolutní cestou kvůli vyřazení z produkce', () => {
  expect(storybookOptions('/repo/apps/mobile', 'production')).toEqual({
    enabled: false,
    configPath: '/repo/apps/mobile/.rnstorybook',
    liteMode: true,
  });
});
