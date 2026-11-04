import { expect, it } from 'vitest';
import { buttonVariants } from '../../button/buttonVariants';
import { contrastRatio, minimumTextContrast } from './contrast';
import { textPairs, type TextPair } from './textPairs';

/**
 * Vypnuté tlačítko (#d6d6d6 s bílým textem, šedý text na #f7f7f7) kontrolu nemá: WCAG 1.4.3
 * neaktivní ovládací prvky z požadavku na kontrast vyjímá a návrh je tak kreslí.
 */
const buttonPairs: TextPair[] = Object.entries(buttonVariants).flatMap(([variant, looks]) =>
  (['idle', 'pressed'] as const).map((state) => ({
    name: `tlačítko ${variant} (${state})`,
    foreground: looks[state].label,
    background: looks[state].background,
  })),
);

it('výpočet kontrastu sedí s WCAG na krajních a známých hodnotách', () => {
  expect(contrastRatio('#000000', '#ffffff')).toBeCloseTo(21, 5);
  expect(contrastRatio('#ffffff', '#ffffff')).toBeCloseTo(1, 5);
  expect(contrastRatio('#717171', '#ffffff')).toBeCloseTo(4.88, 2);
  expect(contrastRatio('#ffffff', '#717171')).toBeCloseTo(4.88, 2);
});

it.each([...textPairs, ...buttonPairs].map((pair) => [pair.name, pair] as const))('%s má kontrast aspoň 4.5 : 1', (_name, pair) => {
  expect(contrastRatio(pair.foreground, pair.background)).toBeGreaterThanOrEqual(minimumTextContrast);
});

it('šedá je nejsvětlejší povolený text: světlejší šedá na papíru neprojde', () => {
  expect(contrastRatio('#9a9a9a', '#ffffff')).toBeLessThan(minimumTextContrast);
});
