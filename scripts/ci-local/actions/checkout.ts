import type { Action } from './action.ts';

// Checkout je dočasný git worktree testovaného commitu (scripts/ci-local/checkout.ts). Sdílí
// historii repa, takže fetch-depth: 0 (celá historie) platí vždy.
export const checkout: Action = {
  uses: 'actions/checkout@v4',
  inputs: ['fetch-depth'],
  async run(_inputs, { checkout, executor, log, signal }) {
    const head = await executor.capture('git rev-parse HEAD', signal);
    if (head !== checkout.sha) throw new Error(`checkout je na ${head.slice(0, 7)}, ne na ${checkout.sha.slice(0, 7)}`);
    log.write(`Checkout: dočasný worktree ${checkout.sha} s celou historií repa.\n`);
  },
};
