import { readFailures } from '../ci/failures-file.ts';
import { must } from '../red-main/github.ts';
import { reportNightlyRun } from './report.ts';

// Použití: node scripts/nightly/main.ts <složka s failures.json>
// Prostředí: GH_TOKEN, GITHUB_REPOSITORY, RUN_URL a SUITE_RESULT (výsledek jobu se sadou).
function env(name: string): string {
  const value = process.env[name];
  if (!value) throw new Error(`Chybí proměnná ${name}.`);
  return value;
}

const green = env('SUITE_RESULT') === 'success';
console.log(
  reportNightlyRun((args) => must('gh', ['api', ...args]), {
    repo: env('GITHUB_REPOSITORY'),
    url: env('RUN_URL'),
    green,
    failures: green ? [] : readFailures(process.argv[2] ?? '.'),
  }),
);
