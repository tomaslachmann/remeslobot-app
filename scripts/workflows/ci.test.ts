import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { parse } from 'yaml';

type Workflow = { jobs: { changes: { steps: { id?: string; run?: string; env?: Record<string, string> }[] } } };

const workflow = parse(readFileSync(new URL('../../.github/workflows/ci.yml', import.meta.url), 'utf8')) as Workflow;
const step = workflow.jobs.changes.steps.find((candidate) => candidate.id === 'paths');
assert.ok(step?.run);
assert.deepEqual(step.env, {
  BASE_SHA: '${{ github.event.pull_request.base.sha }}',
  HEAD_SHA: '${{ github.event.pull_request.head.sha }}',
  RUN_API_TESTS: "${{ contains(github.event.pull_request.labels.*.name, 'run-api-tests') }}",
});
const run = step.run;

function git(cwd: string, ...args: string[]): string {
  return execFileSync('git', args, { cwd, encoding: 'utf8' }).trim();
}

function commit(cwd: string, ...paths: string[]): string {
  for (const path of paths) {
    const file = join(cwd, path);
    mkdirSync(dirname(file), { recursive: true });
    writeFileSync(file, 'test změněné cesty\n');
  }
  git(cwd, 'add', '--', ...paths);
  git(cwd, 'commit', '-qm', 'Případ filtru');

  return git(cwd, 'rev-parse', 'HEAD');
}

function repo(t: TestContext): { cwd: string; base: string; output: string } {
  const temp = mkdtempSync(join(tmpdir(), 'ci-workflow-'));
  t.after(() => rmSync(temp, { recursive: true, force: true }));
  const cwd = join(temp, 'repo');
  mkdirSync(cwd);
  git(cwd, 'init', '-q');
  git(cwd, 'config', 'user.name', 'Workflow Test');
  git(cwd, 'config', 'user.email', 'workflow@example.invalid');
  const base = commit(cwd, 'baseline');

  return { cwd, base, output: join(temp, 'output') };
}

// `labelled`: PR má štítek `run-api-tests` (GitHub dosadí výraz `contains(...)` jako `true` nebo `false`).
// Výchozí je se štítkem, aby případy cest hlídaly samotný filtr; bez štítku se job api přeskakuje.
function filter(cwd: string, output: string, base: string, head: string, labelled = true): string {
  writeFileSync(output, '');
  execFileSync('bash', ['-e', '-c', run], {
    cwd,
    env: { PATH: process.env.PATH, BASE_SHA: base, HEAD_SHA: head, GITHUB_OUTPUT: output, RUN_API_TESTS: String(labelled) },
  });

  return readFileSync(output, 'utf8');
}

function flags(api: boolean, compose: boolean, js: boolean, evalsJudge = false): string {
  return `api=${api}\ncompose=${compose}\njs=${js}\nevals-judge=${evalsJudge}\n`;
}

test('filtr skutečného kroku rozliší známé cesty a u ostatních spustí všechny joby', async (t) => {
  const { cwd, base, output } = repo(t);
  const cases = [
    ['apps/mobile/src/foo.tsx', flags(false, false, true)],
    ['apps/api/app/Foo.php', flags(true, true, false)],
    ['apps/api/evals/judge.md', flags(true, true, false)],
    ['apps/api/app/Domain/Assistant/instructions.md', flags(true, true, false)],
    ['apps/gateway/src/foo.ts', flags(false, true, true)],
    ['README.md', flags(false, false, false)],
    ['docs/fable/notes.md', flags(false, false, false)],
    ['docs/design/app.tsx', flags(true, true, true, true)],
    ['docs/vize/tool.ts', flags(true, true, true, true)],
    ['docs/fable/sub/tool.ts', flags(false, false, true)],
    ['apps/api/evals/judge/src/run.ts', flags(true, true, false, true)],
    ['apps/api/app/Domain/Evals/Kinds/Turn/Outcome/Judge/judge.md', flags(true, true, false, true)],
    ['apps/api/app/Domain/Evals/Kinds/Turn/Outcome/ChangeSentence/judge.md', flags(true, true, false, true)],
    ['apps/api/app/Domain/Evals/Kinds/Turn/Outcome/Judge/JudgeCheck.php', flags(true, true, false)],
    ['.github/workflows/evals.yml', flags(false, false, true, true)],
    ['.github/workflows/ci.yml', flags(true, true, true, true)],
    ['packages/contracts/openapi.json', flags(true, true, true, true)],
    ['pnpm-lock.yaml', flags(true, true, true, true)],
    ['.dockerignore', flags(true, true, true, true)],
    ['.gitignore', flags(true, true, true, true)],
    ['other/notes.md', flags(true, true, true, true)],
    ['unknown path\nwith a newline', flags(true, true, true, true)],
  ] as const;

  for (const [path, expected] of cases) {
    await t.test(path, () => {
      git(cwd, 'reset', '--hard', base);
      assert.equal(filter(cwd, output, base, commit(cwd, path)), expected);
    });
  }
});

test('filtr zahrne starší commit PR a obě cesty při přejmenování', (t) => {
  const { cwd, base, output } = repo(t);
  const php = commit(cwd, 'apps/api/foo.php');
  const head = commit(cwd, 'README.md');
  assert.equal(filter(cwd, output, base, head), flags(true, true, false));

  mkdirSync(join(cwd, 'apps/mobile'));
  git(cwd, 'mv', 'apps/api/foo.php', 'apps/mobile/foo.ts');
  git(cwd, 'commit', '-qm', 'Přejmenování');
  assert.equal(filter(cwd, output, php, git(cwd, 'rev-parse', 'HEAD')), flags(true, true, true));
});

test('filtr nezahrne změnu, která vznikla jen v posunutém základu PR', (t) => {
  const { cwd, base, output } = repo(t);
  const movedBase = commit(cwd, 'apps/api/m.php');
  git(cwd, 'checkout', '--detach', base);
  const head = commit(cwd, 'README.md');

  assert.equal(filter(cwd, output, movedBase, head), flags(false, false, false));
});

test('bez štítku run-api-tests se job api na PR přeskočí, ostatní joby se řídí cestami', (t) => {
  const { cwd, base, output } = repo(t);
  const php = commit(cwd, 'apps/api/app/Foo.php');
  assert.equal(filter(cwd, output, base, php, false), flags(false, true, false));
  assert.equal(filter(cwd, output, base, php, true), flags(true, true, false));

  git(cwd, 'reset', '--hard', base);
  const anything = commit(cwd, 'pnpm-lock.yaml');
  assert.equal(filter(cwd, output, base, anything, false), flags(false, true, true, true));

  git(cwd, 'reset', '--hard', base);
  const mobile = commit(cwd, 'apps/mobile/src/foo.tsx');
  assert.equal(filter(cwd, output, base, mobile, false), flags(false, false, true));
  // Selhání filtru spustí všechny kontroly kromě api: bez štítku se api nepouští ani tady.
  assert.equal(filter(cwd, output, '', mobile, false), 'api=false\n');
});

test('selhání filtru nevydá žádný výstup pro přeskočení', (t) => {
  const { cwd, base, output } = repo(t);
  const head = commit(cwd, 'README.md');
  assert.equal(filter(cwd, output, '', head), '');
  assert.equal(filter(cwd, output, base, ''), '');
  assert.equal(filter(cwd, output, '0'.repeat(40), head), '');
  const shallow = join(dirname(cwd), 'shallow');
  const second = commit(cwd, 'second.md');
  git(cwd, 'clone', '-q', '--depth=2', `file://${cwd}`, shallow);
  assert.equal(git(shallow, 'diff', '--name-only', `${head}...${second}`), 'second.md');
  assert.equal(filter(shallow, output, head, second), '');
});

type Full = {
  concurrency: { group: string; 'cancel-in-progress': string };
  jobs: { api: { steps: { name?: string; if?: string; run?: string; uses?: string; 'continue-on-error'?: unknown }[] } };
};
const full = parse(readFileSync(new URL('../../.github/workflows/ci.yml', import.meta.url), 'utf8')) as Full;

test('rušení běhů se týká jen PR, běh na main a ruční běh má vlastní skupinu', () => {
  assert.equal(full.concurrency['cancel-in-progress'], "${{ github.event_name == 'pull_request' }}");
  assert.match(full.concurrency.group, /pull_request' && format\('ci-pr-\{0\}', github\.ref\) \|\| format\('ci-run-\{0\}', github\.run_id\)/);
});

test('v jobu api běží kroky po pintu i po pádu předchozí kontroly, aby jedno kolo ukázalo všechny chyby', () => {
  const steps = full.jobs.api.steps;
  const afterPint = steps.slice(steps.findIndex((candidate) => candidate.name === 'Styl (pint)') + 1);
  assert.ok(afterPint.length > 5);
  for (const candidate of afterPint) {
    assert.match(candidate.if ?? '', /!cancelled\(\)|failure\(\)/, `krok „${candidate.name ?? candidate.run ?? candidate.uses}“ se po pádu kontroly přeskočí`);
  }
});

test('kontroly v jobu api nepoužívají continue-on-error, aby zelené CI nelhalo', () => {
  assert.deepEqual(full.jobs.api.steps.filter((candidate) => 'continue-on-error' in candidate), []);
});

type Sharded = {
  jobs: Record<'api' | 'integration', { if: string; 'timeout-minutes': number; strategy?: { 'fail-fast': boolean; matrix: { group: number[] } }; steps: Record<string, unknown>[] }>;
};
const { api, integration } = (parse(readFileSync(new URL('../../.github/workflows/ci.yml', import.meta.url), 'utf8')) as Sharded).jobs;

test('celou Integration pouští buď job api (PR a push), nebo skupiny jobu integration, nikdy oba ani nikdo', () => {
  const step = api.steps.find((candidate) => candidate.name === 'Integration po částech');
  assert.equal(step?.if, "${{ !cancelled() && (github.event_name == 'pull_request' || github.event_name == 'push') }}");
  assert.equal(integration.if, "${{ github.event_name != 'pull_request' && github.event_name != 'push' }}");
});

test('skupiny Integration jdou po sobě od jedné, jedna druhou neruší a limit kroku nechá čas na přehled', () => {
  const groups = integration.strategy?.matrix.group ?? [];
  assert.deepEqual(groups, groups.map((_, index) => index + 1));
  assert.equal(integration.strategy?.['fail-fast'], false);
  const step = integration.steps.find((candidate) => String(candidate.run).includes('run-integration.php'));
  assert.match(String(step?.run), /INTEGRATION_GROUP=\$\{\{ matrix\.group \}\}\/\$\{\{ strategy\.job-total \}\}/);
  assert.ok(Number(step?.['timeout-minutes']) + 10 <= integration['timeout-minutes']);
});

test('přehled chyb a jeho artefakt vzniknou i po překročení limitu jobu', () => {
  for (const { steps } of [api, integration]) {
    const reporting = steps.filter((candidate) => candidate.name === 'Přehled chyb' || String(candidate.uses).startsWith('actions/upload-artifact'));
    assert.deepEqual(reporting.map((candidate) => candidate.if), ['${{ failure() || cancelled() }}', '${{ failure() || cancelled() }}']);
  }
});
