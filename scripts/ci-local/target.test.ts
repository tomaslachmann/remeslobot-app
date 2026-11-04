import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { resolveTarget, UnmergeableError } from './target.ts';
import { FAKE_REPO, fakeGh } from './test-support/fake-gh.ts';

const fast = { attempts: 2, delayMs: 1 };
const quiet = (): void => undefined;

// Origin s main, který po odbočení PR poskočil (PR je pozadu), a merge commitem PR jako na GitHubu.
function origin(t: TestContext) {
  const directory = mkdtempSync(join(tmpdir(), 'ci-target-'));
  t.after(() => rmSync(directory, { recursive: true, force: true }));
  const git = (cwd: string, ...args: string[]): string =>
    execFileSync('git', ['-c', 'user.name=Test', '-c', 'user.email=test@example.com', '-c', 'init.defaultBranch=main', ...args], { cwd, encoding: 'utf8' }).trim();
  const work = join(directory, 'work');
  git(directory, 'init', '--quiet', '--bare', 'origin.git');
  git(directory, 'init', '--quiet', work);
  const commit = (file: string, message: string): string => {
    writeFileSync(join(work, file), message);
    git(work, 'add', file);
    git(work, 'commit', '--quiet', '-m', message);
    return git(work, 'rev-parse', 'HEAD');
  };
  const start = commit('a.txt', 'start');
  git(work, 'checkout', '--quiet', '-b', 'feature');
  const head = commit('feature.txt', 'feature');
  git(work, 'checkout', '--quiet', 'main');
  const base = commit('main.txt', 'main po odbočení');
  git(work, 'checkout', '--quiet', '--detach', base);
  git(work, 'merge', '--quiet', '--no-edit', head);
  const merge = git(work, 'rev-parse', 'HEAD');
  git(work, 'remote', 'add', 'origin', join(directory, 'origin.git'));
  git(work, 'push', '--quiet', 'origin', 'main', `${merge}:refs/pull/1/merge`);
  const repo = join(directory, 'repo');
  git(directory, 'clone', '--quiet', join(directory, 'origin.git'), repo);
  return { repo, start, head, base, merge, git };
}

const pr = (head: string, base: string, mergeable = 'MERGEABLE') => ({ headRefOid: head, baseRefOid: base, baseRefName: 'main', mergeable });

test('PR pozadu za main: testuje merge commit s main, statusy jdou na hlavu', async (t) => {
  const { repo, head, base, merge, git } = origin(t);
  fakeGh(t, { state: 'disabled_manually', pr: pr(head, base) }).install();
  const target = await resolveTarget(repo, FAKE_REPO, '1', quiet, fast);
  assert.deepEqual({ status: target.statusSha, checkout: target.checkoutSha, base: target.baseSha, pr: target.pr }, { status: head, checkout: merge, base, pr: '1' });
  assert.equal(git(repo, 'show', `${target.checkoutSha}:main.txt`), 'main po odbočení');
});

test('PR v konfliktu se netestuje a nese hlavu pro status error', async (t) => {
  const { repo, head, base } = origin(t);
  fakeGh(t, { state: 'disabled_manually', pr: pr(head, base, 'CONFLICTING') }).install();
  await assert.rejects(resolveTarget(repo, FAKE_REPO, '1', quiet, fast), (error) => error instanceof UnmergeableError && error.headSha === head && /konflikt/.test(error.message));
});

test('chybějící merge commit bez konfliktu (mergeable UNKNOWN) je obecná chyba bez statusů, ne konflikt', async (t) => {
  const { repo, head, base } = origin(t);
  fakeGh(t, { state: 'disabled_manually', pr: pr(head, base, 'UNKNOWN') }).install();
  await assert.rejects(resolveTarget(repo, FAKE_REPO, '2', quiet, fast), (error) => {
    assert.ok(!(error instanceof UnmergeableError), 'žádný status error');
    assert.match((error as Error).message, /zatím nemá merge commit \(refs\/pull\/2\/merge, mergeable: UNKNOWN\)/);
    assert.doesNotMatch((error as Error).message, /konflikt/);
    return true;
  });
});

test('zastaralý merge commit, který GitHub při dalším pokusu přepočítá, se otestuje', async (t) => {
  const { repo, start, head, base, merge } = origin(t);
  const gh = fakeGh(t, { state: 'disabled_manually', pr: pr(head, start, 'UNKNOWN'), nextPr: pr(head, base) });
  gh.install();
  const target = await resolveTarget(repo, FAKE_REPO, '1', quiet, fast);
  assert.equal(target.checkoutSha, merge);
  assert.equal(target.baseSha, base);
  assert.equal(gh.calls().filter((call) => call.startsWith('pr view')).length, 2);
});

test('zastaralý merge commit (rodiče nesedí s hlavou a cílem) je chyba, ne tichý běh nad starým stavem', async (t) => {
  const { repo, head, start } = origin(t);
  fakeGh(t, { state: 'disabled_manually', pr: pr(head, start) }).install();
  await assert.rejects(resolveTarget(repo, FAKE_REPO, '1', quiet, fast), /neodpovídá hlavě .* ani po 2 pokusech/);
});

test('commit v main: testuje se sám a základem je první rodič; mimo main bez sloučení s hláškou', async (t) => {
  const { repo, start, head, base } = origin(t);
  const onMain = await resolveTarget(repo, FAKE_REPO, base, quiet, fast);
  assert.deepEqual([onMain.statusSha, onMain.checkoutSha, onMain.baseSha], [base, base, start]);
  const lines: string[] = [];
  const outside = await resolveTarget(repo, FAKE_REPO, head, (line) => lines.push(line), fast);
  assert.deepEqual([outside.checkoutSha, outside.baseSha], [head, base]);
  assert.match(lines.join('\n'), /není v main: testuje se bez sloučení/);
});
