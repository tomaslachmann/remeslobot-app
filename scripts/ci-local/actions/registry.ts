import type { Job } from '../workflow.ts';
import type { Action } from './action.ts';
import { checkout } from './checkout.ts';
import { pnpmSetup } from './pnpm-setup.ts';
import { setupNode } from './setup-node.ts';
import { setupPhp } from './setup-php.ts';
import { uploadArtifact } from './upload-artifact.ts';

const actions: Record<string, Action> = Object.fromEntries([checkout, setupNode, pnpmSetup, setupPhp, uploadArtifact].map((action) => [action.uses, action]));

export function action(uses: string, where = 'ci.yml'): Action {
  const found = actions[uses];
  if (!found) throw new Error(`${where}: lokální CI nezná akci ${uses} (doplň náhradu do scripts/ci-local/actions).`);
  return found;
}

// Každá akce i každý její vstup musí mít lokální náhradu; ověří se před během.
export function checkActions(job: Job): void {
  job.steps.forEach((step, index) => {
    if (step.uses === undefined) return;
    const where = `jobs.${job.name}.steps[${index}]`;
    const known = action(step.uses, where);
    const unknown = Object.keys(step.with).filter((input) => !known.inputs.includes(input));
    if (unknown.length) throw new Error(`${where}: náhrada ${step.uses} nezná vstup ${unknown.join(', ')}.`);
  });
}
