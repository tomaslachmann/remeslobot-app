import { existsSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { readResults, type Results } from '../ci/failures-file.ts';

// Sloučené přehledy chyb nočního běhu: každý job s testy má vlastní artefakt, tedy vlastní podsložku
// (api a skupiny Integration, #2555). `null` = žádný přehled není. Nečitelný přehled tiket nezastaví,
// složka se jen zapíše mezi nedoběhlé.
export function readOverviews(directory: string): Results | null {
  const artifacts = existsSync(directory) ? readdirSync(directory).sort() : [];
  const merged: Results = { failures: [], unfinished: [] };
  for (const artifact of artifacts) {
    try {
      const { failures, unfinished } = readResults(join(directory, artifact));
      merged.failures.push(...failures);
      merged.unfinished.push(...unfinished.map((name) => `${artifact}/${name}`));
    } catch (error) {
      console.warn(`Přehled chyb ${artifact} nejde přečíst: ${String(error)}`);
      merged.unfinished.push(artifact);
    }
  }
  return artifacts.length === 0 ? null : merged;
}
