import { capture } from './process.ts';

// Režim CI (#402, rozhodnutí zakladatele „běží buď lokál, nebo GitHub, nikdy oboje“). Jediný
// zdroj pravdy je stav workflow ci.yml na GitHubu: zapnutý = Actions (`github`), vypnutý =
// lokální CI se statusy (`local`). Žádná druhá proměnná, která by se mohla rozejít.
export type CiMode = 'local' | 'github';

export const WORKFLOW = 'ci.yml';

// Stavy workflow z REST API (https://docs.github.com/rest/actions/workflows#get-a-workflow).
// Vypnutý workflow nespouští běhy na žádnou událost, ať ho vypnul kdokoli nebo neaktivita.
const modes: Record<string, CiMode> = {
  active: 'github',
  disabled_manually: 'local',
  disabled_inactivity: 'local',
};

// Příkaz gh, který režim nastaví.
const switches: Record<CiMode, string> = {
  local: 'disable',
  github: 'enable',
};

export function isMode(value: string): value is CiMode {
  return Object.hasOwn(switches, value);
}

// Repo podle `gh` (vzdálené origin checkoutu).
export function repository(cwd: string): Promise<string> {
  return capture({ file: 'gh', args: ['repo', 'view', '--json', 'nameWithOwner', '--jq', '.nameWithOwner'], cwd });
}

export async function readMode(repo: string): Promise<CiMode> {
  const state = await capture({ file: 'gh', args: ['api', `repos/${repo}/actions/workflows/${WORKFLOW}`, '--jq', '.state'] });
  const mode = modes[state];
  if (!mode) throw new Error(`Workflow ${WORKFLOW} je ve stavu „${state}“, který režim CI nezná.`);
  return mode;
}

export async function setMode(repo: string, mode: CiMode): Promise<void> {
  await capture({ file: 'gh', args: ['workflow', switches[mode], WORKFLOW, '--repo', repo] });
}

// Co režim znamená, pro výpis.
export const descriptions: Record<CiMode, string> = {
  local: `local: workflow ${WORKFLOW} je na GitHubu vypnutý, kontroly PR zapisuje node scripts/ci-local.ts jako statusy.`,
  github: `github: workflow ${WORKFLOW} běží v GitHub Actions; lokální CI statusy nezapisuje.`,
};
