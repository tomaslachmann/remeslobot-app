import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { Failure } from '../red-main/decide.ts';

export interface Results {
  failures: Failure[];
  // Procesy testů, které skončily bez výsledku (zabité nebo přerušené limitem).
  unfinished: string[];
}

// Výsledky testů z failures.json ve složce (tests/ci/failures.php); bez souboru žádný test nespadl.
// Sdílí je přehled chyb CI, revert červeného main a tiket nočního běhu.
export function readResults(directory: string): Results {
  const path = join(directory, 'failures.json');
  return existsSync(path) ? (JSON.parse(readFileSync(path, 'utf8')) as Results) : { failures: [], unfinished: [] };
}
