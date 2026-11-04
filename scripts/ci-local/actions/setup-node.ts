import type { Action } from './action.ts';

// Node je v image runneru; ověří se hlavní verze z node-version. `cache: pnpm` nahrazuje
// volume se store pnpm (docker/ci-local/compose.yml).
export const setupNode: Action = {
  uses: 'actions/setup-node@v4',
  inputs: ['node-version', 'cache'],
  async run(inputs, { executor, log, signal }) {
    const wanted = inputs['node-version'];
    if (!wanted || !/^\d+$/.test(wanted)) throw new Error(`setup-node: lokální CI umí jen node-version s hlavní verzí, ne „${wanted ?? ''}“`);
    if (inputs.cache !== undefined && inputs.cache !== 'pnpm') throw new Error(`setup-node: lokální CI umí jen cache: pnpm`);
    const actual = await executor.capture('node --version', signal);
    if (actual.replace(/^v/, '').split('.')[0] !== wanted) throw new Error(`setup-node: runner má Node ${actual}, ci.yml chce ${wanted}`);
    log.write(`Node ${actual}${inputs.cache ? ', store pnpm ve volume remeslobot-ci-local-pnpm' : ''}.\n`);
  },
};
