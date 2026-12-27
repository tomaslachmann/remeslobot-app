import { readFileSync } from 'node:fs';
import { parse } from 'yaml';
import { condition, substitute, type Condition, type ExpressionContext } from './expressions.ts';

// Joby a kroky z .github/workflows/ci.yml, jediného zdroje příkazů CI (#402). Čte se jen to,
// co lokální CI umí provést stejně jako Actions; každý jiný klíč je chyba, ne tichý přeskok.

export type Step = {
  // Jméno kroku pro log a popis statusu: `name`, jinak první řádek `run`, jinak `uses`.
  label: string;
  run?: string;
  uses?: string;
  with: Record<string, string>;
  condition: Condition;
  env: Record<string, string>;
  // Cesta v checkoutu relativně ke kořeni repa (working-directory kroku nebo defaults jobu).
  workingDirectory: string;
};

export type Service = {
  image: string;
  env: Record<string, string>;
  ports: string[];
  // Volby `docker create` (healthcheck), lokálně je překládá scripts/ci-local/services.
  options?: string;
};

export type Job = {
  name: string;
  timeoutMinutes: number;
  env: Record<string, string>;
  services: Record<string, Service>;
  steps: Step[];
};

type Raw = Record<string, unknown>;

// `concurrency` řídí jen rušení běhů na Actions (#1237); lokální běh ho nepotřebuje.
const WORKFLOW_KEYS = ['name', 'on', 'concurrency', 'jobs'];
const JOB_KEYS = ['runs-on', 'timeout-minutes', 'env', 'defaults', 'services', 'steps'];
const STEP_KEYS = ['name', 'uses', 'with', 'run', 'if', 'env', 'working-directory'];
const SERVICE_KEYS = ['image', 'env', 'ports', 'options'];
// Runnery z ci.yml, které nahrazuje lokální runner (docker/ci-local/runner): ubuntu-latest
// a self-hosted Linux runnery RunsOn se štítkem vázaným na běh workflow
// (`runs-on=${{ github.run_id }}/klíč=hodnota/…`, https://runs-on.com/configuration/job-labels/).
// Lokálně běží všechny joby stejně; jiný runner, i RunsOn s obrazem nebo runnerem Windows či
// macOS, je chyba.
const GITHUB_RUNNER = 'ubuntu-latest';
// Mezery uvnitř `${{ }}` jako v expressions.ts.
const RUNS_ON_LABEL = /^runs-on=\$\{\{\s*github\.run_id\s*\}\}((?:\/[a-z][a-z0-9-]*=[^/\s]+)+)$/;
// Štítky RunsOn, které určují systém runneru.
const SYSTEM_LABELS = ['image', 'runner'];
const NON_LINUX = /windows|macos/i;

// Proč runner lokálně nejde, nebo undefined, když jde.
function runnerProblem(value: unknown): string | undefined {
  if (value === GITHUB_RUNNER) return undefined;
  const labels = typeof value === 'string' ? RUNS_ON_LABEL.exec(value)?.[1] : undefined;
  if (labels === undefined) return `lokální CI umí jen ${GITHUB_RUNNER} a štítky RunsOn runs-on=\${{ github.run_id }}/…, ne „${typeof value === 'string' ? value : JSON.stringify(value)}“.`;
  const foreign = labels
    .slice(1)
    .split('/')
    .find((label) => {
      const [key = '', setting = ''] = label.split('=');
      return SYSTEM_LABELS.includes(key) && NON_LINUX.test(setting);
    });
  return foreign === undefined ? undefined : `lokální CI umí jen linuxové runnery, štítek RunsOn „${foreign}“ není Linux.`;
}

function object(value: unknown, where: string): Raw {
  if (!value || typeof value !== 'object' || Array.isArray(value)) throw new Error(`${where}: očekáván objekt.`);
  return value as Raw;
}

function only(raw: Raw, allowed: string[], where: string): void {
  const unknown = Object.keys(raw).filter((key) => !allowed.includes(key));
  if (unknown.length) throw new Error(`${where}: lokální CI nezná ${unknown.join(', ')} (doplň podporu do scripts/ci-local).`);
}

function text(value: unknown, where: string): string {
  if (typeof value === 'string') return value;
  if (typeof value === 'number' || typeof value === 'boolean') return String(value);
  throw new Error(`${where}: očekáván text.`);
}

function strings(value: unknown, where: string, context: ExpressionContext): Record<string, string> {
  if (value === undefined) return {};
  const raw = object(value, where);
  return Object.fromEntries(Object.entries(raw).map(([key, item]) => [key, substitute(text(item, `${where}.${key}`), context, `${where}.${key}`)]));
}

function jobDirectory(raw: Raw, where: string): string {
  if (raw.defaults === undefined) return '.';
  const defaults = object(raw.defaults, `${where}.defaults`);
  only(defaults, ['run'], `${where}.defaults`);
  const run = object(defaults.run, `${where}.defaults.run`);
  only(run, ['working-directory'], `${where}.defaults.run`);
  return text(run['working-directory'], `${where}.defaults.run.working-directory`);
}

function step(value: unknown, where: string, directory: string, context: ExpressionContext): Step {
  const raw = object(value, where);
  only(raw, STEP_KEYS, where);
  if ((raw.run === undefined) === (raw.uses === undefined)) throw new Error(`${where}: krok má mít právě jedno z run a uses.`);
  const run = raw.run === undefined ? undefined : substitute(text(raw.run, `${where}.run`), context, `${where}.run`);
  const uses = raw.uses === undefined ? undefined : text(raw.uses, `${where}.uses`);
  const name = raw.name === undefined ? undefined : text(raw.name, `${where}.name`);
  const firstLine = run?.trim().split('\n')[0];
  return {
    label: name ?? firstLine ?? uses ?? '',
    ...(run === undefined ? {} : { run }),
    ...(uses === undefined ? {} : { uses }),
    with: strings(raw.with, `${where}.with`, context),
    condition: condition(raw.if === undefined ? undefined : text(raw.if, `${where}.if`), where),
    env: strings(raw.env, `${where}.env`, context),
    workingDirectory: raw['working-directory'] === undefined ? directory : text(raw['working-directory'], `${where}.working-directory`),
  };
}

function service(value: unknown, where: string, context: ExpressionContext): Service {
  const raw = object(value, where);
  only(raw, SERVICE_KEYS, where);
  if (raw.ports !== undefined && !Array.isArray(raw.ports)) throw new Error(`${where}.ports: očekáván seznam.`);
  const ports = (raw.ports ?? []).map((port, index) => text(port, `${where}.ports[${index}]`));
  return {
    image: text(raw.image, `${where}.image`),
    env: strings(raw.env, `${where}.env`, context),
    ports,
    ...(raw.options === undefined ? {} : { options: text(raw.options, `${where}.options`) }),
  };
}

function job(name: string, value: unknown, context: ExpressionContext): Job {
  const where = `jobs.${name}`;
  const raw = object(value, where);
  only(raw, JOB_KEYS, where);
  const problem = runnerProblem(raw['runs-on']);
  if (problem !== undefined) throw new Error(`${where}.runs-on: ${problem}`);
  const timeout = raw['timeout-minutes'];
  if (typeof timeout !== 'number' || timeout <= 0) throw new Error(`${where}.timeout-minutes: očekáváno kladné číslo (bez něj by job mohl viset 6 h).`);
  if (!Array.isArray(raw.steps) || !raw.steps.length) throw new Error(`${where}.steps: očekáván neprázdný seznam.`);
  const directory = jobDirectory(raw, where);
  const services = raw.services === undefined ? {} : object(raw.services, `${where}.services`);
  return {
    name,
    timeoutMinutes: timeout,
    env: strings(raw.env, `${where}.env`, context),
    services: Object.fromEntries(Object.entries(services).map(([key, item]) => [key, service(item, `${where}.services.${key}`, context)])),
    steps: raw.steps.map((item, index) => step(item, `${where}.steps[${index}]`, directory, context)),
  };
}

// Celá sada Integration rozdělená na runnery GitHubu (#2555). Lokálně ji celou pouští job api.
const SHARDED_JOB = 'integration';
const SHARDED_IF = "${{ github.event_name != 'pull_request' && github.event_name != 'push' }}";

// Lokální režim nepoužívá GitHub kontext ani výstupy filtru. Pro tento známý filtr
// zvolí bezpečný výsledek: všechny joby běží, stejně jako při chybě filtru.
function localJobs(all: Raw): [string, unknown][] {
  const { [SHARDED_JOB]: sharded, ...jobs } = all;
  if (sharded !== undefined && object(sharded, `jobs.${SHARDED_JOB}`).if !== SHARDED_IF) {
    throw new Error(`jobs.${SHARDED_JOB}: lokální CI vynechá jen job mimo PR a push.`);
  }
  if (jobs.changes === undefined) return Object.entries(jobs);
  const changes = object(jobs.changes, 'jobs.changes');
  const outputs = object(changes.outputs, 'jobs.changes.outputs');
  if (changes.if !== "github.event_name == 'pull_request'" || Object.keys(outputs).sort().join(',') !== 'api,compose,evals-judge,js') {
    throw new Error('jobs.changes: lokální CI zná jen filtr cest pro api, compose, js a evals-judge.');
  }

  return Object.entries(jobs).filter(([name]) => name !== 'changes').map(([name, value]) => {
    if (!Object.hasOwn(outputs, name)) return [name, value];
    const { needs, if: jobIf, ...rest } = object(value, `jobs.${name}`);
    const expected = "${{ !cancelled() && (github.event_name != 'pull_request' || needs.changes.result != 'success' || needs.changes.outputs." + name + " != 'false') }}";
    if (outputs[name] !== '${{ steps.paths.outputs.' + name + ' }}' || needs !== 'changes' || jobIf !== expected) {
      throw new Error(`jobs.${name}: lokální CI nezná tuto vazbu na filtr cest.`);
    }
    return [name, rest];
  });
}

// Joby workflow v pořadí z textu (`where` je jméno pro chyby) s dosazenými výrazy z kontextu.
export function parseWorkflow(text: string, where: string, context: ExpressionContext): Job[] {
  const raw = object(parse(text, { uniqueKeys: true }), where);
  only(raw, WORKFLOW_KEYS, where);
  return localJobs(object(raw.jobs, `${where}: jobs`)).map(([name, value]) => job(name, value, context));
}

export function loadWorkflow(path: string, context: ExpressionContext): Job[] {
  return parseWorkflow(readFileSync(path, 'utf8'), path, context);
}
