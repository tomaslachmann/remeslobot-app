import type { Writable } from 'node:stream';
import type { Checkout, ComposeService } from '../compose.ts';
import type { RunnerImage } from '../runner-image.ts';
import type { Job } from '../workflow.ts';

// Krok `run` připravený k provedení: skript, složka relativně ke kořeni checkoutu a proměnné
// jobu a kroku z ci.yml.
export type StepCommand = {
  script: string;
  workingDirectory: string;
  env: Record<string, string>;
};

// Místo, kde běží kroky jednoho jobu (náhrada stroje Actions). Každý job má vlastní projekt
// Compose a `stop` ho vždy smaže i s volume.
export type Executor = {
  // Kde job běží, pro log.
  description: string;
  start(log: Writable, signal: AbortSignal): Promise<void>;
  // Pustí skript jako Actions (`bash -e`) a vrátí návratový kód.
  exec(command: StepCommand, log: Writable, signal: AbortSignal): Promise<number>;
  // Výstup krátkého příkazu; mapování akcí jím ověřuje verze nástrojů.
  capture(script: string, signal: AbortSignal): Promise<string>;
  stop(log: Writable): Promise<void>;
};

export type ExecutorSetup = {
  job: Job;
  checkout: Checkout;
  // Cesta k docker/ci-local/compose.yml (z checkoutu skriptu, ne testovaného commitu).
  override: string;
  runnerImage: RunnerImage;
  // Konfigurace docker-compose.yml testovaného commitu.
  compose: Record<string, ComposeService>;
};

export type ExecutorFactory = (setup: ExecutorSetup) => Executor;

// Shell kroků `run` jako na Actions bez `shell:` (https://docs.github.com/actions/reference/workflow-syntax-for-github-actions#defaultsrunshell).
export function bash(script: string): { file: string; args: string[] } {
  return { file: 'bash', args: ['-e', '-c', script] };
}
