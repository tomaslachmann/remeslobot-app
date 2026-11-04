import { test } from 'node:test';
import assert from 'node:assert/strict';
import { describe, DESCRIPTION_LIMIT, formatDuration, summary } from './report.ts';
import type { JobResult } from './run-job.ts';

const result = (overrides: Partial<JobResult>): JobResult => ({ job: 'api', outcome: 'success', durationMs: 252_000, logPath: '/tmp/api.log', ...overrides });
const log = '.ci-local/logs/abc1234/api.log';

test('čas v sekundách, od minuty v minutách a sekundách', () => {
  assert.deepEqual([formatDuration(4_400), formatDuration(60_000), formatDuration(252_000)], ['4 s', '1 min 00 s', '4 min 12 s']);
});

test('úspěch: verdikt a čas bez cesty k logu', () => {
  assert.equal(describe(result({}), log), 'Prošlo za 4 min 12 s (lokální CI)');
});

test('selhání: příčina a cesta k logu se vejdou do limitu GitHubu', () => {
  const short = describe(result({ outcome: 'failure', cause: 'krok „vendor/bin/pint --test“ skončil kódem 1' }), log);
  assert.equal(short, `Selhalo za 4 min 12 s (lokální CI): krok „vendor/bin/pint --test“ skončil kódem 1 · log ${log}`);
  const long = describe(result({ outcome: 'failure', cause: `krok „${'x'.repeat(300)}“ skončil kódem 1` }), log);
  assert.ok(long.length <= DESCRIPTION_LIMIT, long);
  assert.ok(long.endsWith(` · log ${log}`), 'cesta k logu zůstane celá');
  assert.match(long, /…/);
});

test('souhrn: řádek na job s výsledkem, časem, příčinou a logem', () => {
  const table = summary([result({}), result({ job: 'js', outcome: 'failure', durationMs: 5_000, cause: 'krok „pnpm test“ skončil kódem 1' })], () => log);
  const lines = table.split('\n');
  assert.equal(lines.length, 4);
  assert.match(lines[2]!, /^api\s+Prošlo\s+4 min 12 s\s+\.ci-local/);
  assert.match(lines[3]!, /^js\s+Selhalo\s+5 s\s+krok „pnpm test“ skončil kódem 1\s+\.ci-local/);
});
