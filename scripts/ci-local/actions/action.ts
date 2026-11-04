import type { Writable } from 'node:stream';
import type { Checkout } from '../compose.ts';
import type { Executor } from '../executors/executor.ts';

export type ActionContext = {
  checkout: Checkout;
  executor: Executor;
  log: Writable;
  signal: AbortSignal;
};

// Lokální náhrada akce z `uses:` v ci.yml. Akce, kterou lokální CI nezná, je chyba ještě před
// během; náhrada nástroj nestahuje, jen ověří, že runner má verzi, kterou ci.yml chce.
export type Action = {
  uses: string;
  // Vstupy (`with:`), kterým náhrada rozumí; jiný vstup je chyba.
  inputs: readonly string[];
  // Nesoulad (jiná verze nástroje) vyhodí chybu s krátkou příčinou pro status.
  run(inputs: Record<string, string>, context: ActionContext): Promise<void>;
};
