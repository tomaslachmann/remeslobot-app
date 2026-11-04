import { capture } from './process.ts';

// Co se testuje: commit, základní revize pro výraz
// `github.event.pull_request.base.sha || github.event.before` a popis pro výpis.
export type Target = {
  sha: string;
  baseSha: string;
  label: string;
  // Číslo PR, když se testuje PR (kontrola, jestli se jeho hlava během běhu nezměnila).
  pr?: string;
};

// Aktuální hlava PR na GitHubu.
export async function prHead(repository: string, pr: string): Promise<string> {
  return capture({ file: 'gh', args: ['pr', 'view', pr, '--repo', repository, '--json', 'headRefOid', '--jq', '.headRefOid'] });
}

const git = (repo: string, ...args: string[]): Promise<string> => capture({ file: 'git', args, cwd: repo });

// PR: hlava a základ z GitHubu (base.sha jako v události pull_request). Commit: v main je
// základem jeho předchozí stav (první rodič, jako github.event.before u push), jinde špička
// origin/main, tedy cílová větev budoucího PR.
export async function resolveTarget(repo: string, repository: string, argument: string): Promise<Target> {
  await git(repo, 'fetch', '--quiet', 'origin');
  if (/^\d{1,6}$/.test(argument)) {
    const pr = JSON.parse(await capture({ file: 'gh', args: ['pr', 'view', argument, '--repo', repository, '--json', 'headRefOid,baseRefOid'] })) as { headRefOid: string; baseRefOid: string };
    await git(repo, 'fetch', '--quiet', 'origin', pr.headRefOid, pr.baseRefOid);
    return { sha: pr.headRefOid, baseSha: pr.baseRefOid, label: `PR #${argument} (${pr.headRefOid.slice(0, 7)})`, pr: argument };
  }
  const sha = await git(repo, 'rev-parse', '--verify', `${argument}^{commit}`);
  const onMain = await git(repo, 'merge-base', '--is-ancestor', sha, 'origin/main').then(() => true, () => false);
  const baseSha = onMain ? await git(repo, 'rev-parse', `${sha}^`).catch(() => '0'.repeat(40)) : await git(repo, 'rev-parse', 'origin/main');
  return { sha, baseSha, label: `commit ${sha.slice(0, 7)}` };
}
