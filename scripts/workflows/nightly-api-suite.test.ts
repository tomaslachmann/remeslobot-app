import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { parse } from 'yaml';

type Step = { uses?: string; with?: Record<string, unknown> };
type Workflow = {
  on: Record<string, unknown>;
  permissions?: Record<string, string>;
  jobs: Record<string, { if?: string; uses?: string; secrets?: unknown; permissions?: Record<string, string>; steps?: Step[] }>;
};

const read = (name: string): Workflow => parse(readFileSync(new URL(`../../.github/workflows/${name}`, import.meta.url), 'utf8')) as Workflow;
const nightly = read('nightly-api-suite.yml');
const ci = read('ci.yml');

test('noční běh jde plánem i ručně, jen nad main, a volá joby z ci.yml bez tajemství', () => {
  assert.deepEqual(Object.keys(nightly.on).sort(), ['schedule', 'workflow_dispatch']);
  assert.ok('workflow_call' in ci.on);
  assert.equal(nightly.jobs.suite?.uses, './.github/workflows/ci.yml');
  assert.equal(nightly.jobs.suite?.secrets, undefined);
  for (const job of Object.values(nightly.jobs)) assert.match(job.if ?? '', /github\.ref == 'refs\/heads\/main'/);
});

test('report běží i po jobu zrušeném časovým limitem', () => {
  assert.equal(nightly.jobs.report?.if, "${{ always() && github.ref == 'refs/heads/main' }}");
});

test('zápis do tiketů má jen job report', () => {
  assert.deepEqual(nightly.permissions, { contents: 'read' });
  assert.equal(nightly.jobs.suite?.permissions, undefined);
  assert.deepEqual(nightly.jobs.report?.permissions, { contents: 'read', issues: 'write' });
});

test('report stáhne artefakt jobu api i všech skupin Integration, každý pod vlastním jménem', () => {
  const inputs = (steps: Step[] | undefined, action: string) => steps?.find((step) => step.uses?.startsWith(action))?.with;
  const download = inputs(nightly.jobs.report?.steps, 'actions/download-artifact');
  const names = [ci.jobs.api, ci.jobs.integration].map((job) => String(inputs(job?.steps, 'actions/upload-artifact')?.name));
  assert.equal(download?.pattern, `${names[0]}*`);
  assert.equal(names[1], `${names[0]}-integration-\${{ matrix.group }}`);
  // Se slučováním do jedné složky by si failures.json přepisovaly.
  assert.equal(download?.['merge-multiple'], undefined);
});
