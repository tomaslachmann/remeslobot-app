import { fenced } from '../red-main/comment.ts';
import type { Results } from '../ci/failures-file.ts';

// Tiket nočního běhu celé sady (#2532). Repo je veřejné: do tiketu jdou jen soubory a názvy
// spadlých testů a odkaz na běh, nic dalšího z logu (ani zprávy asercí).
export const TITLE = 'Noční sada API padá na main';
const LABEL = 'needs-triage';
// Jen tikety založené workflow: stejný název od kohokoli jiného se nekomentuje ani nezavírá.
const AUTHOR = encodeURIComponent('github-actions[bot]');
// Text tiketu i komentáře má strop 65 536 znaků.
const MAX_TESTS = 200;
const MAX_LINE = 250;

// Volání `gh api` s danými argumenty; vrací jeho výstup.
export type Api = (args: string[]) => string;

export interface NightlyRun {
  repo: string;
  url: string;
  runId: string;
  attempt: string;
  // Výsledek jobu se sadou (`needs.suite.result`); zelený je jen `success`, `cancelled` ne.
  result: string;
  // `null`: žádný přehled chyb není.
  results: Results | null;
}

function testList(results: Results | null): string {
  if (results === null) {
    return 'Přehled padajících testů chybí (příprava běhu, časový limit nebo jiný job). Podívej se do běhu.';
  }
  const { failures, unfinished } = results;
  const lines = failures.map(({ file, test }) => {
    // Pest píše do `file` i název testu za `::` a někdy absolutní cestu runneru.
    const path = (file.split('::')[0] ?? '').replace(/^.*\/apps\/api\//, '');
    return `${path} — ${test}`.replace(/\s+/g, ' ').slice(0, MAX_LINE);
  });
  const unique = [...new Set(lines)];
  const missing =
    unfinished.length === 0 ? [] : [`Bez výsledku, proces nedoběhl (artefakt/část): ${unfinished.map((name) => `\`${name}\``).join(', ')}.`];
  if (unique.length === 0) {
    return missing[0] ?? 'V přehledu není žádný padající test: spadla jiná kontrola nebo job.';
  }
  const hidden = unique.length - MAX_TESTS;
  return [
    ...missing,
    `Padající testy (${unique.length}):`,
    // Blok kódu: z názvu testu se nestane zmínka ani odkaz.
    fenced(unique.slice(0, MAX_TESTS).join('\n')),
    ...(hidden > 0 ? [`… a dalších ${hidden} v běhu.`] : []),
  ].join('\n\n');
}

function openTickets(api: Api, repo: string): number[] {
  const output = api([
    '--paginate',
    `repos/${repo}/issues?state=open&creator=${AUTHOR}&per_page=100`,
    '--jq',
    '.[] | {number, title, pull_request}',
  ]);
  return output
    .split('\n')
    .filter((line) => line !== '')
    .map((line) => JSON.parse(line) as { number: number; title: string; pull_request: unknown })
    // REST vrací mezi issues i PR.
    .filter((issue) => !issue.pull_request && issue.title === TITLE)
    .map((issue) => issue.number)
    .sort((a, b) => a - b);
}

function comment(api: Api, repo: string, issue: number, body: string): void {
  api([`repos/${repo}/issues/${issue}/comments`, '-f', `body=${body}`]);
}

// Joby, které v běhu nedoběhly v pořádku. Seznam jobů veřejného repa jde číst i bez práva
// `actions`; když to nevyjde, tiket vznikne bez jmen.
function failedJobs(api: Api, { repo, runId, attempt }: NightlyRun): string {
  let names: string[];
  try {
    names = api([
      '--paginate',
      `repos/${repo}/actions/runs/${runId}/attempts/${attempt}/jobs?per_page=100`,
      '--jq',
      '.jobs[] | select(.conclusion != null and .conclusion != "success" and .conclusion != "skipped") | "\\(.name) (\\(.conclusion))"',
    ])
      .split('\n')
      .filter((line) => line !== '');
  } catch (error) {
    console.warn(`Joby běhu se nepodařilo zjistit: ${String(error)}`);
    names = [];
  }
  return names.length === 0 ? 'Spadlý job se nepodařilo zjistit.' : `Nedoběhlo v pořádku: ${names.map((name) => `\`${name}\``).join(', ')}.`;
}

export function reportNightlyRun(api: Api, run: NightlyRun): string {
  const { repo, url, result, results } = run;
  const tickets = openTickets(api, repo);
  if (result === 'success') {
    for (const issue of tickets) {
      comment(api, repo, issue, `Noční běh je zelený: ${url}`);
      api(['-X', 'PATCH', `repos/${repo}/issues/${issue}`, '-f', 'state=closed', '-f', 'state_reason=completed']);
    }
    return tickets.length === 0 ? 'Zelený běh, žádný otevřený tiket.' : `Zelený běh, zavřeno: #${tickets.join(', #')}.`;
  }
  const body = [
    `Běh: ${url}`,
    ...(result === 'cancelled' ? ['Sada nedoběhla: běh je zrušený, nebo přetekl časový limit.'] : []),
    failedJobs(api, run),
    testList(results),
  ].join('\n\n');
  const [existing] = tickets;
  if (existing !== undefined) {
    comment(api, repo, existing, body);
    return `Doplněn tiket #${existing}.`;
  }
  api([`repos/${repo}/issues`, '-f', `title=${TITLE}`, '-f', `body=${body}`, '-f', `labels[]=${LABEL}`]);
  return 'Založen tiket.';
}
