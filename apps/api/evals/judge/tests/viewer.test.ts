import assert from 'node:assert/strict';
import { execFileSync, spawn, spawnSync } from 'node:child_process';
import { once } from 'node:events';
import { chmodSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { connect, createServer, type AddressInfo } from 'node:net';
import { networkInterfaces, tmpdir } from 'node:os';
import { delimiter, join } from 'node:path';
import { test, type TestContext } from 'node:test';
import { fileURLToPath } from 'node:url';
import { evaluate } from 'promptfoo';
import { buildSuite } from '../src/suite.ts';
import { PROMPTFOO_ENTRY, PROMPTFOO_GUARDS, main, viewerEnv, type Options } from '../src/viewer/viewer.ts';
import { ANSWERS, COMPLETE, fakeSol, jobPromptfoo } from './fixtures.ts';

/*
 * Lokální prohlížeč výsledků (#717): skutečný `promptfoo import` a `view` na nainstalované verzi, místo `gh`
 * stub s artefaktem. Bez klíče a bez volání modelu. Test „poslouchá jen na 127.0.0.1“ hlídá preload, až se
 * promptfoo povýší.
 */

jobPromptfoo();

function temporary(t: TestContext, prefix: string): string {
  const directory = mkdtempSync(join(tmpdir(), prefix));
  t.after(() => rmSync(directory, { recursive: true, force: true }));

  return directory;
}

/** Prostředí se stubem `gh`, který do `--dir` dá artefakt a zapíše své argumenty. */
function ghStub(t: TestContext, artifact: string) {
  const directory = temporary(t, 'gh-stub-');
  const argsFile = join(directory, 'args');
  const stub = join(directory, 'gh');
  writeFileSync(stub, `#!/bin/sh\necho "$@" > '${argsFile}'\nwhile [ $# -gt 0 ]; do [ "$1" = --dir ] && dir=$2; shift; done\ncp '${artifact}' "$dir/judge-results.json"\n`);
  chmodSync(stub, 0o755);

  return { argsFile, env: { PATH: `${directory}${delimiter}${process.env.PATH}`, HOME: process.env.HOME } };
}

function stubEntry(t: TestContext, view: string): string {
  const entry = join(temporary(t, 'entry-stub-'), 'entry.ts');
  writeFileSync(entry, `if (process.argv.includes('view')) {\n${view}\n  setInterval(() => {}, 1000);\n}\n`);

  return entry;
}

async function freePort(): Promise<string> {
  const server = createServer().listen(0, '127.0.0.1');
  await once(server, 'listening');
  const { port } = server.address() as AddressInfo;
  server.close();

  return String(port);
}

const lanAddress = () => Object.values(networkInterfaces()).flat().find((address) => address?.family === 'IPv4' && !address.internal)?.address;

/** Spojení na adresu počítače v síti musí selhat; `null` = počítač žádnou síť nemá. */
async function reachableFromNetwork(port: string): Promise<boolean | null> {
  const host = lanAddress();
  if (host === undefined) {
    return null;
  }
  const socket = connect(Number(port), host);
  const connected = await Promise.race([once(socket, 'connect').then(() => true), once(socket, 'error').then(() => false)]).catch(() => false);
  socket.destroy();

  return connected;
}

async function exportedRun(t: TestContext): Promise<{ file: string; evalId: string }> {
  await evaluate({ ...buildSuite(COMPLETE, fakeSol(ANSWERS).judge), writeLatestResults: true }, { cache: false, maxConcurrency: 1 });
  const file = join(temporary(t, 'artifact-'), 'export.json');
  execFileSync(process.execPath, [PROMPTFOO_ENTRY, 'export', 'eval', 'latest', '-o', file], { stdio: 'pipe' });

  return { file, evalId: JSON.parse(readFileSync(file, 'utf8')).evalId };
}

test('prostředí promptfoo: jen ochrany a základ systému, žádný klíč', () => {
  const env = viewerEnv({ PATH: '/bin', HOME: '/h', OPENAI_API_KEY: 'k', ANTHROPIC_API_KEY: 'k', GH_TOKEN: 't', MY_SECRET: 's', PROMPTFOO_DISABLE_SHARING: '0' }, '/config');

  assert.deepEqual(env, { PATH: '/bin', HOME: '/h', ...PROMPTFOO_GUARDS, PROMPTFOO_CONFIG_DIR: '/config' });
});

test('špatné id běhu nic nespustí', async () => {
  for (const argv of [[], ['abc'], ['1;rm'], ['123', 'x']]) {
    assert.equal(await main(argv, {}, { entry: '/neexistuje', configDir: tmpdir() }), 1);
  }
});

test('příkaz je pod názvem `results`: `pnpm view` je vestavěný příkaz a skript by nespustil', () => {
  const { scripts } = JSON.parse(readFileSync(new URL('../package.json', import.meta.url), 'utf8')) as { scripts: Record<string, string> };
  assert.equal(scripts.results, 'node src/viewer/run.ts');
  assert.equal(scripts.view, undefined);

  const called = spawnSync('pnpm', ['results'], { cwd: fileURLToPath(new URL('..', import.meta.url)), encoding: 'utf8' });

  assert.equal(called.status, 1);
  assert.match(`${called.stdout}${called.stderr}`, /Použití: pnpm results <id běhu evals\.yml> \[port\]/);
});

test('skutečný promptfoo: stáhne běh, naimportuje ho, poslouchá jen na 127.0.0.1 a opakované otevření nevadí', async (t) => {
  const { file, evalId } = await exportedRun(t);
  const { argsFile, env } = ghStub(t, file);
  const configDir = temporary(t, 'view-');
  const port = await freePort();
  const open = (found: { url?: string; ids?: string[]; network?: boolean | null }, stop: AbortController): Options['open'] => async (url) => {
    const { data } = (await (await fetch(`${url}/api/results`)).json()) as { data: { evalId: string }[] };
    Object.assign(found, { url, ids: data.map((row) => row.evalId), network: await reachableFromNetwork(port) });
    stop.abort();
  };

  for (let attempt = 0; attempt < 2; attempt++) {
    const found: { url?: string; ids?: string[]; network?: boolean | null } = {};
    const stop = new AbortController();
    await main(['123456', port], { ...env, OPENAI_API_KEY: 'test-not-a-key' }, { configDir, open: open(found, stop), signal: stop.signal });

    assert.equal(found.url, `http://127.0.0.1:${port}`);
    assert.deepEqual(found.ids, [evalId]);
    assert.notEqual(found.network, true);
  }
  assert.equal(readFileSync(argsFile, 'utf8').trim(), `run download 123456 --repo tomaslachmann/remeslobot-app --name judge-results --dir ${readFileSync(argsFile, 'utf8').trim().split(' ').at(-1)}`);
});

async function refused(t: TestContext, view: string): Promise<void> {
  const artifact = join(temporary(t, 'artifact-'), 'export.json');
  writeFileSync(artifact, '{"evalId":"x"}');
  let opened = false;

  const code = await main(['1', '15599'], ghStub(t, artifact).env, {
    configDir: temporary(t, 'view-'),
    entry: stubEntry(t, view),
    timeoutMs: 1500,
    open: async () => {
      opened = true;
    },
  });

  assert.equal(code, 1);
  assert.equal(opened, false);
}

test('neotevřený prohlížeč není chyba: vypíše adresu a rozhraní běží dál', async (t) => {
  const artifact = join(temporary(t, 'artifact-'), 'export.json');
  writeFileSync(artifact, '{"evalId":"x"}');
  const written = t.mock.method(process.stderr, 'write');
  // Stub poběží déle než selhání `open`: kód 0 vznikne až jeho vlastním koncem.
  const view = "  process.send({ address: '127.0.0.1', port: 15598 });\n  setTimeout(() => process.exit(0), 400);";

  const code = await main(['1', '15598'], ghStub(t, artifact).env, {
    configDir: temporary(t, 'view-'),
    entry: stubEntry(t, view),
    open: async () => {
      throw new Error('open nejde spustit');
    },
  });

  assert.equal(code, 0);
  assert.ok(written.mock.calls.some((call) => String(call.arguments[0]).includes('http://127.0.0.1:15598')));
});

test('preload se neuplatnil (žádné hlášení): konec chybou a prohlížeč se neotevře', (t) => refused(t, ''));

test('hlášení s adresou do sítě: konec chybou a prohlížeč se neotevře', (t) => refused(t, "  process.send({ address: '0.0.0.0', port: 15599 });"));

test('předčasný konec promptfoo view: konec chybou a prohlížeč se neotevře', (t) => refused(t, '  process.exit(3);'));

const PRELOAD = fileURLToPath(new URL('../src/viewer/loopbackPreload.ts', import.meta.url));

for (const form of ['0', "0, '0.0.0.0'", "{ port: 0, host: '0.0.0.0' }", "0, '::'", '() => {}']) {
  test(`preload vnutí 127.0.0.1 i pro listen(${form})`, async () => {
    const script = `require('node:net').createServer().listen(${form}); setInterval(() => {}, 1000);`;
    const child = spawn(process.execPath, ['--disable-warning=ExperimentalWarning', '--import', PRELOAD, '-e', script], { stdio: ['ignore', 'inherit', 'inherit', 'ipc'] });

    const [message] = await once(child, 'message');
    child.kill();

    assert.equal((message as { address: string }).address, '127.0.0.1');
  });
}
