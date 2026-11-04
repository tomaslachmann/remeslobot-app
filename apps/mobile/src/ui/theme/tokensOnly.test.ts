import { expect, it } from 'vitest';

declare global {
  interface ImportMeta {
    glob(pattern: string[], options: { query: '?raw'; import: 'default'; eager: true }): Record<string, string>;
  }
}

/** Zdrojáky komponent v `src/ui` mimo tokeny, příběhy a testy (načte je Vitest při sestavení testu). */
const components = import.meta.glob(['../**/*.{ts,tsx}', '!./**', '!../**/*.stories.tsx', '!../**/*.test.ts'], {
  query: '?raw',
  import: 'default',
  eager: true,
});

/**
 * Literál barvy v řetězci: `'#rrggbb'`, `'rgb(…)'`, `'hsl(…)'`, `'oklch(…)'` nebo pojmenovaná
 * barva. Odkaz na ticket v komentáři (`#423`) v řetězci není, ten projde.
 */
const colorLiteral = /['"`]\s*(?:#[0-9a-f]{3,8}\b|(?:rgba?|hsla?|oklch)\(|(?:white|black|red|green|blue|gray|grey)\s*['"`])/i;

it('komponenty v src/ui našly soubory ke kontrole', () => {
  expect(Object.keys(components)).toContain('../button/Button.tsx');
});

it.each(Object.entries(components))('%s nemá literál barvy, barvy bere z tokenů', (_path, source) => {
  expect(source).not.toMatch(colorLiteral);
});
