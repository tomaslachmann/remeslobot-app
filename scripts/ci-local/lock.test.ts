import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { acquireLock, removeStale } from './lock.ts';

function lockPath(t: TestContext): string {
  const directory = mkdtempSync(join(tmpdir(), 'ci-local-lock-'));
  t.after(() => rmSync(directory, { recursive: true, force: true }));
  return join(directory, 'ci.lock');
}

test('volný zámek: vezme ho, zapíše PID a uvolnění ho smaže', async (t) => {
  const path = lockPath(t);
  const lock = await acquireLock(path, 'PR #1', () => undefined, new AbortController().signal);
  assert.equal(JSON.parse(readFileSync(path, 'utf8')).pid, process.pid);
  lock.release();
  assert.equal(existsSync(path), false);
});

test('zámek procesu, který už neběží, smaže a vezme', async (t) => {
  const path = lockPath(t);
  const dead = spawnSync(process.execPath, ['-e', '']).pid;
  writeFileSync(path, JSON.stringify({ pid: dead, target: 'PR #2', startedAt: '2026-11-04T00:00:00Z' }));
  const lines: string[] = [];
  const lock = await acquireLock(path, 'PR #1', (line) => lines.push(line), new AbortController().signal);
  assert.match(lines.join('\n'), new RegExp(`zastaralý zámek .*PID ${dead} \\(PR #2\\)`));
  lock.release();
});

test('zámek běžícího procesu: čeká s jasnou hláškou, nespustí se souběžně', async (t) => {
  const path = lockPath(t);
  const holder = spawn(process.execPath, ['-e', 'setTimeout(() => {}, 60_000)']);
  t.after(() => holder.kill());
  writeFileSync(path, JSON.stringify({ pid: holder.pid, target: 'PR #2', startedAt: '2026-11-04T00:00:00Z' }));
  const lines: string[] = [];
  const cancel = new AbortController();
  const waiting = acquireLock(path, 'PR #1', (line) => lines.push(line), cancel.signal);
  setTimeout(() => cancel.abort(), 200);
  await assert.rejects(waiting);
  assert.match(lines.join('\n'), new RegExp(`Lokální CI už běží \\(PID ${holder.pid}, PR #2`));
  assert.equal(JSON.parse(readFileSync(path, 'utf8')).pid, holder.pid, 'cizí zámek zůstal');
});

test('převzetí zastaralého zámku nesmaže zámek, který mezitím vzal jiný běh', async (t) => {
  const path = lockPath(t);
  const dead = spawnSync(process.execPath, ['-e', '']).pid;
  const holder = spawn(process.execPath, ['-e', 'setTimeout(() => {}, 60_000)']);
  t.after(() => holder.kill());
  const live = JSON.stringify({ pid: holder.pid, target: 'PR #3', startedAt: '2026-11-04T00:00:00Z' });
  writeFileSync(path, JSON.stringify({ pid: dead, target: 'PR #2', startedAt: '2026-11-04T00:00:00Z' }));
  const cancel = new AbortController();
  // Mezi přečtením mrtvého zámku a jeho smazáním ho převezme jiný čekající běh.
  const say = (line: string): void => {
    if (line.startsWith('Mažu zastaralý zámek')) writeFileSync(path, live);
    if (line.startsWith('Lokální CI už běží')) cancel.abort();
  };
  await assert.rejects(acquireLock(path, 'PR #1', say, cancel.signal));
  assert.equal(readFileSync(path, 'utf8'), live, 'zámek živého běhu zůstal beze změny');
  assert.deepEqual(readdirSync(dirname(path)), ['ci.lock'], 'žádný přesunutý zámek nezůstal');
});

test('removeStale: zámek živého procesu vrátí na místo, mrtvý smaže', (t) => {
  const path = lockPath(t);
  const live = JSON.stringify({ pid: process.pid, target: 'PR #3', startedAt: '2026-11-04T00:00:00Z' });
  writeFileSync(path, live);
  removeStale(path, 999_999_999, () => undefined);
  assert.equal(readFileSync(path, 'utf8'), live);
  writeFileSync(path, JSON.stringify({ pid: 999_999_999, target: 'PR #2', startedAt: '2026-11-04T00:00:00Z' }));
  removeStale(path, 999_999_999, () => undefined);
  assert.deepEqual(readdirSync(dirname(path)), []);
});

test('přerušení před získáním volného zámku: nic nevezme ani nezapíše', async (t) => {
  const path = lockPath(t);
  const cancel = new AbortController();
  cancel.abort('SIGINT');
  await assert.rejects(acquireLock(path, 'PR #1', () => undefined, cancel.signal));
  assert.equal(existsSync(path), false);
});
