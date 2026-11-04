import { expect, it } from 'vitest';

declare global {
  interface ImportMeta {
    glob(pattern: string[], options: { query: '?raw'; import: 'default'; eager: true }): Record<string, string>;
  }
}

/**
 * Zdrojáky aplikace a Storybooku mimo tokeny (tam Žár vzniká a paleta ho ukazuje) a testy.
 * Načte je Vitest při sestavení testu.
 */
const sources = import.meta.glob(['../../**/*.{ts,tsx}', '../../../.rnstorybook/*.{ts,tsx}', '!./**', '!../../**/*.test.ts'], {
  query: '?raw',
  import: 'default',
  eager: true,
});

/**
 * Výslovný seznam míst, kde smí být Žár: jen tam, kde je Bára přítomná (návrh 8a, 8b).
 * Rozhodnutí zakladatele k #424: „Jen výslovný seznam míst“. Nové místo (třeba čára „teď“)
 * se přidá sem s důvodem; kurzor v poli Žár nemá.
 */
const emberPlaces: Record<string, string> = {
  '../identity/orb/': 'koule Báry a její stavy',
  '../controls/iconButton/iconButtonKinds.ts': 'tlačítko nahrávání: Bára poslouchá (#423)',
};

/** Žár a barvy koule: `colors.bara`, `colors.orb`, tmavý Žár a jejich zdrojové objekty. */
const ember = /\bcolors\.(?:bara|orb)\b|\bemberDark\b|\b(?:baraColors|baraText|orbColors)\b/;

const outsidePlaces = Object.entries(sources).filter(([path]) => !Object.keys(emberPlaces).some((place) => path.startsWith(place)));

it('kontrola našla komponenty identity, stavů, obrazovek i Storybooku a vynechala jen povolená místa', () => {
  const paths = outsidePlaces.map(([path]) => path);

  expect(paths).toEqual(
    expect.arrayContaining(['../identity/presence/BaraPresence.tsx', '../status/badge/Badge.tsx', '../../home/HomeScreen.tsx', '../../../.rnstorybook/preview.tsx']),
  );
  expect(paths).not.toContain('../identity/orb/Orb.tsx');
  expect(Object.keys(sources)).toContain('../identity/orb/Orb.tsx');
});

/** Žár je jen na výslovně povolených místech, nikde jinde v komponentách ani obrazovkách. */
it.each(outsidePlaces)('%s nebere Žár ani barvy koule', (_path, source) => {
  expect(source).not.toMatch(ember);
});
