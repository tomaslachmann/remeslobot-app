import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { Failure } from '../red-main/decide.ts';

// Spadlé testy z failures.json ve složce (tests/ci/failures.php); bez souboru žádný test nespadl.
// Sdílí ho přehled chyb CI a revert červeného main.
export function readFailures(directory: string): Failure[] {
  const path = join(directory, 'failures.json');
  return existsSync(path) ? (JSON.parse(readFileSync(path, 'utf8')) as { failures: Failure[] }).failures : [];
}
