import { setTimeout as sleep } from 'node:timers/promises';
import { capture } from './process.ts';

// Co se testuje. U PR jako actions/checkout při události pull_request: merge commit
// z refs/pull/<N>/merge (hlava sloučená s cílovou větví), statusy ale patří hlavě PR, kam je
// zapisují i check runy Actions.
export type Target = {
  // Commit, na který se zapisují statusy.
  statusSha: string;
  // Commit, který se checkoutuje a z něhož se čte ci.yml a docker-compose.yml.
  checkoutSha: string;
  // Hodnota výrazu `github.event.pull_request.base.sha || github.event.before || github.sha`.
  baseSha: string;
  label: string;
  pr?: string;
};

// PR je v konfliktu s cílovou větví (mergeable CONFLICTING): lokální CI ho netestuje a jobům
// zapíše `error`.
export class UnmergeableError extends Error {
  readonly headSha: string;
  constructor(message: string, headSha: string) {
    super(message);
    this.headSha = headSha;
  }
}

type PullRequest = { headRefOid: string; baseRefOid: string; baseRefName: string; mergeable: string };

// GitHub počítá merge commit až na vyžádání a po pushi do hlavy či cíle s prodlevou.
export type Retry = { attempts: number; delayMs: number };
const RETRY: Retry = { attempts: 10, delayMs: 3_000 };

const git = (repo: string, ...args: string[]): Promise<string> => capture({ file: 'git', args, cwd: repo });

function pullRequest(repository: string, pr: string): Promise<PullRequest> {
  return capture({ file: 'gh', args: ['pr', 'view', pr, '--repo', repository, '--json', 'headRefOid,baseRefOid,baseRefName,mergeable'] }).then(
    (output) => JSON.parse(output) as PullRequest,
  );
}

// Aktuální hlava PR na GitHubu.
export async function prHead(repository: string, pr: string): Promise<string> {
  return (await pullRequest(repository, pr)).headRefOid;
}

// Merge commit PR, jehož rodiči jsou přesně cíl a hlava; zastaralý se zkouší znovu.
async function mergeCommit(repo: string, repository: string, number: string, retry: Retry): Promise<{ pr: PullRequest; merge: string }> {
  for (let attempt = 1; ; attempt++) {
    const pr = await pullRequest(repository, number);
    const conflict = `PR #${number} nejde sloučit s ${pr.baseRefName} (konflikt), lokální CI ho netestuje. Vyřeš konflikt a pushni.`;
    if (pr.mergeable === 'CONFLICTING') throw new UnmergeableError(conflict, pr.headRefOid);
    const merge = (await git(repo, 'ls-remote', 'origin', `refs/pull/${number}/merge`)).split('\t')[0] ?? '';
    if (merge) {
      await git(repo, 'fetch', '--quiet', 'origin', pr.headRefOid, pr.baseRefOid, merge);
      const parents = (await git(repo, 'rev-list', '--parents', '--max-count=1', merge)).split(' ').slice(1);
      if (parents[0] === pr.baseRefOid && parents[1] === pr.headRefOid) return { pr, merge };
    }
    if (attempt >= retry.attempts) {
      // Chybějící merge commit bez konfliktu: GitHub ho ještě nespočítal (mergeable UNKNOWN),
      // není to vina PR, proto žádný status.
      if (!merge) throw new Error(`PR #${number} zatím nemá merge commit (refs/pull/${number}/merge, mergeable: ${pr.mergeable}) ani po ${retry.attempts} pokusech; GitHub ho nejspíš ještě počítá, zkus to za chvíli znovu.`);
      throw new Error(`Merge commit PR #${number} neodpovídá hlavě ${pr.headRefOid.slice(0, 7)} a cíli ${pr.baseRefOid.slice(0, 7)} ani po ${retry.attempts} pokusech; zkus to za chvíli znovu.`);
    }
    await sleep(retry.delayMs);
  }
}

// PR: merge commit a base.sha jako v události pull_request. Commit v main: ten commit
// a jeho první rodič (github.event.before u push). Jiný commit bez PR se testuje bez sloučení.
export async function resolveTarget(repo: string, repository: string, argument: string, say: (line: string) => void, retry = RETRY): Promise<Target> {
  await git(repo, 'fetch', '--quiet', 'origin');
  if (/^\d{1,6}$/.test(argument)) {
    const { pr, merge } = await mergeCommit(repo, repository, argument, retry);
    return {
      statusSha: pr.headRefOid,
      checkoutSha: merge,
      baseSha: pr.baseRefOid,
      label: `PR #${argument} (hlava ${pr.headRefOid.slice(0, 7)}, sloučení s ${pr.baseRefName} ${merge.slice(0, 7)})`,
      pr: argument,
    };
  }
  const sha = await git(repo, 'rev-parse', '--verify', `${argument}^{commit}`);
  const onMain = await git(repo, 'merge-base', '--is-ancestor', sha, 'origin/main').then(
    () => true,
    () => false,
  );
  if (!onMain) say(`Commit ${sha.slice(0, 7)} není v main: testuje se bez sloučení s main. Pro PR použij číslo PR.`);
  const baseSha = onMain ? await git(repo, 'rev-parse', `${sha}^`).catch(() => '0'.repeat(40)) : await git(repo, 'rev-parse', 'origin/main');
  return { statusSha: sha, checkoutSha: sha, baseSha, label: `commit ${sha.slice(0, 7)}` };
}
