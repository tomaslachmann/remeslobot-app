import type { Action } from './action.ts';

// Artefakty mají smysl jen na Actions (podklad pro revert červeného main, #834); lokálně soubor
// zůstává v checkoutu.
export const uploadArtifact: Action = {
  uses: 'actions/upload-artifact@v4',
  inputs: ['name', 'path', 'retention-days'],
  async run(inputs, { log }) {
    log.write(`Artefakt ${inputs.name ?? ''} se lokálně nenahrává, soubor je v ${inputs.path ?? ''}.\n`);
  },
};
