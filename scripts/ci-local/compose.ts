import { randomBytes } from 'node:crypto';
import type { Writable } from 'node:stream';
import { capture, run } from './process.ts';

// Izolovaný projekt Docker Compose jednoho jobu (#402): unikátní jméno, docker-compose.yml
// testovaného commitu a override z docker/ci-local, který nepublikuje porty na hostiteli
// a přidává runner. Každý job má vlastní projekt, jako má na Actions vlastní stroj.

export type ComposeProject = {
  name: string;
  // Kořen dočasného checkoutu (adresář projektu Compose).
  checkout: string;
  // Proměnné pro docker a docker compose: výřez prostředí hostitele a cesty pro override.
  env: NodeJS.ProcessEnv;
};

export type Checkout = {
  path: string;
  // Společný gitový adresář repa; runner ho potřebuje na stejné cestě kvůli git worktree.
  gitDir: string;
  sha: string;
};

// Z prostředí hostitele jen to, co potřebuje docker a shell; ne tajné hodnoty ze shellu
// uživatele ani proměnné, které by Compose dosadil do docker-compose.yml (runner Actions
// je má také čisté).
const HOST_VARIABLES = ['PATH', 'HOME', 'USER', 'LOGNAME', 'SHELL', 'TMPDIR', 'LANG', 'LC_ALL', 'DOCKER_HOST', 'DOCKER_CONTEXT', 'DOCKER_CONFIG', 'DOCKER_CERT_PATH', 'DOCKER_TLS_VERIFY'];

export function hostEnv(): NodeJS.ProcessEnv {
  return Object.fromEntries(HOST_VARIABLES.filter((name) => process.env[name] !== undefined).map((name) => [name, process.env[name]]));
}

// Jméno projektu: commit, job a náhodná přípona (zbytek po přerušeném běhu se nesrazí s novým).
function projectName(sha: string, job: string): string {
  const safeJob = job.toLowerCase().replace(/[^a-z0-9]+/g, '-');
  return `ci-local-${sha.slice(0, 7)}-${safeJob}-${randomBytes(2).toString('hex')}`;
}

// `files`: další soubory Compose po override (služba jobu z ci.yml).
export function composeProject(checkout: Checkout, job: string, override: string, runnerImage: string, files: string[] = []): ComposeProject {
  const name = projectName(checkout.sha, job);
  return {
    name,
    checkout: checkout.path,
    env: {
      ...hostEnv(),
      COMPOSE_PROJECT_NAME: name,
      COMPOSE_FILE: [`${checkout.path}/docker-compose.yml`, override, ...files].join(':'),
      CI_LOCAL_CHECKOUT: checkout.path,
      CI_LOCAL_GIT_DIR: checkout.gitDir,
      CI_LOCAL_RUNNER_IMAGE: runnerImage,
    },
  };
}

// Profil služeb runneru z override; job compose pouští `docker compose up` bez něj, aby runner
// nenaběhl mezi službami aplikace.
export const RUNNER_PROFILE = 'ci-local';

// Příkaz `docker compose` nad projektem (jméno a soubory bere z COMPOSE_* v env projektu).
export function compose(project: ComposeProject, ...args: string[]): { file: string; args: string[]; cwd: string; env: NodeJS.ProcessEnv } {
  return { file: 'docker', args: ['compose', ...args], cwd: project.checkout, env: project.env };
}

// Smaže kontejnery i volume projektu. Krátký timeout zastavení: workery mají jinak 210 s
// na dokončení jobu, tady se nic dokončovat nemusí.
export async function down(project: ComposeProject, output: Writable): Promise<void> {
  const code = await run(compose(project, '--profile', RUNNER_PROFILE, 'down', '--volumes', '--remove-orphans', '--timeout', '5'), output);
  if (code !== 0) throw new Error(`docker compose down projektu ${project.name} skončil kódem ${code}`);
}

export type ComposeService = { image?: string; environment?: Record<string, string> };

// Výsledná konfigurace docker-compose.yml commitu (bez override, se službou test z profilu).
export async function composeConfig(checkout: string, signal: AbortSignal): Promise<Record<string, ComposeService>> {
  const output = await capture(
    { file: 'docker', args: ['compose', '-f', `${checkout}/docker-compose.yml`, '--profile', 'test', 'config', '--format', 'json'], cwd: checkout, env: hostEnv() },
    signal,
  );
  return (JSON.parse(output) as { services: Record<string, ComposeService> }).services;
}
