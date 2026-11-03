import { execFileSync, spawnSync, type SpawnSyncReturns } from 'node:child_process';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import type { TestContext } from 'node:test';
import { fileURLToPath } from 'node:url';

// Dočasné gitové repo pro testy kontrol; po testu se smaže.
export function tempRepo(t: TestContext, prefix: string) {
  const root = mkdtempSync(join(tmpdir(), prefix));
  t.after(() => rmSync(root, { recursive: true, force: true }));
  const git = (...args: string[]): string => execFileSync('git', args, { cwd: root, encoding: 'utf8' }).trim();
  git('init', '-q');
  const write = (path: string, content: string): void => {
    const file = join(root, path);
    mkdirSync(dirname(file), { recursive: true });
    writeFileSync(file, content);
  };
  return { root, git, write };
}

// Pustí skript kontroly stejným Node jako testy.
export function runScript(script: URL, ...args: string[]): SpawnSyncReturns<string> {
  return spawnSync(process.execPath, [fileURLToPath(script), ...args], { encoding: 'utf8' });
}
