import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { parse } from 'yaml';

// Placený běh s klíčem ve veřejném repu (#251): kdo ho smí spustit a kdo se dostane ke klíči.

type Step = { uses?: string; run?: string; env?: Record<string, string>; with?: Record<string, unknown> };
type Workflow = {
  on: Record<string, unknown>;
  permissions: Record<string, string>;
  env?: unknown;
  jobs: { record: { if: string; env?: unknown; steps: Step[] } };
};

const source = readFileSync(new URL('../../.github/workflows/record-realtime-events.yml', import.meta.url), 'utf8');
const workflow = parse(source) as Workflow;
const { record } = workflow.jobs;

test('nahrávání běží jen ručně, jen z main tohoto repa a s právem číst', () => {
  assert.deepEqual(Object.keys(workflow.on), ['workflow_dispatch']);
  assert.deepEqual(Object.keys(workflow.jobs), ['record']);
  assert.equal(record.if, "${{ github.repository == 'tomaslachmann/remeslobot-app' && github.ref == 'refs/heads/main' }}");
  assert.deepEqual(workflow.permissions, { contents: 'read' });
});

test('klíč dostane jen krok nahrávání', () => {
  assert.equal(source.match(/secrets\./g)?.length, 1);
  assert.equal(workflow.env ?? record.env, undefined);
  const withKey = record.steps.filter((step) => step.env !== undefined);
  assert.equal(withKey.length, 1);
  assert.deepEqual(withKey[0]!.env, { OPENAI_API_KEY: '${{ secrets.OPENAI_API_KEY }}' });
  assert.match(withKey[0]!.run ?? '', /recording\/main\.ts "\$RUNNER_TEMP\/realtime-events\.jsonl"/);
});

test('výsledek je artifact, do repa se nic nezapisuje', () => {
  const upload = record.steps.find((step) => step.uses?.startsWith('actions/upload-artifact@'));
  assert.equal(upload?.with?.path, '${{ runner.temp }}/realtime-events.jsonl');
  assert.equal(upload?.with?.['retention-days'], 1);
  assert.equal(record.steps.find((step) => step.uses?.startsWith('actions/checkout@'))?.with?.['persist-credentials'], false);
});
