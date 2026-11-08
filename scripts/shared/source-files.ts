import { lstatSync, readFileSync, type Stats } from 'node:fs';
import { resolve } from 'node:path';

// Test v TypeScriptu: *.test.* nebo *.spec.* (i .mts/.cts) nebo cokoli ve složce __tests__.
export function isTypeScriptTest(path: string): boolean {
  return /(^|\/)__tests__\//.test(path) || /\.(test|spec)\.[cm]?tsx?$/i.test(path);
}

// Obsah souboru repa, nebo null, když na disku chybí (smazaný soubor, který je ještě v indexu)
// nebo to není obyčejný soubor (symbolický odkaz, podmodul).
export function readRepoFile(repo: string, path: string): string | null {
  let stat: Stats;
  try {
    stat = lstatSync(resolve(repo, path));
  } catch (error) {
    if ((error as NodeJS.ErrnoException).code === 'ENOENT') return null;
    throw error;
  }
  return stat.isFile() ? readFileSync(resolve(repo, path), 'utf8') : null;
}
