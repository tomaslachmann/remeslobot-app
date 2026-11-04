import { dirname, join, normalize } from 'node:path/posix';
import { expect, it } from 'vitest';
import { emberPlaces } from './ember';

declare global {
  interface ImportMeta {
    glob(pattern: string[], options: { query: '?raw'; import: 'default'; eager: true }): Record<string, string>;
  }
}

/** Zdrojáky `apps/mobile/src` mimo testy (načte je Vitest při sestavení testu). */
const sources = import.meta.glob(['../../../**/*.{ts,tsx}', '!../../../**/*.test.{ts,tsx}'], {
  query: '?raw',
  import: 'default',
  eager: true,
});

/** Cesta vůči `src/` (`ui/identity/orb/OrbRing.tsx`) a zdroják bez komentářů. */
const files = Object.entries(sources).map(([key, source]) => ({
  path: normalize(join('ui/theme/colors', key)),
  code: source.replace(/\/\*[\s\S]*?\*\/|\/\/.*$/gm, ''),
}));

/**
 * Kdo smí které místo ze seznamu Žáru použít (rozhodnutí zakladatele Q9): koule jen ve
 * složce koule, tlačítko nahrávání jen v komponentě ikonového tlačítka. Nové místo = nový
 * záznam tady i v `emberPlaces`.
 */
const placeUsers: Record<keyof typeof emberPlaces, (path: string) => boolean> = {
  orb: (path) => path.startsWith('ui/identity/orb/'),
  recordButton: (path) => path === 'ui/controls/iconButton/IconButton.tsx',
};

const mayImportPlaces = (path: string) => Object.values(placeUsers).some((allowed) => allowed(path));

const inTheme = (path: string) => path.startsWith('ui/theme/');

/** Importy a re-exporty souboru: co se jmenuje a z jakého modulu (relativní cesta vyřešená vůči `src/`). */
function importsOf({ path, code }: { path: string; code: string }) {
  return [...code.matchAll(/\b(import|export)\s+([^;'"]*?)\s*from\s*['"]([^'"]+)['"]/g)].map(([, keyword, clause, specifier]) => ({
    keyword,
    clause,
    module: specifier.startsWith('.') ? normalize(join(dirname(path), specifier)).replace(/\/index$/, '') : specifier,
  }));
}

it('kontrola našla kouli, ikonové tlačítko i tokeny', () => {
  expect(files.map((file) => file.path)).toEqual(
    expect.arrayContaining(['ui/identity/orb/OrbRing.tsx', 'ui/controls/iconButton/IconButton.tsx', 'ui/theme/colors/ember.ts']),
  );
});

it('seznam míst v testu je týž jako v registru `emberPlaces`', () => {
  expect(Object.keys(placeUsers)).toEqual(Object.keys(emberPlaces));
});

it.each(files.map((file) => [file.path, file] as const))('%s bere Žár jen podle seznamu míst', (path, file) => {
  for (const { keyword, clause, module } of importsOf(file)) {
    if (module === 'ui/theme/colors/ember') {
      expect(inTheme(path), `modul ember importuje ${path}`).toBe(true);
    }
    if (keyword === 'import' && /\bemberPlaces\b/.test(clause)) {
      expect(mayImportPlaces(path), `emberPlaces importuje ${path}`).toBe(true);
    }
    if (keyword === 'import' && module === 'ui/theme' && /\*\s*as\b/.test(clause)) {
      expect(mayImportPlaces(path) || inTheme(path), `celý index tokenů importuje ${path}`).toBe(true);
    }
  }
  for (const [, place] of file.code.matchAll(/\bemberPlaces\.(\w+)/g)) {
    expect(placeUsers[place as keyof typeof placeUsers]?.(path) ?? false, `emberPlaces.${place} v ${path}`).toBe(true);
  }
});
