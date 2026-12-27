import { fenced } from '../red-main/comment.ts';
import type { Failure } from '../red-main/decide.ts';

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
  green: boolean;
  failures: Failure[];
}

function testList(failures: Failure[]): string {
  const lines = failures.map(({ file, test }) => {
    // Pest píše do `file` i název testu za `::` a někdy absolutní cestu runneru.
    const path = (file.split('::')[0] ?? '').replace(/^.*\/apps\/api\//, '');
    return `${path} — ${test}`.replace(/\s+/g, ' ').slice(0, MAX_LINE);
  });
  const unique = [...new Set(lines)];
  if (unique.length === 0) {
    return 'Seznam padajících testů není: spadla jiná kontrola nebo job, příprava běhu, nebo běh přetekl časový limit.';
  }
  const hidden = unique.length - MAX_TESTS;
  return [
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
    '.[] | select(.pull_request == null) | {number, title}',
  ]);
  return output
    .split('\n')
    .filter((line) => line !== '')
    .map((line) => JSON.parse(line) as { number: number; title: string })
    .filter((issue) => issue.title === TITLE)
    .map((issue) => issue.number)
    .sort((a, b) => a - b);
}

function comment(api: Api, repo: string, issue: number, body: string): void {
  api([`repos/${repo}/issues/${issue}/comments`, '-f', `body=${body}`]);
}

export function reportNightlyRun(api: Api, { repo, url, green, failures }: NightlyRun): string {
  const tickets = openTickets(api, repo);
  if (green) {
    for (const issue of tickets) {
      comment(api, repo, issue, `Noční běh je zelený: ${url}`);
      api(['-X', 'PATCH', `repos/${repo}/issues/${issue}`, '-f', 'state=closed', '-f', 'state_reason=completed']);
    }
    return tickets.length === 0 ? 'Zelený běh, žádný otevřený tiket.' : `Zelený běh, zavřeno: #${tickets.join(', #')}.`;
  }
  const body = `Běh: ${url}\n\n${testList(failures)}`;
  const [existing] = tickets;
  if (existing !== undefined) {
    comment(api, repo, existing, body);
    return `Doplněn tiket #${existing}.`;
  }
  api([`repos/${repo}/issues`, '-f', `title=${TITLE}`, '-f', `body=${body}`, '-f', `labels[]=${LABEL}`]);
  return 'Založen tiket.';
}
