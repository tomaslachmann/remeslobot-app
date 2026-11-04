import { expect, it } from 'vitest';
import { colors, contrastRatio, minimumTextContrast } from '../../theme';
import { stripKinds } from './stripKinds';

it.each(Object.entries(stripKinds))('text proužku %s je čitelný na jeho podkladu', (_name, kind) => {
  expect(contrastRatio(colors.text.inkSoft, kind.background)).toBeGreaterThanOrEqual(minimumTextContrast);
});
