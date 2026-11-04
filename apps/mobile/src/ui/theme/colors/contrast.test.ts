import { expect, it } from 'vitest';
import { buttonTextPairs } from '../../controls/button/buttonTextPairs';
import { colors } from './colors';
import { contrastRatio, minimumTextContrast } from './contrast';
import { textPairs } from './textPairs';

it('výpočet kontrastu sedí s WCAG na krajních a známých hodnotách', () => {
  expect(contrastRatio('#000000', '#ffffff')).toBeCloseTo(21, 5);
  expect(contrastRatio('#ffffff', '#ffffff')).toBeCloseTo(1, 5);
  expect(contrastRatio('#717171', '#ffffff')).toBeCloseTo(4.88, 2);
  expect(contrastRatio('#ffffff', '#717171')).toBeCloseTo(4.88, 2);
});

it.each([...textPairs, ...buttonTextPairs].map((pair) => [pair.name, pair] as const))('%s má kontrast aspoň 4.5 : 1', (_name, pair) => {
  expect(contrastRatio(pair.foreground, pair.background)).toBeGreaterThanOrEqual(minimumTextContrast);
});

it('každá barva textu má aspoň jeden ověřený podklad', () => {
  const checked = new Set(textPairs.map((pair) => pair.foreground));

  for (const [name, text] of Object.entries(colors.text)) {
    expect(checked.has(text), `barva textu ${name} nemá podklad v textPairs`).toBe(true);
  }
});

it('šedá je nejsvětlejší povolený text: světlejší šedá na papíru neprojde', () => {
  expect(contrastRatio('#9a9a9a', '#ffffff')).toBeLessThan(minimumTextContrast);
});
