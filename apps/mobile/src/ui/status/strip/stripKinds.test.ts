import { expect, it } from 'vitest';
import { colors, contrastRatio, minimumTextContrast } from '../../theme';
import { stripKinds } from './stripKinds';

it.each(Object.entries(stripKinds))('text proužku %s je čitelný na jeho podkladu', (_name, kind) => {
  expect(contrastRatio(colors.text.inkSoft, kind.background)).toBeGreaterThanOrEqual(minimumTextContrast);
});

it.each(Object.entries(stripKinds))('ikona proužku %s je čitelná na jeho podkladu', (_name, kind) => {
  expect(contrastRatio(kind.tint, kind.background)).toBeGreaterThanOrEqual(minimumTextContrast);
});

it('čtečka ohlásí jen upozornění (bez signálu), informace se jen přečte', () => {
  expect(Object.entries(stripKinds).filter(([, kind]) => kind.announce).map(([name]) => name)).toEqual(['warning']);
});
