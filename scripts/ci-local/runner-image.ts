import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { Writable } from 'node:stream';
import { hostEnv } from './compose.ts';
import { run } from './process.ts';

// Image runneru (docker/ci-local/runner) nad image API testovaného commitu. Tag je otisk
// Dockerfile runneru a jména image API, takže změna kteréhokoli z nich postaví nový image.
export type RunnerImage = {
  name: string;
  ensure(log: Writable, signal: AbortSignal): Promise<void>;
};

async function exists(image: string, log: Writable, signal: AbortSignal): Promise<boolean> {
  return (await run({ file: 'docker', args: ['image', 'inspect', '--format', '{{.Id}}', image], env: hostEnv() }, log, signal)) === 0;
}

async function must(code: Promise<number>, what: string): Promise<void> {
  const result = await code;
  if (result !== 0) throw new Error(`${what} skončil kódem ${result}`);
}

// `tools`: kořen repa se skriptem; `checkout`: testovaný commit; `apiImage`: image služby test.
export function runnerImage(tools: string, checkout: string, apiImage: string): RunnerImage {
  const context = join(tools, 'docker/ci-local/runner');
  const hash = createHash('sha256').update(readFileSync(join(context, 'Dockerfile'))).update(`\n${apiImage}`).digest('hex');
  const name = `remeslobot-ci-runner:${hash.slice(0, 12)}`;
  let ready: Promise<void> | undefined;
  const build = async (log: Writable, signal: AbortSignal): Promise<void> => {
    if (await exists(name, log, signal)) return;
    // Image API chybí, když commit mění apps/api/Dockerfile: postaví ho Compose jako `pnpm dev`.
    if (!(await exists(apiImage, log, signal))) {
      await must(run({ file: 'docker', args: ['compose', '-f', `${checkout}/docker-compose.yml`, '--profile', 'test', 'build', 'test'], cwd: checkout, env: hostEnv() }, log, signal), 'build image API');
    }
    await must(run({ file: 'docker', args: ['build', '--build-arg', `API_IMAGE=${apiImage}`, '--tag', name, context], env: hostEnv() }, log, signal), 'build image runneru');
  };
  return {
    name,
    ensure(log, signal) {
      ready ??= build(log, signal);
      return ready;
    },
  };
}
