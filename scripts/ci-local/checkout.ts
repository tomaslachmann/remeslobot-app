import { mkdtempSync, realpathSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { Checkout } from './compose.ts';
import { capture } from './process.ts';

// Čistý dočasný checkout testovaného commitu: git worktree v dočasné složce. Nic z pracovní
// kopie (vendor/, node_modules, .env) se do něj nedostane.
export type TemporaryCheckout = Checkout & { remove(): Promise<void> };

export async function createCheckout(repo: string, sha: string): Promise<TemporaryCheckout> {
  // Skutečná cesta (na macOS /private/var/…): stejnou cestu dostane runner jako mount.
  const directory = realpathSync(mkdtempSync(join(tmpdir(), 'remeslobot-ci-local-')));
  const path = join(directory, 'checkout');
  const gitDir = await capture({ file: 'git', args: ['rev-parse', '--path-format=absolute', '--git-common-dir'], cwd: repo });
  await capture({ file: 'git', args: ['worktree', 'add', '--detach', '--quiet', path, sha], cwd: repo });
  return {
    path,
    gitDir: realpathSync(gitDir),
    sha,
    async remove() {
      await capture({ file: 'git', args: ['worktree', 'remove', '--force', path], cwd: repo }).catch(() => undefined);
      rmSync(directory, { recursive: true, force: true });
      await capture({ file: 'git', args: ['worktree', 'prune'], cwd: repo });
    },
  };
}
