import { spawn } from 'node:child_process';
import type { Writable } from 'node:stream';

export type Command = {
  file: string;
  args: string[];
  cwd?: string;
  env?: NodeJS.ProcessEnv;
};

// Po SIGTERM dostane proces čas na úklid, pak SIGKILL.
const KILL_GRACE_MS = 10_000;

// Pustí příkaz, výstup (stdout i stderr) pošle do `output` a vrátí návratový kód. Přerušení
// (`signal`) proces ukončí; výsledek je pak nenulový. Vlastní skupina procesů (`detached`)
// znamená, že Ctrl-C z terminálu dostane jen tenhle skript a ten sám rozhodne, co ukončit.
export function run(command: Command, output: Writable, signal?: AbortSignal): Promise<number> {
  return new Promise((resolve, reject) => {
    if (signal?.aborted) return resolve(130);
    const child = spawn(command.file, command.args, {
      cwd: command.cwd,
      env: command.env ?? process.env,
      stdio: ['ignore', 'pipe', 'pipe'],
      detached: true,
    });
    child.stdout.pipe(output, { end: false });
    child.stderr.pipe(output, { end: false });
    let killTimer: NodeJS.Timeout | undefined;
    // Celé skupině procesů: bash kroku i příkazy, které pustil (docker compose …).
    const kill = (signalName: NodeJS.Signals): void => {
      try {
        if (child.pid !== undefined) process.kill(-child.pid, signalName);
      } catch {
        // Skupina už skončila.
      }
    };
    const stop = (): void => {
      kill('SIGTERM');
      killTimer = setTimeout(() => kill('SIGKILL'), KILL_GRACE_MS);
    };
    signal?.addEventListener('abort', stop, { once: true });
    child.on('error', reject);
    child.on('close', (code, killedBy) => {
      signal?.removeEventListener('abort', stop);
      if (killTimer) clearTimeout(killTimer);
      resolve(code ?? (killedBy ? 128 : 1));
    });
  });
}

// Pustí příkaz a vrátí jeho stdout; nenulový návratový kód je chyba s výstupem příkazu.
export function capture(command: Command, signal?: AbortSignal): Promise<string> {
  return new Promise((resolve, reject) => {
    const child = spawn(command.file, command.args, {
      cwd: command.cwd,
      env: command.env ?? process.env,
      stdio: ['ignore', 'pipe', 'pipe'],
      detached: true,
      signal,
    });
    let stdout = '';
    let stderr = '';
    child.stdout.on('data', (chunk: Buffer) => (stdout += chunk.toString()));
    child.stderr.on('data', (chunk: Buffer) => (stderr += chunk.toString()));
    child.on('error', reject);
    child.on('close', (code) => {
      if (code === 0) resolve(stdout.trim());
      else reject(new Error(`${command.file} ${command.args.join(' ')} skončil kódem ${code}: ${stderr.trim() || stdout.trim()}`));
    });
  });
}
