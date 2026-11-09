import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { chmodSync, existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { delimiter, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parse } from 'yaml';
import { PROMPTFOO_GUARDS } from '../../apps/api/evals/judge/src/viewer/viewer.ts';

// Napojení vstupu `cases` z evals.yml na `evals:run` (#450): chyba by tiše pustila celou placenou
// sadu. Skutečný řádek `run` a `env` běží v `bash -e` jako v Actions, jen místo `php` je stub,
// který vypíše své argumenty. Prostředí se nedědí, takže model ani klíč se ke kroku nedostanou.

type Env = Record<string, string>;
type Step = { name?: string; id?: string; if?: string; run?: string; uses?: string; env?: Env; with?: Record<string, unknown>; 'continue-on-error'?: boolean };
type Job = { needs?: string | string[]; if?: string; env?: Env; steps: Step[] };
type Workflow = {
  on: { workflow_dispatch: { inputs: Record<string, { type?: string; default?: string | boolean }> } } & Record<string, unknown>;
  jobs: Record<string, Job> & { evals: Job };
};

const evalsYml = fileURLToPath(new URL('../../.github/workflows/evals.yml', import.meta.url));
const source = readFileSync(evalsYml, 'utf8');
const workflow = parse(source) as Workflow;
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

// Řádek `run` v `bash -e` jako v Actions, místo příkazu `command` je stub, který vypíše své argumenty.
function stubArguments(t: TestContext, command: string, run: string, env: Env): string[] {
  const directory = mkdtempSync(join(tmpdir(), 'evals-workflow-'));
  t.after(() => rmSync(directory, { recursive: true, force: true }));
  const stub = join(directory, command);
  writeFileSync(stub, `#!/bin/sh\nprintf '%s\\0' "$@"\n`);
  chmodSync(stub, 0o755);
  const result = spawnSync('bash', ['-e', '-c', run], {
    cwd: directory,
    encoding: 'utf8',
    env: { ...env, GITHUB_STEP_SUMMARY: '/dev/null', PATH: `${directory}${delimiter}${process.env.PATH ?? ''}` },
  });
  assert.equal(result.status, 0, result.stderr);
  return result.stdout.split('\0').slice(0, -1);
}

// Argumenty `php` z kroku eval sady při ručním běhu se vstupem `cases`.
function phpArguments(t: TestContext, cases: string, overrides: Env = {}): string[] {
  const inputs = Object.fromEntries(
    Object.entries(workflow.on.workflow_dispatch.inputs).map(([name, input]) => [name, name === 'cases' ? cases : String(overrides[name] ?? input.default ?? '')]),
  );
  const step = evalsStep();
  return stubArguments(t, 'php', step.run, { ...resolved(job.env, inputs), ...resolved(step.env, inputs) });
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

// Kód 3 z `evals:run` znamená „čeká na soudce“: krok ho propustí, jiný neúspěch ne.
function evalsStepExit(t: TestContext, phpExit: number): number | null {
  const directory = mkdtempSync(join(tmpdir(), 'evals-workflow-'));
  t.after(() => rmSync(directory, { recursive: true, force: true }));
  writeFileSync(join(directory, 'php'), `#!/bin/sh\nexit ${phpExit}\n`);
  chmodSync(join(directory, 'php'), 0o755);

  return spawnSync('bash', ['-e', '-c', evalsStep().run], {
    cwd: directory,
    env: { GITHUB_STEP_SUMMARY: '/dev/null', PATH: `${directory}${delimiter}${process.env.PATH ?? ''}` },
  }).status;
}

test('krok evalů propustí jen kód 3, jiný neúspěch shodí job s tímtéž kódem', (t) => {
  assert.equal(evalsStepExit(t, 0), 0);
  assert.equal(evalsStepExit(t, 3), 0);
  assert.equal(evalsStepExit(t, 1), 1);
  assert.equal(evalsStepExit(t, 2), 2);
});

const preflight = workflow.jobs['sol-judge-preflight']!;
const solJudge = workflow.jobs['sol-judge']!;

function judgeStep(): Step & { run: string } {
  const steps = solJudge.steps.filter((step) => step.run?.includes('src/run.ts'));
  assert.equal(steps.length, 1, 'soudce má pouštět právě jeden krok');
  return steps[0] as Step & { run: string };
}

test('soudce Sol běží vždy, vstup sol_judge ani volba exportu nejsou; běh jen ručně, ne na PR ani v noci', () => {
  assert.equal(workflow.on.workflow_dispatch.inputs.sol_judge, undefined);
  assert.equal(source.includes('export-judgments'), false);
  assert.deepEqual(Object.keys(workflow.on), ['workflow_dispatch']);
  assert.equal(preflight.if, undefined);
});

const conclude = workflow.jobs['evals-conclude']!;

test('poslední job je evals:conclude: běží i po spadlém soudci, po zrušení ne a bez klíčů', (t) => {
  assert.equal(Object.keys(workflow.jobs).at(-1), 'evals-conclude');
  assert.deepEqual(conclude.needs, ['evals', 'sol-judge']);
  assert.equal(conclude.if, '${{ !cancelled() && !inputs.labelled_set && !inputs.evidence_comparison }}');
  assert.equal(JSON.stringify(conclude).includes('secrets.'), false);
  assert.equal(conclude.env?.FILE_STORAGE_ROOT, '/tmp/remeslobot-evals-files');
  const step = conclude.steps.find((candidate) => candidate.run?.includes('evals:conclude')) as Step & { run: string };
  assert.deepEqual(stubArguments(t, 'php', step.run, {}), ['artisan', 'evals:conclude', '', 'sol-verdicts.json', '--markdown=/dev/null']);
});

const openAiKeyCheck = preflight.steps.find((step) => step.id === 'openai-key') as Step & { run: string };

test('kontrola klíče OpenAI v preflightu běží první a shodí job, hodnotu nevypíše', (t) => {
  assert.equal(preflight.steps[0], openAiKeyCheck);
  assert.equal(openAiKeyCheck.uses, undefined);
  const check = (key: string) => {
    const directory = mkdtempSync(join(tmpdir(), 'evals-workflow-'));
    t.after(() => rmSync(directory, { recursive: true, force: true }));
    const summary = join(directory, 'summary');
    const result = spawnSync('bash', ['-e', '-c', openAiKeyCheck.run], { cwd: directory, encoding: 'utf8', env: { OPENAI_API_KEY: key, GITHUB_STEP_SUMMARY: summary, PATH: process.env.PATH ?? '' } });
    return { status: result.status, output: result.stdout + result.stderr + (existsSync(summary) ? readFileSync(summary, 'utf8') : '') };
  };
  assert.equal(check('').status, 1);
  assert.match(check('').output, /OPENAI_API_KEY/);
  assert.deepEqual(check('tajna-hodnota'), { status: 0, output: '' });
});

test('klíč OpenAI má jen krok soudce a kontrola v preflightu, nikdo vedle něj klíč k Anthropicu', () => {
  assert.equal(source.match(/secrets\.OPENAI_API_KEY/g)?.length, 2);
  assert.equal(openAiKeyCheck.env?.OPENAI_API_KEY, '${{ secrets.OPENAI_API_KEY }}');
  assert.equal(judgeStep().env?.OPENAI_API_KEY, '${{ secrets.OPENAI_API_KEY }}');
  assert.equal(JSON.stringify(judgeStep()).includes('ANTHROPIC'), false);
  assert.equal(JSON.stringify(solJudge.env).includes('secrets.'), false);
  for (const step of solJudge.steps.filter((candidate) => candidate !== judgeStep())) {
    assert.equal(JSON.stringify(step).includes('secrets.'), false, step.name ?? step.run ?? step.uses ?? '');
  }
});

test('soudce posílá klíč jen přes ověřené TLS a text z exportu nevykresluje jako šablonu', () => {
  assert.equal(solJudge.env?.PROMPTFOO_INSECURE_SSL, 'false');
  assert.equal(solJudge.env?.PROMPTFOO_DISABLE_TEMPLATING, 'true');
});

test('preflight instaluje a testuje bez klíčů a jeho selhání předběhne placený eval', () => {
  assert.equal(JSON.stringify(preflight.steps.filter((step) => step !== openAiKeyCheck)).includes('secrets.'), false);
  const runs = preflight.steps.map((step) => step.run);
  assert.ok(runs.includes('pnpm install --frozen-lockfile'));
  assert.ok(runs.includes('pnpm typecheck'));
  assert.ok(runs.includes('pnpm test'));
  assert.equal(job.needs, 'sol-judge-preflight');
  assert.match(job.if ?? '', /needs\.sol-judge-preflight\.result == 'success'/);
  assert.deepEqual(solJudge.needs, ['sol-judge-preflight', 'evals']);
  assert.match(solJudge.if ?? '', /needs\.sol-judge-preflight\.result == 'success'/);
});

test('soudce běží i po neúspěšném evalu, po zrušení ne', () => {
  assert.match(solJudge.if ?? '', /^\$\{\{ !cancelled\(\) && /);
});

test('bez exportu předá krok soudce prázdnou cestu a „neposouzeno“ napíše run.ts, ne workflow', (t) => {
  assert.deepEqual(stubArguments(t, 'node', judgeStep().run, {}), ['src/run.ts', '', 'sol-verdicts.json']);
  assert.equal(source.includes('**Neposouzeno'), false);
});

test('spadlá instalace nebo test napíše stejné „neposouzeno“ přes notJudged.ts', () => {
  for (const candidate of [preflight, solJudge]) {
    const step = candidate.steps.find((s) => s.run?.includes('src/notJudged.ts'));
    assert.match(step?.if ?? '', /failure\(\)/);
  }
});

// Označená sada (#567): běh Solu bez evalů. Stejný job jako běh evalů, takže nastavení není kde rozejít.

test('označená sada: vstup je ve výchozím stavu vypnutý', () => {
  const input = workflow.on.workflow_dispatch.inputs.labelled_set!;
  assert.equal(input.type, 'boolean');
  assert.equal(input.default, false);
});

test('označená sada nepustí job evals: podmínka začíná její negací a jinak se nemění', () => {
  assert.equal(
    job.if,
    "${{ !inputs.labelled_set && !cancelled() && needs.sol-judge-preflight.result == 'success' }}",
  );
});

test('klíč k Anthropicu má jen job evals, který se sadou neběží', () => {
  const withKey = Object.entries(workflow.jobs).filter(([, candidate]) => JSON.stringify(candidate).includes('ANTHROPIC')).map(([name]) => name);
  assert.deepEqual(withKey, ['evals']);
});

test('označená sada běží stejným preflightem a stejným jobem soudce, po přeskočených evalech i bez nich', () => {
  assert.equal(solJudge.if, "${{ !cancelled() && needs.sol-judge-preflight.result == 'success' }}");
  assert.deepEqual(solJudge.needs, ['sol-judge-preflight', 'evals']);
});

test('artefakt pro prohlížeč: export bez klíče po kroku soudce, neshodí job a nahraje se i po pádu', (t) => {
  const position = (step: Step | undefined) => solJudge.steps.indexOf(step as Step);
  const exportStep = solJudge.steps.find((step) => step.run?.includes('promptfoo export'));
  const upload = solJudge.steps.find((step) => step.with?.name === 'sol-results');

  assert.ok(exportStep && upload);
  assert.deepEqual(stubArguments(t, 'pnpm', exportStep.run!, {}), ['exec', 'promptfoo', 'export', 'eval', 'latest', '-o', 'sol-results.json']);
  assert.equal(exportStep.env, undefined);
  assert.equal(exportStep.if, 'always()');
  assert.equal(exportStep['continue-on-error'], true);
  assert.ok(position(judgeStep()) < position(exportStep) && position(exportStep) < position(upload));
  assert.equal(upload.if, 'always()');
  assert.equal(upload.with?.path, 'apps/api/evals/judge/sol-results.json');
  assert.equal(upload.with?.['if-no-files-found'], 'ignore');
});

test('lokální prohlížeč má stejné ochrany promptfoo jako job soudce', () => {
  assert.deepEqual(PROMPTFOO_GUARDS, Object.fromEntries(Object.entries(solJudge.env ?? {}).filter(([name]) => name.startsWith('PROMPTFOO_'))));
});

test('nastavení soudce je v souboru jen jednou, druhá kopie by se mohla rozejít', () => {
  for (const name of ['PROMPTFOO_DISABLE_TELEMETRY', 'PROMPTFOO_DISABLE_UPDATE', 'PROMPTFOO_DISABLE_REMOTE_GENERATION', 'PROMPTFOO_DISABLE_SHARING', 'PROMPTFOO_CACHE_ENABLED', 'PROMPTFOO_INSECURE_SSL', 'PROMPTFOO_DISABLE_TEMPLATING', 'PROMPTFOO_MAX_EVAL_TIME_MS']) {
    assert.ok(solJudge.env?.[name], name);
    assert.equal(source.split(`${name}:`).length - 1, 1, name);
  }
});

test('vstup označené sady dojde do kroku soudce a pustí sadu místo exportu; bez něj běží export', (t) => {
  const inputs = (labelled_set: string) => resolved(judgeStep().env, { labelled_set });
  assert.deepEqual(stubArguments(t, 'node', judgeStep().run, inputs('true')), ['src/labelled/run.ts', 'labels/labelled-v1.json', 'sol-verdicts.json']);
  assert.deepEqual(stubArguments(t, 'node', judgeStep().run, inputs('false')), ['src/run.ts', '', 'sol-verdicts.json']);
});

const evidenceComparisonCheck = preflight.steps.find((step) => step.id === 'evidence-comparison-input') as Step & { run: string };

test('srovnání s důkazy bez označené sady (#601): preflight ho odmítne před útratou', (t) => {
  const check = (labelled_set: string, evidence_comparison: string) => {
    const directory = mkdtempSync(join(tmpdir(), 'evals-workflow-'));
    t.after(() => rmSync(directory, { recursive: true, force: true }));
    const summary = join(directory, 'summary');
    const result = spawnSync('bash', ['-e', '-c', evidenceComparisonCheck.run], { cwd: directory, encoding: 'utf8', env: { ...resolved(evidenceComparisonCheck.env, { labelled_set, evidence_comparison }), GITHUB_STEP_SUMMARY: summary, PATH: process.env.PATH ?? '' } });

    return { status: result.status, stdout: result.stdout, summary: existsSync(summary) ? readFileSync(summary, 'utf8') : '' };
  };

  assert.equal(evidenceComparisonCheck.if, undefined, 'kontrola běží vždy, nejde ji vypnout podmínkou');
  const refused = check('false', 'true');
  assert.equal(refused.status, 1);
  assert.match(refused.stdout, /^::error::.*evidence_comparison.*labelled_set/m);
  assert.match(refused.summary, /nepustila/);
  assert.deepEqual(check('true', 'true'), { status: 0, stdout: '', summary: '' });
  assert.deepEqual(check('true', 'false'), { status: 0, stdout: '', summary: '' });
  assert.deepEqual(check('false', 'false'), { status: 0, stdout: '', summary: '' });

  assert.ok(preflight.steps.indexOf(evidenceComparisonCheck) < preflight.steps.findIndex((step) => step.uses?.startsWith('actions/checkout')), 'kontrola vstupů běží před instalací');
  assert.equal(job.needs, 'sol-judge-preflight', 'spadlý preflight zastaví placený eval');
  assert.match(preflight.steps.at(-1)!.if ?? '', /steps\.evidence-comparison-input\.outcome != 'failure'/, 'odmítnutí se nehlásí jako spadlá instalace');
});

test('srovnání s důkazy (#601): výchozí stav vypnutý a krok soudce pustí sadu s důkazy', (t) => {
  const input = workflow.on.workflow_dispatch.inputs.evidence_comparison!;
  assert.equal(input.type, 'boolean');
  assert.equal(input.default, false);
  const inputs = (labelled_set: string, evidence_comparison: string) => resolved(judgeStep().env, { labelled_set, evidence_comparison });
  assert.deepEqual(stubArguments(t, 'node', judgeStep().run, inputs('true', 'true')), ['src/labelled/evidence_comparison/run.ts', 'labels/labelled-evidence-v1.json', 'sol-verdicts.json']);
  assert.deepEqual(stubArguments(t, 'node', judgeStep().run, inputs('true', 'false')), ['src/labelled/run.ts', 'labels/labelled-v1.json', 'sol-verdicts.json']);
  assert.ok(existsSync(new URL('../../apps/api/evals/judge/labels/labelled-evidence-v1.json', import.meta.url)));
});

test('označená sada: soubor sady existuje a export z evalů se nestahuje', () => {
  assert.ok(existsSync(new URL('../../apps/api/evals/judge/labels/labelled-v1.json', import.meta.url)));
  const download = solJudge.steps.find((step) => step.uses?.startsWith('actions/download-artifact'));
  assert.equal(download?.if, '${{ !inputs.labelled_set }}');
});
