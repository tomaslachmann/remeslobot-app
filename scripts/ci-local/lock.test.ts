import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { acquireLock } from './lock.ts';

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
