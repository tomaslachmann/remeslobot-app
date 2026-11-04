import { expect, it } from 'vitest';

declare global {
  interface ImportMeta {
    glob(pattern: string[], options: { query: '?raw'; import: 'default'; eager: true }): Record<string, string>;
  }
}

/**
 * Zdrojáky aplikace a Storybooku mimo kouli Báry, tokeny (tam Žár vzniká a paleta ho ukazuje)
 * a testy. Načte je Vitest při sestavení testu.
 */
const sources = import.meta.glob(['../../../**/*.{ts,tsx}', '../../../../.rnstorybook/*.{ts,tsx}', '!./**', '!../../theme/**', '!../../../**/*.test.ts'], {
  query: '?raw',
  import: 'default',
  eager: true,
});

/** Žár a barvy koule: `colors.bara`, `colors.orb`, tmavý Žár a jejich zdrojové objekty. */
const ember = /\bcolors\.(?:bara|orb)\b|\bemberDark\b|\b(?:baraColors|baraText|orbColors)\b/;

it('kontrola našla komponenty identity, stavů, obrazovek i Storybooku', () => {
  expect(Object.keys(sources)).toEqual(
    expect.arrayContaining(['../presence/BaraPresence.tsx', '../../status/badge/Badge.tsx', '../../../home/HomeScreen.tsx', '../../../../.rnstorybook/preview.tsx']),
  );
  expect(Object.keys(sources)).not.toContain('./Orb.tsx');
});

/** Žár je jen v kouli a jejích stavech (návrh 8a, 8b; #424): nikde jinde v komponentách. */
it.each(Object.entries(sources))('%s nebere Žár ani barvy koule', (_path, source) => {
  expect(source).not.toMatch(ember);
});
