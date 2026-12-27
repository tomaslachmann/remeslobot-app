import { existsSync } from 'node:fs';
import { join } from 'node:path';
import { readFailures } from '../ci/failures-file.ts';
import type { Failure } from '../red-main/decide.ts';

// Přehled chyb nočního běhu. Po pádu procesu PHP (OOM, kill) je JUnit prázdný a `failures.json`
// nese text chyby; tiket musí vzniknout i tak, proto `null` místo výjimky.
export function readOverview(directory: string): Failure[] | null {
  if (!existsSync(join(directory, 'failures.json'))) return null;
  try {
    const failures: unknown = readFailures(directory);
    return Array.isArray(failures) ? (failures as Failure[]) : null;
  } catch (error) {
    console.warn(`Přehled chyb nejde přečíst: ${String(error)}`);
    return null;
  }
}
