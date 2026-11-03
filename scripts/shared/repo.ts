import { execFileSync } from 'node:child_process';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

// Kořen repa: z argumentu (testy pouští kontrolu nad dočasným repem), jinak nadřazená složka scripts/.
export function repoRoot(argument: string | undefined): string {
  return resolve(argument ?? fileURLToPath(new URL('../..', import.meta.url)));
}

// Cesty z `git ls-files` (bez duplicit); argumenty určují, které soubory a složky.
export function gitFiles(repo: string, args: string[]): string[] {
  const output = execFileSync('git', ['ls-files', '-z', ...args], { cwd: repo, encoding: 'utf8' });
  return [...new Set(output.split('\0'))].filter(Boolean);
}

// Vypíše nálezy kontroly a nastaví návratový kód; bez nálezů vypíše, co platí.
export function report(problems: string[], success: string): void {
  for (const problem of problems) console.error(problem);
  if (problems.length) process.exitCode = 1;
  else console.log(success);
}
