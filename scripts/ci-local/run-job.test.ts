import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { Executor } from './executors/executor.ts';
import { condition } from './expressions.ts';
import { runJob } from './run-job.ts';
import type { Job, Step } from './workflow.ts';

// Krok `run`: skript je zároveň jméno; falešný executor podle něj vrací kód.
function step(script: string, when?: string): Step {
  return { label: script, run: script, with: {}, condition: condition(when, script), env: {}, workingDirectory: '.' };
}

function job(steps: Step[], timeoutMinutes = 5): Job {
  return { name: 'api', timeoutMinutes, env: { DB_HOST: '127.0.0.1' }, services: {}, steps };
}

// Executor bez Dockeru: `ok` projde, `fail` skončí kódem 1, `hang` čeká na přerušení.
// `capture` vrací `head` (HEAD checkoutu pro náhradu actions/checkout).
function fakeExecutor(options: { startError?: Error; stopError?: Error; head?: string } = {}) {
  const executed: string[] = [];
  let stopped = false;
  const executor: Executor = {
    description: 'falešný executor',
    async start() {
      if (options.startError) throw options.startError;
    },
    exec(command, _log, signal) {
      executed.push(command.script);
      if (command.script === 'hang') return new Promise((resolve) => signal.addEventListener('abort', () => resolve(143), { once: true }));
      return Promise.resolve(command.script.startsWith('fail') ? 1 : 0);
    },
    capture: async () => options.head ?? '',
    async stop() {
      stopped = true;
      if (options.stopError) throw options.stopError;
    },
  };
  return { executor, executed, stopped: () => stopped };
}

function run(t: TestContext, target: Job, fake: ReturnType<typeof fakeExecutor>, interrupt = new AbortController().signal) {
  const directory = mkdtempSync(join(tmpdir(), 'run-job-'));
  t.after(() => rmSync(directory, { recursive: true, force: true }));
  const logPath = join(directory, 'api.log');
  const setup = { checkout: { path: directory, gitDir: directory, sha: 'a'.repeat(40) }, override: '', runnerImage: { name: 'x', ensure: async () => undefined } };
  return runJob(target, { setup, logPath, interrupt, progress: () => undefined, executorFor: () => fake.executor }).then((result) => ({ result, log: readFileSync(logPath, 'utf8') }));
}

test('všechny kroky projdou: success bez příčiny a projekt se uklidí', async (t) => {
  const fake = fakeExecutor();
  const { result } = await run(t, job([step('ok'), step('ok 2')]), fake);
  assert.equal(result.outcome, 'success');
  assert.equal(result.cause, undefined);
  assert.deepEqual(fake.executed, ['ok', 'ok 2']);
  assert.equal(fake.stopped(), true);
});

test('nenulový kód: failure s krokem a kódem, další krok ne, !cancelled() a failure() ano', async (t) => {
  const fake = fakeExecutor();
  const { result } = await run(t, job([step('fail first'), step('ok'), step('ok always', '${{ !cancelled() }}'), step('fail on failure', 'failure()')]), fake);
  assert.equal(result.outcome, 'failure');
  assert.equal(result.cause, 'krok „fail first“ skončil kódem 1');
  assert.deepEqual(fake.executed, ['fail first', 'ok always', 'fail on failure']);
  assert.equal(fake.stopped(), true);
});

test('přerušení: error, kroky s !cancelled() ani failure() už neběží, úklid ano', async (t) => {
  const fake = fakeExecutor();
  const interrupt = new AbortController();
  setTimeout(() => interrupt.abort('SIGHUP'), 50);
  const { result } = await run(t, job([step('hang'), step('ok', '${{ !cancelled() }}'), step('ok 2', 'failure()'), step('ok 3', 'always()')]), fake, interrupt.signal);
  assert.equal(result.outcome, 'error');
  assert.equal(result.cause, 'přerušeno (SIGHUP)');
  assert.deepEqual(fake.executed, ['hang', 'ok 3']);
  assert.equal(fake.stopped(), true);
});

test('timeout-minutes: failure s krokem, ve kterém job visel', async (t) => {
  const fake = fakeExecutor();
  const { result } = await run(t, job([step('hang'), step('ok')], 0.001), fake);
  assert.equal(result.outcome, 'failure');
  assert.equal(result.cause, 'překročen timeout 0.001 min v kroku „hang“');
  assert.deepEqual(fake.executed, ['hang']);
});

test('chyba přípravy: příčina bez textu chyby, ten je jen v logu', async (t) => {
  const fake = fakeExecutor({ startError: new Error('docker: token=tajne123') });
  const { result, log } = await run(t, job([step('ok')]), fake);
  assert.equal(result.outcome, 'failure');
  assert.equal(result.cause, 'příprava jobu selhala');
  assert.match(log, /token=tajne123/);
  assert.deepEqual(fake.executed, []);
  assert.equal(fake.stopped(), true);
});

const checkoutStep: Step = { label: 'actions/checkout@v4', uses: 'actions/checkout@v4', with: {}, condition: condition(undefined, 'checkout'), env: {}, workingDirectory: '.' };

test('akce z uses, která selže (checkout na jiném commitu), dá failure s krokem, ne success', async (t) => {
  const fake = fakeExecutor({ head: 'b'.repeat(40) });
  const { result, log } = await run(t, job([checkoutStep, step('ok')]), fake);
  assert.equal(result.outcome, 'failure');
  assert.equal(result.cause, 'krok „actions/checkout@v4“ selhal');
  assert.match(log, /checkout je na bbbbbbb, ne na aaaaaaa/);
  assert.deepEqual(fake.executed, []);
});

test('akce z uses, která projde (checkout na testovaném commitu), job nezastaví', async (t) => {
  const fake = fakeExecutor({ head: 'a'.repeat(40) });
  const { result } = await run(t, job([checkoutStep, step('ok')]), fake);
  assert.equal(result.outcome, 'success');
  assert.deepEqual(fake.executed, ['ok']);
});

test('neúspěšný úklid jobu (docker compose down) dá failure, ne success', async (t) => {
  const fake = fakeExecutor({ stopError: new Error('down skončil kódem 1') });
  const { result } = await run(t, job([step('ok')]), fake);
  assert.equal(result.outcome, 'failure');
  assert.equal(result.cause, 'úklid jobu selhal');
});
