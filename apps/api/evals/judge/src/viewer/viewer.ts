import { execFile, spawn, type ChildProcess } from 'node:child_process';
import { mkdirSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { homedir, tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { judgeKeyVariables } from '../providers/registry.ts';
import { record } from '../record.ts';

/**
 * Výsledek soudce z běhu `evals.yml` v prohlížeči promptfoo na tomhle počítači (#717): stáhne artefakt,
 * naimportuje ho a otevře rozhraní. Žádné volání modelu, promptfoo nedostane klíče a poslouchá jen na 127.0.0.1.
 */

const run = promisify(execFile);

export type Env = Record<string, string | undefined>;

const REPOSITORY = 'tomaslachmann/remeslobot-app';

const ARTIFACT = 'judge-results';

const ARTIFACT_FILE = 'judge-results.json';

const DEFAULT_PORT = '15500';

const LOOPBACK = '127.0.0.1';

const DIGITS = /^\d+$/;

/** Stejné `PROMPTFOO_*` jako job `judge` v evals.yml, shodu hlídá `scripts/workflows/evals.test.ts`. */
export const PROMPTFOO_GUARDS = {
  PROMPTFOO_DISABLE_TELEMETRY: '1',
  PROMPTFOO_DISABLE_UPDATE: '1',
  PROMPTFOO_DISABLE_REMOTE_GENERATION: 'true',
  PROMPTFOO_DISABLE_SHARING: '1',
  PROMPTFOO_CACHE_ENABLED: 'false',
  PROMPTFOO_INSECURE_SSL: 'false',
  PROMPTFOO_DISABLE_TEMPLATING: 'true',
  PROMPTFOO_MAX_EVAL_TIME_MS: '1200000',
};

export const PROMPTFOO_ENTRY = fileURLToPath(new URL('../../node_modules/promptfoo/dist/src/entrypoint.js', import.meta.url));

/** Výčtem povolených, ne odebíráním: klíč pod jakýmkoli jménem se k promptfoo nedostane. */
const INHERITED = ['PATH', 'HOME', 'TMPDIR', 'LANG', 'LC_ALL', 'TERM', 'USER'];

export function viewerEnv(env: Env, configDir: string): NodeJS.ProcessEnv {
  const inherited = Object.fromEntries(INHERITED.flatMap((name) => (env[name] === undefined ? [] : [[name, env[name]]])));

  return { ...inherited, ...PROMPTFOO_GUARDS, PROMPTFOO_CONFIG_DIR: configDir };
}

/** Čeká na hlášení preloadu; bez něj nebo s jinou adresou rozhraní nesmí zůstat běžet. */
export function waitForLoopback(child: ChildProcess, port: number, timeoutMs: number): Promise<void> {
  return new Promise((resolve, reject) => {
    const finish = (error?: Error) => {
      clearTimeout(timer);
      child.off('message', onMessage);
      child.off('exit', onExit);
      if (error === undefined) {
        resolve();
      } else {
        child.kill();
        reject(error);
      }
    };
    const onMessage = (message: unknown) => {
      const listening = record(message);
      if (listening.port === port) {
        finish(listening.address === LOOPBACK ? undefined : new Error(`rozhraní poslouchá na ${String(listening.address)}, ne na ${LOOPBACK}`));
      }
    };
    const onExit = () => finish(new Error('promptfoo view skončil dřív, než začal poslouchat'));
    const timer = setTimeout(() => finish(new Error('nepotvrzeno, že rozhraní poslouchá jen na 127.0.0.1')), timeoutMs);
    child.on('message', onMessage);
    child.once('exit', onExit);
  });
}

async function openBrowser(url: string): Promise<void> {
  await run(process.platform === 'darwin' ? 'open' : 'xdg-open', [url]);
}

export type Options = {
  configDir: string;
  entry: string;
  open: (url: string) => Promise<void>;
  signal?: AbortSignal;
  timeoutMs: number;
};

const DEFAULTS: Options = {
  // Mimo repo a společné všem worktree: porovnat jde jen běhy v jedné databázi.
  configDir: join(homedir(), '.remeslobot', 'promptfoo-view'),
  entry: PROMPTFOO_ENTRY,
  open: openBrowser,
  timeoutMs: 60_000,
};

async function importRun(runId: string, env: Env, options: Options): Promise<void> {
  const { configDir, entry } = options;
  const promptfoo = { cwd: configDir, env: viewerEnv(env, configDir) };
  // Klíče všech dodavatelů soudce z registru: `gh` je nepotřebuje.
  const ghEnv = Object.fromEntries(Object.entries(env).filter(([name]) => !judgeKeyVariables().includes(name)));
  const directory = mkdtempSync(join(tmpdir(), 'judge-results-'));
  try {
    await run('gh', ['run', 'download', runId, '--repo', REPOSITORY, '--name', ARTIFACT, '--dir', directory], { env: ghEnv });
    const file = join(directory, ARTIFACT_FILE);
    const { evalId } = record(JSON.parse(readFileSync(file, 'utf8')));
    const { stdout } = await run(process.execPath, [entry, 'list', 'evals', '--ids-only'], promptfoo);
    // Běh, který už tu je, se znovu neimportuje: `--force` by smazal místní hodnocení a komentáře.
    if (!stdout.split('\n').includes(String(evalId))) {
      await run(process.execPath, [entry, 'import', file], promptfoo);
    }
  } finally {
    rmSync(directory, { recursive: true, force: true });
  }
}

async function serve(port: string, env: Env, options: Options): Promise<number> {
  const { configDir, entry, open, signal, timeoutMs } = options;
  const preload = fileURLToPath(new URL('./loopbackPreload.ts', import.meta.url));
  // `cwd` mimo repo: promptfoo načítá `.env` z pracovní složky.
  const child = spawn(process.execPath, ['--disable-warning=ExperimentalWarning', '--import', preload, entry, 'view', '-n', '-p', port], {
    cwd: configDir,
    env: viewerEnv(env, configDir),
    stdio: ['ignore', 'inherit', 'inherit', 'ipc'],
    ...(signal && { signal }),
  });
  const closed = new Promise<number>((resolve) => {
    // Ne `close`: po `disconnect()` níž by Node `close` nevyvolal a příkaz by nikdy neskončil.
    child.once('exit', (code) => resolve(code ?? 0));
    child.once('error', () => resolve(1));
  });
  await waitForLoopback(child, Number(port), timeoutMs);
  child.disconnect();
  const url = `http://${LOOPBACK}:${port}`;
  // Rozhraní běží dál i bez otevřeného prohlížeče, stačí adresa.
  await open(url).catch(() => process.stderr.write(`Prohlížeč se nepodařilo otevřít, rozhraní běží na ${url}\n`));

  return closed;
}

/** Vrací kód ukončení. `overrides` jen pro testy. */
export async function main(argv: string[], env: Env, overrides: Partial<Options> = {}): Promise<number> {
  const [runId = '', port = DEFAULT_PORT] = argv;
  if (!DIGITS.test(runId) || !DIGITS.test(port)) {
    process.stderr.write('Použití: pnpm results <id běhu evals.yml> [port]\n');

    return 1;
  }
  const options = { ...DEFAULTS, ...overrides };
  try {
    mkdirSync(options.configDir, { recursive: true, mode: 0o700 });
    await importRun(runId, env, options);

    return await serve(port, env, options);
  } catch (error) {
    process.stderr.write(`Výsledek soudce nejde otevřít: ${error instanceof Error ? error.message : String(error)}\n`);

    return 1;
  }
}
