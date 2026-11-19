import { appendFileSync, existsSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import type { Failure } from '../red-main/decide.ts';
import { failureSummary, type CheckOutput } from './failure-summary.ts';

// Použití: node scripts/ci/write-failure-summary.ts <složka>
// Složka nese failures.json (tests/ci/failures.php) a výstupy kontrol <jméno>.txt. Přehled jde
// do failures.md ve složce (artefakt běhu) a na Actions i do $GITHUB_STEP_SUMMARY.
const CHECKS = ['pint', 'phpstan'];

const directory = process.argv[2];
if (directory === undefined) {
  console.error('Chybí složka s výsledky.');
  process.exit(2);
}

const failuresPath = join(directory, 'failures.json');
const failures = existsSync(failuresPath) ? (JSON.parse(readFileSync(failuresPath, 'utf8')) as { failures: Failure[] }).failures : [];
const checks: CheckOutput[] = CHECKS.map((name) => {
  const path = join(directory, `${name}.txt`);
  return { name, output: existsSync(path) ? readFileSync(path, 'utf8') : '' };
});

const summary = failureSummary(failures, checks);
writeFileSync(join(directory, 'failures.md'), summary);
if (process.env.GITHUB_STEP_SUMMARY) appendFileSync(process.env.GITHUB_STEP_SUMMARY, summary);
console.log(summary || 'Žádná chyba k přehledu.');
