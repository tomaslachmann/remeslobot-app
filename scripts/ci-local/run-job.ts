import { createWriteStream } from 'node:fs';
import { action } from './actions/registry.ts';
import type { Executor, ExecutorFactory, ExecutorSetup } from './executors/executor.ts';
import { executorFor } from './executors/registry.ts';
import type { JobState } from './expressions.ts';
import { formatDuration } from './report.ts';
import type { Job, Step } from './workflow.ts';

export type JobOutcome = 'success' | 'failure' | 'error';

export type JobResult = {
  job: string;
  outcome: JobOutcome;
  durationMs: number;
  // Krátká příčina selhání pro status: jméno kroku a návratový kód, nikdy výstup ani proměnné
  // (text chyby jde jen do logu).
  cause?: string;
  logPath: string;
};

type Run = {
  setup: Omit<ExecutorSetup, 'job'>;
  logPath: string;
  // Přerušení celého běhu; důvod (`reason`) je jméno signálu, třeba SIGINT nebo SIGHUP.
  interrupt: AbortSignal;
  progress: (line: string) => void;
  // Výběr místa běhu (šev pro testy); výchozí je registr executorů.
  executorFor?: ExecutorFactory;
};

function firstLine(error: unknown): string {
  return (error instanceof Error ? error.message : String(error)).split('\n')[0] ?? '';
}

// Provede job jako Actions: kroky popořadě podle `if:`, timeout-minutes, a na konci vždy smaže
// projekt Compose jobu. Výstup kroků jde do logu jobu, na konzoli jen průběh.
export async function runJob(job: Job, { setup, logPath, interrupt, progress, executorFor: choose = executorFor }: Run): Promise<JobResult> {
  const log = createWriteStream(logPath);
  const started = Date.now();
  const timeout = AbortSignal.timeout(job.timeoutMinutes * 60_000);
  const signal = AbortSignal.any([interrupt, timeout]);
  const state: JobState = { failed: false, cancelled: signal.aborted };
  signal.addEventListener('abort', () => (state.cancelled = true), { once: true });
  let cause: string | undefined;
  let current: string | undefined;
  const fail = (reason: string): void => {
    state.failed = true;
    cause ??= reason;
  };
  let executor: Executor | undefined;

  const step = async (item: Step, runner: Executor): Promise<void> => {
    if (item.uses !== undefined) {
      try {
        await action(item.uses).run(item.with, { checkout: setup.checkout, executor: runner, log, signal });
      } catch (error) {
        log.write(`${firstLine(error)}\n`);
        fail(`krok „${item.label}“ selhal`);
      }
      return;
    }
    log.write(`${item.run}\n`);
    const code = await runner.exec({ script: item.run ?? '', workingDirectory: item.workingDirectory, env: { ...job.env, ...item.env } }, log, signal);
    if (code !== 0) fail(`krok „${item.label}“ skončil kódem ${code}`);
  };

  try {
    executor = choose({ job, ...setup });
    log.write(`Job ${job.name}: ${executor.description}\n`);
    await executor.start(log, signal);
    for (const item of job.steps) {
      if (!item.condition(state)) {
        log.write(`\n⏭ ${item.label} (přeskočeno podle if)\n`);
        continue;
      }
      current = item.label;
      const stepStarted = Date.now();
      log.write(`\n▶ ${item.label}\n`);
      progress(`▶ ${item.label}`);
      const failedBefore = state.failed;
      await step(item, executor);
      progress(`${state.failed && !failedBefore ? '✗' : '✓'} ${item.label} (${formatDuration(Date.now() - stepStarted)})`);
    }
  } catch (error) {
    log.write(`${error instanceof Error ? (error.stack ?? error.message) : String(error)}\n`);
    fail(current === undefined ? 'příprava jobu selhala' : `krok „${current}“ selhal`);
  } finally {
    try {
      await executor?.stop(log);
    } catch (error) {
      log.write(`${firstLine(error)}\n`);
      fail('úklid jobu selhal');
    }
  }
  await new Promise<void>((resolve) => log.end(resolve));

  const durationMs = Date.now() - started;
  if (interrupt.aborted) return { job: job.name, outcome: 'error', durationMs, cause: `přerušeno (${typeof interrupt.reason === 'string' ? interrupt.reason : 'signál'})`, logPath };
  if (timeout.aborted) return { job: job.name, outcome: 'failure', durationMs, cause: `překročen timeout ${job.timeoutMinutes} min${current === undefined ? '' : ` v kroku „${current}“`}`, logPath };
  return { job: job.name, outcome: state.failed ? 'failure' : 'success', durationMs, ...(cause === undefined ? {} : { cause }), logPath };
}
