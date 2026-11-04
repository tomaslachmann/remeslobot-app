import { expect, it } from 'vitest';

declare global {
  interface ImportMeta {
    glob(pattern: string[], options: { query: '?raw'; import: 'default'; eager: true }): Record<string, string>;
  }
}

/**
 * Zdrojáky aplikace a Storybooku mimo samotné barevné tokeny a testy (načte je Vitest při
 * sestavení testu). Příběhy se kontrolují taky: ukazují tokeny, ne vlastní barvy.
 */
const sources = import.meta.glob(['../../**/*.{ts,tsx}', '../../../.rnstorybook/*.{ts,tsx}', '!./colors/**', '!../../**/*.test.ts'], {
  query: '?raw',
  import: 'default',
  eager: true,
});

/**
 * Literál barvy: řetězec `'#rrggbb'`, `'rgb(…)'`, `'hsl(…)'` nebo `'oklch(…)'` kdekoli, nebo
 * jakýkoli řetězec u klíče či vlastnosti končící na `color`/`Color` (`'orange'`, `"tomato"`).
 * Odkaz na ticket v komentáři (`#423`) v řetězci není, ten projde.
 */
const colorLiteral = /['"`]\s*(?:#[0-9a-f]{3,8}\b|(?:rgba?|hsla?|oklch)\()|\b\w*[cC]olor\s*[:=]\s*\{?\s*['"`]/i;

/** Barva textu: hodnota u `color` (styl i vlastnost indikátoru) a `placeholderTextColor`. */
const textColorUse = /\b(?:color|placeholderTextColor)\s*[:=]\s*\{?\s*([^\s,}]+)/g;

/**
 * Text, ikona a indikátor smí mít u `color` jen barvu z `colors.text`. Barva z registru vzhledu
 * (popisek tlačítka, popředí stavu a člověka) jde jen přes `textColorStyle(…)`, jehož parametr
 * je `TextColor` (nápověda pole přes `placeholderColorProps(…)`): okraj, výplň ani vypnutý text
 * tak neprojde ani přes lokální objekt.
 */
const allowedTextColor = /^colors\.text\.\w+$/;

it('kontrola našla zdrojáky komponent, obrazovek i Storybooku', () => {
  expect(Object.keys(sources)).toEqual(
    expect.arrayContaining(['../controls/button/Button.tsx', '../../consents/ConsentsScreen.tsx', '../../../.rnstorybook/preview.tsx']),
  );
});

it.each(Object.entries(sources))('%s nemá literál barvy, barvy bere z tokenů', (_path, source) => {
  expect(source).not.toMatch(colorLiteral);
});

it.each(Object.entries(sources))('%s barví text jen barvou textu', (_path, source) => {
  for (const [, value] of source.matchAll(textColorUse)) {
    expect(value).toMatch(allowedTextColor);
  }
});
