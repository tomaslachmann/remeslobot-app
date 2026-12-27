import { must } from '../red-main/github.ts';
import { readOverview } from './overview.ts';
import { reportNightlyRun } from './report.ts';

// Použití: node scripts/nightly/main.ts <složka s failures.json>
// Prostředí: GH_TOKEN, RUN_URL, SUITE_RESULT (výsledek jobu se sadou) a GITHUB_REPOSITORY,
// GITHUB_RUN_ID, GITHUB_RUN_ATTEMPT z Actions.
function env(name: string): string {
  const value = process.env[name];
  if (!value) throw new Error(`Chybí proměnná ${name}.`);
  return value;
}

const result = env('SUITE_RESULT');
console.log(
  reportNightlyRun((args) => must('gh', ['api', ...args]), {
    repo: env('GITHUB_REPOSITORY'),
    url: env('RUN_URL'),
    runId: env('GITHUB_RUN_ID'),
    attempt: env('GITHUB_RUN_ATTEMPT'),
    result,
    failures: result === 'success' ? null : readOverview(process.argv[2] ?? '.'),
  }),
);
