import { readMode } from './mode.ts';
import { postStatus, type StatusState } from './statuses.ts';

// Zápis statusů jednoho běhu. Před každým zápisem ověří režim: v režimu github už nic
// nezapíše (statusy by visely vedle check runů z Actions) a zavolá `onGithubMode`. Hlídá joby
// s `pending` bez výsledného statusu, aby po chybě skriptu žádný nezůstal viset.
export type StatusWriter = {
  write(state: StatusState, job: string, description: string): Promise<void>;
  // Výsledný `error` každému jobu, který má `pending` bez výsledku.
  closeUnfinished(description: string): Promise<void>;
  // Režim se během běhu přepnul na github.
  readonly stopped: boolean;
  // Kolik statusů se nepodařilo zapsat nebo ověřit.
  readonly errors: number;
};

export function statusWriter(repository: string, sha: string, onGithubMode: () => void): StatusWriter {
  const unfinished = new Set<string>();
  let stopped = false;
  let errors = 0;
  const write = async (state: StatusState, job: string, description: string): Promise<void> => {
    if (stopped) return;
    try {
      if ((await readMode(repository)) !== 'local') {
        stopped = true;
        onGithubMode();
        return;
      }
      await postStatus(repository, sha, { state, context: job, description });
      if (state === 'pending') unfinished.add(job);
      else unfinished.delete(job);
    } catch (error) {
      errors++;
      console.error(`Status ${job} (${state}) se nezapsal: ${error instanceof Error ? error.message : String(error)}`);
    }
  };
  return {
    write,
    async closeUnfinished(description) {
      for (const job of [...unfinished]) await write('error', job, description);
    },
    get stopped() {
      return stopped;
    },
    get errors() {
      return errors;
    },
  };
}
