import { expect, it } from 'vitest';

/** Zdrojáky aplikace mimo barevné tokeny, příběhy a testy (načte je Vitest při sestavení testu). */
const sources = import.meta.glob(['../../**/*.{ts,tsx}', '!./colors/**', '!../../**/*.test.ts', '!../../**/*.stories.tsx', '!./stories/**'], {
  query: '?raw',
  import: 'default',
  eager: true,
});

/**
 * Žár smí jen na výslovném seznamu míst (rozhodnutí zakladatele Q9): koule Báry a tlačítko
 * nahrávání. Kurzor v poli ani nic jiného Žár nebude; nové místo = nový záznam tady.
 */
const emberPlaces = ['../controls/iconButton/iconButtonKinds.ts'];

it('Žár je jen na výslovném seznamu míst', () => {
  const users = Object.entries(sources)
    .filter(([, source]) => /\bbara\.ember\b/.test(source))
    .map(([path]) => path);

  expect(users).toEqual(emberPlaces);
});
