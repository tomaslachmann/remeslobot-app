import { spawnSync } from 'node:child_process';
import { readFileSync, mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { Failure, ParentState } from './decide.ts';

const WORKFLOW = 'CI';

export function run(command: string, args: string[]): { ok: boolean; stdout: string; stderr: string } {
  const result = spawnSync(command, args, { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
  return { ok: result.status === 0, stdout: result.stdout ?? '', stderr: result.stderr ?? '' };
}

export function must(command: string, args: string[]): string {
  const result = run(command, args);
  if (!result.ok) throw new Error(`${command} ${args.join(' ')}: ${result.stderr}`);
  return result.stdout.trim();
}

function api<T>(path: string): T {
  return JSON.parse(must('gh', ['api', path])) as T;
}

export interface WorkflowRun {
  id: number;
  head_sha: string;
  head_branch: string;
  event: string;
  run_attempt: number;
  conclusion: string | null;
  status: string;
  html_url: string;
  name: string;
}

export function workflowRun(repo: string, id: string): WorkflowRun {
  return api<WorkflowRun>(`repos/${repo}/actions/runs/${id}`);
}

// Spadlé testy z artefaktu pokusu; běh bez artefaktu žádný test neshodil.
export function failures(repo: string, id: string, attempt: number): Failure[] {
  const directory = mkdtempSync(join(tmpdir(), 'red-main-'));
  const download = run('gh', ['run', 'download', id, '--repo', repo, '--name', `test-failures-${attempt}`, '--dir', directory]);
  if (!download.ok) return [];
  return (JSON.parse(readFileSync(join(directory, 'failures.json'), 'utf8')) as { failures: Failure[] }).failures;
}

const SETTLE_POLLS = 60;
const SETTLE_DELAY_SECONDS = 30;

// Stav CI commitu před červeným; souběžně sloučené PR můžou běžet ještě teď, proto se čeká.
export async function parentState(repo: string, sha: string): Promise<ParentState> {
  for (let poll = 0; poll < SETTLE_POLLS; poll++) {
    const { workflow_runs: runs } = api<{ workflow_runs: WorkflowRun[] }>(`repos/${repo}/actions/runs?head_sha=${sha}&event=push`);
    const ci = runs.find((candidate) => candidate.name === WORKFLOW);
    if (!ci) return 'unknown';
    if (ci.status === 'completed') return ci.conclusion === 'success' ? 'success' : 'red';
    await new Promise((resolve) => setTimeout(resolve, SETTLE_DELAY_SECONDS * 1000));
  }
  return 'unknown';
}

export interface PullRequest {
  number: number;
  title: string;
}

export function pullRequestOf(repo: string, sha: string): PullRequest | null {
  const pulls = api<(PullRequest & { merge_commit_sha: string })[]>(`repos/${repo}/commits/${sha}/pulls`);
  return pulls.find((pull) => pull.merge_commit_sha === sha) ?? null;
}
