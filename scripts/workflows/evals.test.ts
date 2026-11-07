import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { chmodSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { delimiter, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parse } from 'yaml';

// Napojení vstupu `cases` z evals.yml na `evals:run` (#450): chyba by tiše pustila celou placenou
// sadu. Skutečný řádek `run` a `env` běží v `bash -e` jako v Actions, jen místo `php` je stub,
// který vypíše své argumenty. Prostředí se nedědí, takže model ani klíč se ke kroku nedostanou.

type Env = Record<string, string>;
type Step = { run?: string; env?: Env };
type Workflow = {
  on: { workflow_dispatch: { inputs: Record<string, { default?: string }> } };
  jobs: { evals: { env?: Env; steps: Step[] } };
};

const evalsYml = fileURLToPath(new URL('../../.github/workflows/evals.yml', import.meta.url));
const workflow = parse(readFileSync(evalsYml, 'utf8')) as Workflow;
const job = workflow.jobs.evals;
const EXPRESSION = /\$\{\{\s*(.*?)\s*\}\}/g;
const INPUT = /^inputs\.(\w+)(?:\s*\|\|\s*'(.*)')?$/;

function evalsStep(): Step & { run: string } {
  const steps = job.steps.filter((step) => step.run?.includes('evals:run'));
  assert.equal(steps.length, 1, 'evals:run má pouštět právě jeden krok');
  return steps[0] as Step & { run: string };
}

// Hodnoty dostanou jen deklarované vstupy, nedeklarovaný je v Actions prázdný. Neznámý výraz je chyba.
function resolved(env: Env | undefined, inputs: Env): Env {
  const value = (_match: string, expression: string) => {
    if (expression.startsWith('secrets.')) return '';
    const [, name, fallback] = INPUT.exec(expression) ?? [];
    if (name === undefined) throw new Error(`Neznámý výraz: ${expression}`);
    return inputs[name] || (fallback ?? '');
  };
  return Object.fromEntries(Object.entries(env ?? {}).map(([key, text]) => [key, String(text).replace(EXPRESSION, value)]));
}

// Argumenty `php` z kroku eval sady při ručním běhu se vstupem `cases`.
function phpArguments(t: TestContext, cases: string, overrides: Env = {}): string[] {
  const directory = mkdtempSync(join(tmpdir(), 'evals-workflow-'));
  t.after(() => rmSync(directory, { recursive: true, force: true }));
  const php = join(directory, 'php');
  writeFileSync(php, `#!/bin/sh\nprintf '%s\\0' "$@"\n`);
  chmodSync(php, 0o755);

  const inputs = Object.fromEntries(
    Object.entries(workflow.on.workflow_dispatch.inputs).map(([name, input]) => [name, name === 'cases' ? cases : (overrides[name] ?? input.default ?? '')]),
  );
  const step = evalsStep();
  const result = spawnSync('bash', ['-e', '-c', step.run], {
    cwd: directory,
    encoding: 'utf8',
    env: {
      ...resolved(job.env, inputs),
      ...resolved(step.env, inputs),
      GITHUB_STEP_SUMMARY: '/dev/null',
      PATH: `${directory}${delimiter}${process.env.PATH ?? ''}`,
    },
  });
  assert.equal(result.status, 0, result.stderr);
  return result.stdout.split('\0').slice(0, -1);
}

// Co vstup přidal proti běhu s prázdným vstupem.
function addedBy(t: TestContext, cases: string): string[] {
  const all = phpArguments(t, '');
  return phpArguments(t, cases).filter((argument) => !all.includes(argument));
}

// Co přidaly vstupy `overrides` proti běhu s výchozími vstupy.
function addedByInputs(t: TestContext, overrides: Env): string[] {
  const all = phpArguments(t, '');
  return phpArguments(t, '', overrides).filter((argument) => !all.includes(argument));
}

test('vstup s jedním případem předá právě jeden argument --case', (t) => {
  assert.deepEqual(addedBy(t, 'b'), ['--case=b']);
});

test('prázdný vstup argument --case nepředá, běží všechny případy', (t) => {
  const argv = phpArguments(t, '');
  assert.deepEqual(argv.slice(0, 2), ['artisan', 'evals:run']);
  assert.deepEqual(argv.filter((argument) => argument.startsWith('--case')), []);
});

test('mezera ve vstupu nepřidá další volbu, celý vstup zůstane jedním argumentem', (t) => {
  assert.deepEqual(addedBy(t, 'b --path=/etc'), ['--case=b --path=/etc']);
});

test('výběr variant věty ze vstupu dojde do prostředí kroku', () => {
  assert.equal(resolved(evalsStep().env, { sentence_variants: 'a,b' }).EVAL_SENTENCE_VARIANTS, 'a,b');
  assert.equal(resolved(evalsStep().env, {}).EVAL_SENTENCE_VARIANTS, '');
});

test('model věty ze vstupů dojde do prostředí kroku a prázdný vstup nechá konfiguraci aplikace', () => {
  const env = resolved(evalsStep().env, { sentence_model: 'claude-sonnet-5-5', sentence_thinking: 'adaptive', sentence_effort: 'low' });
  assert.equal(env.AI_CHANGE_SENTENCE_MODEL, 'claude-sonnet-5-5');
  assert.equal(env.AI_CHANGE_SENTENCE_THINKING, 'adaptive');
  assert.equal(env.AI_CHANGE_SENTENCE_EFFORT, 'low');
  assert.equal(resolved(evalsStep().env, {}).AI_CHANGE_SENTENCE_MODEL, '');
});

// Soudce Sol (#566): export posudků jen se vstupem `sol_judge`, ve výchozím stavu ne. Actions
// předá vstup typu boolean jako text `true` nebo `false`.
test('vstup sol_judge přidá export posudků a výchozí stav ho nepřidá', (t) => {
  assert.deepEqual(addedByInputs(t, { sol_judge: 'true' }), ['--export-judgments']);
  assert.equal(phpArguments(t, '', { sol_judge: 'false' }).includes('--export-judgments'), false);
  assert.equal(phpArguments(t, '').includes('--export-judgments'), false);
});

