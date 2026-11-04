import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { Action } from './action.ts';

// pnpm/action-setup bez vstupu `version` bere verzi z packageManager v package.json; runner ji
// má přes corepack. Ověří se, že pnpm v runneru je přesně ta verze.
export const pnpmSetup: Action = {
  uses: 'pnpm/action-setup@v4',
  inputs: [],
  async run(_inputs, { checkout, executor, log, signal }) {
    const manifest = JSON.parse(readFileSync(join(checkout.path, 'package.json'), 'utf8')) as { packageManager?: string };
    const wanted = /^pnpm@(\d+\.\d+\.\d+)/.exec(manifest.packageManager ?? '')?.[1];
    if (!wanted) throw new Error('pnpm/action-setup: package.json nemá packageManager pnpm@verze');
    const actual = await executor.capture('pnpm --version', signal);
    if (actual !== wanted) throw new Error(`pnpm/action-setup: runner má pnpm ${actual}, package.json chce ${wanted}`);
    log.write(`pnpm ${actual}.\n`);
  },
};
