import { capture } from './process.ts';

export type StatusState = 'pending' | 'success' | 'failure' | 'error';

export type Status = {
  state: StatusState;
  // Jméno jobu přesně jako v ci.yml, aby status nahradil kontrolu z Actions.
  context: string;
  description: string;
};

// Zapíše status commitu (https://docs.github.com/rest/commits/statuses) přes `gh api`.
export async function postStatus(repository: string, sha: string, status: Status): Promise<void> {
  await capture({
    file: 'gh',
    args: ['api', '--method', 'POST', `repos/${repository}/statuses/${sha}`, '-f', `state=${status.state}`, '-f', `context=${status.context}`, '-f', `description=${status.description}`],
  });
}
