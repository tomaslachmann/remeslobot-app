import { mkdirSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, relative } from 'node:path';
import { parseArgs } from 'node:util';
import { checkActions } from './ci-local/actions/registry.ts';
import type { ExecutorSetup } from './ci-local/executors/executor.ts';
import { createCheckout, type TemporaryCheckout } from './ci-local/checkout.ts';
import { composeConfig, hostEnv } from './ci-local/compose.ts';
import { acquireLock } from './ci-local/lock.ts';
import { readMode, repository as repoName } from './ci-local/mode.ts';
import { capture } from './ci-local/process.ts';
import { describe, summary } from './ci-local/report.ts';
import { runJob, type JobResult } from './ci-local/run-job.ts';
import { runnerImage } from './ci-local/runner-image.ts';
import { checkServices } from './ci-local/services/registry.ts';
import { postStatus, type Status } from './ci-local/statuses.ts';
import { prHead, resolveTarget } from './ci-local/target.ts';
import { loadWorkflow, type Job } from './ci-local/workflow.ts';
import { repoRoot } from './shared/repo.ts';

// Lokální CI (#402): joby z .github/workflows/ci.yml testovaného commitu v izolovaném Dockeru,
// výsledek každého jobu jako status commitu (jméno jobu = context), aby ho ukázal `gh pr checks`.
// Použití: node scripts/ci-local.ts <číslo PR | commit> [--job <jméno>]…
const { positionals, values } = parseArgs({ allowPositionals: true, options: { job: { type: 'string', multiple: true } } });
if (positionals.length !== 1) {
  console.error('Použití: node scripts/ci-local.ts <číslo PR | commit> [--job <jméno>]…');
  process.exit(2);
}

const tools = repoRoot(undefined);
const override = join(tools, 'docker/ci-local/compose.yml');
const say = (line: string): void => console.log(line);
const interrupt = new AbortController();
for (const signal of ['SIGINT', 'SIGTERM'] as const) {
  process.on(signal, () => {
    if (interrupt.signal.aborted) return say('Už uklízím, chvíli strpení.');
    say('Přerušeno: ukončuji běžící job a uklízím (projekty Compose, dočasný checkout, zámek).');
    interrupt.abort();
  });
}

const repository = await repoName(tools);
// Běží buď lokální CI, nebo Actions, nikdy oboje: se zapnutým workflow by statusy visely vedle
// check runů z Actions se stejnými jmény.
if ((await readMode(repository)) !== 'local') {
  console.error(`Workflow ci.yml je na GitHubu zapnutý (režim github), lokální CI proto nic nespustí ani nezapíše.\nPřepni na lokální CI: node scripts/ci-mode.ts local`);
  process.exit(2);
}
const target = await resolveTarget(tools, repository, positionals[0]!);
say(`Lokální CI: ${target.label} v ${repository}, základ ${target.baseSha.slice(0, 7)}.`);
const lock = await acquireLock(join(tmpdir(), 'remeslobot-ci-local.lock'), target.label, say, interrupt.signal).catch((error: unknown) => {
  if (!interrupt.signal.aborted) throw error;
  say('Čekání zrušeno, nic se nespustilo.');
  process.exit(130);
});

const logDirectory = join(tools, '.ci-local/logs', target.sha.slice(0, 7));
const logPath = (job: string): string => join(logDirectory, `${job}.log`);
const shownLog = (path: string): string => relative(tools, path);
let statusErrors = 0;
const status = async (state: Status['state'], context: string, description: string): Promise<void> => {
  try {
    await postStatus(repository, target.sha, { state, context, description });
  } catch (error) {
    statusErrors++;
    console.error(`Status ${context} (${state}) se nezapsal: ${error instanceof Error ? error.message : String(error)}`);
  }
};

// Joby a jejich lokální náhrady se ověří celé předem: neznámá akce, služba nebo výraz
// shodí běh dřív, než se cokoli spustí nebo zapíše do PR.
function selectJobs(all: Job[]): Job[] {
  const wanted = values.job ?? all.map((job) => job.name);
  const missing = wanted.filter((name) => !all.some((job) => job.name === name));
  if (missing.length) throw new Error(`ci.yml commitu nemá job ${missing.join(', ')}.`);
  const jobs = all.filter((job) => wanted.includes(job.name));
  for (const job of jobs) {
    checkActions(job);
    checkServices(job);
  }
  return jobs;
}

// Čistý checkout pro každý job zvlášť, jako má každý job na Actions vlastní stroj: vendor/,
// node_modules ani .env z jednoho jobu nepřejdou do dalšího.
async function runIsolated(job: Job, setup: Omit<ExecutorSetup, 'job' | 'checkout'>): Promise<JobResult> {
  const checkout = await createCheckout(tools, target.sha);
  try {
    return await runJob(job, { setup: { ...setup, checkout }, logPath: logPath(job.name), interrupt: interrupt.signal, progress: (line) => say(`[${job.name}] ${line}`) });
  } finally {
    await checkout.remove().catch((error: unknown) => console.error(`Dočasný checkout ${checkout.path} se nesmazal: ${String(error)}`));
  }
}

// Konfigurace (ci.yml, docker-compose.yml) se čte z vlastního checkoutu commitu.
let reference: TemporaryCheckout | undefined;
const results: JobResult[] = [];
const started = Date.now();
try {
  reference = await createCheckout(tools, target.sha);
  const jobs = selectJobs(loadWorkflow(join(reference.path, '.github/workflows/ci.yml'), { baseSha: target.baseSha }));
  for (const volume of ['remeslobot-composer-cache', 'remeslobot-ci-local-pnpm']) {
    await capture({ file: 'docker', args: ['volume', 'create', volume], env: hostEnv() });
  }
  const compose = await composeConfig(reference.path, interrupt.signal);
  const apiImage = compose.test?.image;
  if (!apiImage) throw new Error('docker-compose.yml commitu nemá image služby test.');
  const setup = { override, runnerImage: runnerImage(tools, reference.path, apiImage), compose };
  mkdirSync(logDirectory, { recursive: true });
  for (const job of jobs) await status('pending', job.name, 'Čeká ve frontě lokálního CI');

  for (const job of jobs) {
    if (interrupt.signal.aborted) {
      results.push({ job: job.name, outcome: 'error', durationMs: 0, cause: 'přerušeno před startem', logPath: logPath(job.name) });
    } else {
      say(`\n[${job.name}] start, log ${shownLog(logPath(job.name))}`);
      await status('pending', job.name, 'Běží v lokálním CI');
      results.push(await runIsolated(job, setup));
    }
    const result = results.at(-1)!;
    await status(result.outcome, job.name, describe(result, shownLog(result.logPath)));
  }
} catch (error) {
  console.error(`Lokální CI selhalo: ${error instanceof Error ? error.message : String(error)}`);
  process.exitCode = 1;
} finally {
  await reference?.remove().catch((error: unknown) => console.error(`Dočasný checkout se nesmazal: ${String(error)}`));
  lock.release();
}

if (results.length) say(`\n${summary(results, (result) => shownLog(result.logPath))}\n\nCelkem ${Math.round((Date.now() - started) / 1000)} s.`);
// Statusy patří testovanému commitu. Nový push do PR během běhu je nemá; běh se pak opakuje.
if (target.pr !== undefined) {
  const head = await prHead(repository, target.pr).catch(() => target.sha);
  if (head !== target.sha) console.error(`Hlava PR #${target.pr} se během běhu změnila na ${head.slice(0, 7)}; statusy jsou u ${target.sha.slice(0, 7)}. Spusť lokální CI znovu.`);
}
if (statusErrors) console.error(`${statusErrors} statusů se nepodařilo zapsat.`);
if (interrupt.signal.aborted) process.exitCode = 130;
else if (statusErrors || results.some((result) => result.outcome !== 'success')) process.exitCode = 1;
