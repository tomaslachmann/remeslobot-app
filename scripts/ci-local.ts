import { mkdirSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, relative } from 'node:path';
import { parseArgs } from 'node:util';
import { checkActions } from './ci-local/actions/registry.ts';
import { createCheckout, type TemporaryCheckout } from './ci-local/checkout.ts';
import { composeConfig, hostEnv } from './ci-local/compose.ts';
import type { ExecutorSetup } from './ci-local/executors/executor.ts';
import { acquireLock } from './ci-local/lock.ts';
import { readMode, repository as repoName } from './ci-local/mode.ts';
import { capture } from './ci-local/process.ts';
import { describe, summary } from './ci-local/report.ts';
import { runJob, type JobResult } from './ci-local/run-job.ts';
import { runnerImage } from './ci-local/runner-image.ts';
import { checkServices } from './ci-local/services/compose-service.ts';
import { statusWriter } from './ci-local/status-writer.ts';
import { prHead, resolveTarget, UnmergeableError, type Target } from './ci-local/target.ts';
import { loadWorkflow, parseWorkflow, type Job } from './ci-local/workflow.ts';
import { repoRoot } from './shared/repo.ts';

// Lokální CI (#402): joby z .github/workflows/ci.yml v izolovaném Dockeru, výsledek každého
// jobu jako status hlavy PR (jméno jobu = context), aby ho ukázal `gh pr checks`. U PR se testuje
// merge commit s cílovou větví jako v Actions (scripts/ci-local/target.ts).
// Použití: node scripts/ci-local.ts <číslo PR | commit> [--job <jméno>]…
const { positionals, values } = parseArgs({ allowPositionals: true, options: { job: { type: 'string', multiple: true } } });
const argument = positionals[0];
if (positionals.length !== 1 || argument === undefined) {
  console.error('Použití: node scripts/ci-local.ts <číslo PR | commit> [--job <jméno>]…');
  process.exit(2);
}

const tools = repoRoot(undefined);
const override = join(tools, 'docker/ci-local/compose.yml');
// Po zavření terminálu (SIGHUP) zápis do něj selže; úklid musí doběhnout i tak.
for (const stream of [process.stdout, process.stderr]) stream.on('error', () => undefined);
const say = (line: string): void => console.log(line);
const interrupt = new AbortController();
for (const signal of ['SIGINT', 'SIGTERM', 'SIGHUP'] as const) {
  process.on(signal, () => {
    if (interrupt.signal.aborted) return say('Už uklízím, chvíli strpení.');
    say(`Přerušeno (${signal}): ukončuji běžící job a uklízím (projekty Compose, dočasné checkouty, zámek).`);
    interrupt.abort(signal);
  });
}

// Běží buď lokální CI, nebo Actions, nikdy oboje: se zapnutým workflow by statusy visely vedle
// check runů z Actions se stejnými jmény. Ověří se na začátku, po čekání ve frontě a před
// každým zápisem statusu (status-writer.ts).
const GITHUB_MODE = 'Workflow ci.yml je na GitHubu zapnutý (režim github), lokální CI proto nic nespustí ani nezapíše.\nPřepni na lokální CI: node scripts/ci-mode.ts local';
const repository = await repoName(tools);
if ((await readMode(repository)) !== 'local') {
  console.error(GITHUB_MODE);
  process.exit(2);
}

const isPr = /^\d{1,6}$/.test(argument);
const queuedHead = isPr ? await prHead(repository, argument) : undefined;
const lock = await acquireLock(join(tmpdir(), 'remeslobot-ci-local.lock'), isPr ? `PR #${argument}` : `commit ${argument}`, say, interrupt.signal).catch((error: unknown) => {
  if (!interrupt.signal.aborted) throw error;
  say('Čekání zrušeno, nic se nespustilo ani nezapsalo.');
  process.exit(130);
});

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

// PR v konfliktu s cílovou větví: joby z ci.yml hlavy dostanou `error`, nic se nespustí.
async function refuseUnmergeable(error: UnmergeableError): Promise<number> {
  console.error(error.message);
  const writer = statusWriter(repository, error.headSha, () => console.error(GITHUB_MODE));
  const text = await capture({ file: 'git', args: ['show', `${error.headSha}:.github/workflows/ci.yml`], cwd: tools });
  const names = values.job ?? parseWorkflow(text, 'ci.yml', { baseSha: '' }).map((job) => job.name);
  for (const name of names) await writer.write('error', name, 'Nedoběhlo: PR nejde sloučit s cílovou větví (konflikt), lokální CI ho netestovalo');
  return writer.stopped ? 2 : 1;
}

async function runAll(target: Target): Promise<number> {
  const logDirectory = join(tools, '.ci-local/logs', target.statusSha.slice(0, 7));
  const logPath = (job: string): string => join(logDirectory, `${job}.log`);
  const shownLog = (path: string): string => relative(tools, path);
  const writer = statusWriter(repository, target.statusSha, () => {
    console.error(`${GITHUB_MODE}\nRežim se během běhu přepnul na github: končím, vlastní pending uzavřu a další statusy nezapisuji.`);
    interrupt.abort('přepnuto na github');
  });

  // Čistý checkout pro každý job zvlášť, jako má každý job na Actions vlastní stroj.
  const runIsolated = async (job: Job, setup: Omit<ExecutorSetup, 'job' | 'checkout'>): Promise<JobResult> => {
    const checkout = await createCheckout(tools, target.checkoutSha);
    try {
      return await runJob(job, { setup: { ...setup, checkout }, logPath: logPath(job.name), interrupt: interrupt.signal, progress: (line) => say(`[${job.name}] ${line}`) });
    } finally {
      await checkout.remove().catch((error: unknown) => console.error(`Dočasný checkout ${checkout.path} se nesmazal: ${String(error)}`));
    }
  };

  // Konfigurace (ci.yml, docker-compose.yml) se čte z vlastního checkoutu testovaného commitu.
  let reference: TemporaryCheckout | undefined;
  let crashed = false;
  const results: JobResult[] = [];
  const started = Date.now();
  try {
    reference = await createCheckout(tools, target.checkoutSha);
    const jobs = selectJobs(loadWorkflow(join(reference.path, '.github/workflows/ci.yml'), { baseSha: target.baseSha }));
    for (const volume of ['remeslobot-composer-cache', 'remeslobot-ci-local-pnpm']) {
      await capture({ file: 'docker', args: ['volume', 'create', volume], env: hostEnv() });
    }
    const apiImage = (await composeConfig(reference.path, interrupt.signal)).test?.image;
    if (!apiImage) throw new Error('docker-compose.yml commitu nemá image služby test.');
    const setup = { override, runnerImage: runnerImage(tools, reference.path, apiImage) };
    mkdirSync(logDirectory, { recursive: true });
    for (const job of jobs) await writer.write('pending', job.name, 'Čeká ve frontě lokálního CI');

    for (const job of jobs) {
      if (interrupt.signal.aborted) {
        results.push({ job: job.name, outcome: 'error', durationMs: 0, cause: 'přerušeno před startem', logPath: logPath(job.name) });
      } else {
        say(`\n[${job.name}] start, log ${shownLog(logPath(job.name))}`);
        await writer.write('pending', job.name, 'Běží v lokálním CI');
        results.push(await runIsolated(job, setup));
      }
      const result = results.at(-1)!;
      await writer.write(result.outcome, job.name, describe(result, shownLog(result.logPath)));
    }
  } catch (error) {
    crashed = true;
    console.error(`Lokální CI selhalo: ${error instanceof Error ? error.message : String(error)}`);
  } finally {
    // Žádný job nesmí zůstat v PR na `pending`.
    await writer.closeUnfinished('Nedoběhlo: lokální CI skončilo chybou (viz výstup skriptu)');
    await reference?.remove().catch((error: unknown) => console.error(`Dočasný checkout se nesmazal: ${String(error)}`));
  }

  if (results.length) say(`\n${summary(results, (result) => shownLog(result.logPath))}\n\nCelkem ${Math.round((Date.now() - started) / 1000)} s.`);
  if (target.pr !== undefined) await checkHead(target);
  if (writer.errors) console.error(`${writer.errors} statusů se nepodařilo zapsat.`);
  if (writer.stopped) return 2;
  if (interrupt.signal.aborted) return 130;
  return crashed || writer.errors || results.some((result) => result.outcome !== 'success') ? 1 : 0;
}

// Statusy patří testované hlavě; nový push do PR během běhu je nemá a běh se opakuje.
async function checkHead(target: Target): Promise<void> {
  try {
    const head = await prHead(repository, target.pr!);
    if (head !== target.statusSha) console.error(`Hlava PR #${target.pr} se během běhu změnila na ${head.slice(0, 7)}; statusy jsou u ${target.statusSha.slice(0, 7)}. Spusť lokální CI znovu.`);
  } catch (error) {
    console.error(`Hlavu PR #${target.pr} se po běhu nepodařilo ověřit, statusy jsou u ${target.statusSha.slice(0, 7)}: ${error instanceof Error ? error.message : String(error)}`);
  }
}

async function main(): Promise<number> {
  // Ctrl-C před získáním zámku nic nespustí ani nezapíše.
  if (interrupt.signal.aborted) return 130;
  if ((await readMode(repository)) !== 'local') {
    console.error(GITHUB_MODE);
    return 2;
  }
  let target: Target;
  try {
    target = await resolveTarget(tools, repository, argument!, say);
  } catch (error) {
    if (error instanceof UnmergeableError) return refuseUnmergeable(error);
    throw error;
  }
  if (queuedHead !== undefined && queuedHead !== target.statusSha) {
    say(`Hlava PR #${argument} se během čekání ve frontě změnila z ${queuedHead.slice(0, 7)} na ${target.statusSha.slice(0, 7)}: testuje se nová hlava.`);
  }
  say(`Lokální CI: ${target.label} v ${repository}, základ ${target.baseSha.slice(0, 7)}.`);
  return runAll(target);
}

try {
  process.exitCode = await main();
} catch (error) {
  console.error(`Lokální CI selhalo: ${error instanceof Error ? error.message : String(error)}`);
  process.exitCode = 1;
} finally {
  lock.release();
}
