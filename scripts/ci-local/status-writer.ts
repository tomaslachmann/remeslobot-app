import { readMode } from './mode.ts';
import { postStatus, type StatusState } from './statuses.ts';

// Zápis statusů jednoho běhu. Před každým zápisem ověří režim: v režimu github už nový
// `pending` ani výsledek nezapíše (statusy by visely vedle check runů z Actions) a zavolá
// `onGithubMode`. Hlídá joby s `pending` bez výsledného statusu, aby žádný nezůstal viset.

// Uzavření vlastních `pending` po přepnutí na github: nejde o běh obojího, jen o konec statusů,
// které tenhle běh zapsal (smazat je API neumí).
export const STOPPED_FOR_GITHUB = 'Nedoběhlo: CI přepnuto na GitHub Actions, lokální běh zastaven';
export type StatusWriter = {
  write(state: StatusState, job: string, description: string): Promise<void>;
  // Výsledný `error` každému jobu, který má od tohoto běhu `pending` bez výsledku; po přepnutí
  // na github bez kontroly režimu a s popisem STOPPED_FOR_GITHUB.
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
  const post = async (state: StatusState, job: string, description: string, checkMode: boolean): Promise<void> => {
    try {
      if (checkMode && (await readMode(repository)) !== 'local') {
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
    async write(state, job, description) {
      if (!stopped) await post(state, job, description, true);
    },
    async closeUnfinished(description) {
      for (const job of [...unfinished]) await post('error', job, stopped ? STOPPED_FOR_GITHUB : description, !stopped);
    },
    get stopped() {
      return stopped;
    },
    get errors() {
      return errors;
    },
  };
}
