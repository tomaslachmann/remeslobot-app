import { appendFileSync } from 'node:fs';
import { notRevertedComment, reapplyBody, revertedComment } from './comment.ts';
import { decide } from './decide.ts';
import { failures, must, parentState, pullRequestOf, run, workflowRun, type PullRequest } from './github.ts';

// Červený běh CI na main (#834): opakuje ho, pak vrátí PR, otevře nové a napíše důvod.
// Prostředí: GH_REPO, GH_TOKEN (token s právem na obsah, PR a workflow), RED_RUN_ID, DRY_RUN.
const repo = process.env.GH_REPO ?? '';
const runId = process.env.RED_RUN_ID ?? '';
const dryRun = process.env.DRY_RUN === 'true';

function summary(line: string): void {
  console.log(line);
  if (process.env.GITHUB_STEP_SUMMARY) appendFileSync(process.env.GITHUB_STEP_SUMMARY, `${line}\n`);
}

function git(...args: string[]): string {
  return must('git', args);
}

const PUSH_ATTEMPTS = 3;

// Revert na aktuální main; main se mezitím může posunout, proto push na pár pokusů.
function pushRevert(sha: string): string | null {
  const parents = git('show', '-s', '--format=%P', sha).split(' ');
  const mainline = parents.length > 1 ? ['-m', '1'] : [];
  for (let attempt = 0; attempt < PUSH_ATTEMPTS; attempt++) {
    git('fetch', 'origin', 'main');
    git('checkout', '--detach', 'origin/main');
    if (!run('git', ['revert', '--no-edit', ...mainline, sha]).ok) {
      run('git', ['revert', '--abort']);
      return null;
    }
    const revert = git('rev-parse', 'HEAD');
    if (run('git', ['push', 'origin', `${revert}:main`]).ok) return revert;
  }
  return null;
}

// Nové PR se stejnými změnami: revert revertu na větvi z main.
function reapply(revert: string, pull: PullRequest, body: string): string {
  const branch = `reapply/pr-${pull.number}`;
  git('checkout', '-b', branch, revert);
  git('revert', '--no-edit', revert);
  git('push', '--force', 'origin', branch);
  return must('gh', ['pr', 'create', '--repo', repo, '--base', 'main', '--head', branch, '--title', `Znovu: ${pull.title}`, '--body', body]);
}

const red = workflowRun(repo, runId);
const pull = pullRequestOf(repo, red.head_sha);
const parent = dryRun || red.run_attempt === 1 ? 'success' : await parentState(repo, git('rev-parse', `${red.head_sha}^`));
const found = failures(repo, runId, red.run_attempt);
const alreadyReverted = git('log', 'origin/main', `--grep=This reverts commit ${red.head_sha}`, '--format=%H') !== '';
const decision = decide({
  onMain: dryRun || (red.head_branch === 'main' && red.event === 'push'),
  attempt: dryRun ? Math.max(2, red.run_attempt) : red.run_attempt,
  failures: found,
  parent,
  alreadyReverted,
  pullRequest: pull?.number ?? null,
});

summary(`Běh ${red.html_url}, pokus ${red.run_attempt}, spadlých testů ${found.length}, PR ${pull?.number ?? 'žádné'}: ${JSON.stringify(decision)}`);

if (dryRun) {
  console.log('Zkušební běh, nic se nemění.');
} else if (decision.action === 'rerun') {
  must('gh', ['run', 'rerun', runId, '--repo', repo, '--failed']);
} else if (decision.action === 'notify' && pull) {
  must('gh', ['pr', 'comment', String(pull.number), '--repo', repo, '--body', notRevertedComment(decision.reason, red.html_url, found)]);
} else if (decision.action === 'revert' && pull) {
  const revert = pushRevert(red.head_sha);
  if (!revert) {
    must('gh', ['pr', 'comment', String(pull.number), '--repo', repo, '--body', notRevertedComment('revert má konflikt s novějšími commity na main nebo nešel pushnout', red.html_url, found)]);
  } else {
    const url = reapply(revert, pull, reapplyBody(pull.number, red.html_url, found));
    must('gh', ['pr', 'comment', String(pull.number), '--repo', repo, '--body', revertedComment(url, red.html_url, found)]);
    summary(`Vráceno commitem ${revert}, nové PR ${url}`);
  }
}
