import { closeSync, openSync, readFileSync, unlinkSync, writeSync } from 'node:fs';
import { setTimeout as sleep } from 'node:timers/promises';

// Na stroji běží vždy jen jeden běh lokálního CI (#402): další čeká ve frontě, až zámek
// uvolní. Zámek procesu, který už neběží (pád, kill -9), se smaže.

type Holder = { pid: number; target: string; startedAt: string };

const POLL_MS = 5_000;

function alive(pid: number): boolean {
  try {
    process.kill(pid, 0);
    return true;
  } catch (error) {
    // EPERM: proces běží pod jiným uživatelem.
    return (error as NodeJS.ErrnoException).code === 'EPERM';
  }
}

function holder(path: string): Holder | undefined {
  try {
    return JSON.parse(readFileSync(path, 'utf8')) as Holder;
  } catch {
    // Zámek mezitím zmizel nebo se zrovna zapisuje.
    return undefined;
  }
}

function tryCreate(path: string, target: string): boolean {
  let descriptor: number;
  try {
    descriptor = openSync(path, 'wx');
  } catch (error) {
    if ((error as NodeJS.ErrnoException).code === 'EEXIST') return false;
    throw error;
  }
  writeSync(descriptor, JSON.stringify({ pid: process.pid, target, startedAt: new Date().toISOString() } satisfies Holder));
  closeSync(descriptor);
  return true;
}

export type Lock = { release(): void };

// Počká na zámek; `say` dostane hlášku o čekání jednou na každého držitele.
export async function acquireLock(path: string, target: string, say: (line: string) => void, signal: AbortSignal): Promise<Lock> {
  let announced: number | undefined;
  while (!tryCreate(path, target)) {
    signal.throwIfAborted();
    const current = holder(path);
    if (current && !alive(current.pid)) {
      say(`Mažu zastaralý zámek ${path}: běh PID ${current.pid} (${current.target}) už neběží.`);
      try {
        unlinkSync(path);
      } catch {
        // Smazal ho souběžně jiný čekající běh.
      }
      continue;
    }
    if (current && announced !== current.pid) {
      say(`Lokální CI už běží (PID ${current.pid}, ${current.target}, od ${current.startedAt}). Čekám, až doběhne; Ctrl-C čekání zruší.`);
      announced = current.pid;
    }
    await sleep(POLL_MS, undefined, { signal }).catch(() => undefined);
  }
  return {
    release() {
      if (holder(path)?.pid === process.pid) unlinkSync(path);
    },
  };
}
