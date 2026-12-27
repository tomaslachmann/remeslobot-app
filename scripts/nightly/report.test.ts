import { test } from 'node:test';
import assert from 'node:assert/strict';
import { reportNightlyRun, TITLE, type Api } from './report.ts';
import type { Failure } from '../red-main/decide.ts';

const url = 'https://github.com/owner/repo/actions/runs/1';
const failure = { test: 'it spočítá cenu', file: '/home/runner/work/r/r/apps/api/tests/Feature/PriceTest.php::it spočítá cenu', message: 'tajná zpráva aserce' };

type Issue = { number: number; title: string; pull_request?: object };

function run(issues: Issue[], result: string, failures: Failure[] | null = [], jobs: string | Error = 'suite / api (failure)\n', unfinished: string[] = []) {
  const calls: string[][] = [];
  const api: Api = (args) => {
    calls.push(args);
    if (args[1]?.includes('/issues?')) return issues.map((issue) => JSON.stringify(issue)).join('\n');
    if (args[1]?.includes('/jobs?')) {
      if (jobs instanceof Error) throw jobs;
      return jobs;
    }
    return '';
  };
  reportNightlyRun(api, { repo: 'owner/repo', url, runId: '1', attempt: '2', result, results: failures && { failures, unfinished } });
  const [list, ...rest] = calls;
  const writes = rest.filter((call) => !call[1]?.includes('/jobs?'));
  assert.match(list?.[1] ?? '', /state=open&creator=github-actions%5Bbot%5D/);
  return writes;
}

const body = (call: string[] | undefined): string => call?.find((arg) => arg.startsWith('body='))?.slice(5) ?? '';

test('pád bez otevřeného tiketu založí jeden se štítkem needs-triage', () => {
  const writes = run([{ number: 3, title: 'Jiný tiket' }], 'failure', [failure]);
  assert.equal(writes.length, 1);
  assert.equal(writes[0]?.[0], 'repos/owner/repo/issues');
  assert.ok(writes[0]?.includes(`title=${TITLE}`));
  assert.ok(writes[0]?.includes('labels[]=needs-triage'));
  assert.match(body(writes[0]), /tests\/Feature\/PriceTest\.php — it spočítá cenu/);
  assert.match(body(writes[0]), new RegExp(url));
});

test('do tiketu nejde zpráva aserce ani cesta runneru', () => {
  const text = body(run([], 'failure', [failure])[0]);
  assert.doesNotMatch(text, /tajná|home\/runner/);
});

test('opakovaný pád jen okomentuje nejstarší otevřený tiket', () => {
  const writes = run([{ number: 9, title: TITLE }, { number: 7, title: TITLE }], 'failure', [failure]);
  assert.deepEqual(writes.map((call) => call[0]), ['repos/owner/repo/issues/7/comments']);
});

test('pád bez spadlých testů to řekne', () => {
  assert.match(body(run([], 'failure')[0]), /V přehledu není žádný padající test/);
});

test('tiket jmenuje nedoběhlé části vedle padajících testů', () => {
  const part = 'test-failures-1-integration-2/integration-3';
  const both = body(run([], 'failure', [failure], undefined, [part])[0]);
  assert.match(both, /proces nedoběhl \(artefakt\/část\): `test-failures-1-integration-2\/integration-3`/);
  assert.match(both, /Padající testy \(1\)/);
  const only = body(run([], 'failure', [], undefined, [part])[0]);
  assert.match(only, /proces nedoběhl/);
  assert.doesNotMatch(only, /není žádný padající test/);
});

test('chybějící přehled tiket nezastaví a tiket to řekne', () => {
  const text = body(run([], 'failure', null)[0]);
  assert.match(text, /Přehled padajících testů chybí/);
  assert.match(text, new RegExp(url));
});

test('cancelled není zelený: otevřený tiket se nezavře a doplní se, že sada nedoběhla', () => {
  const writes = run([{ number: 7, title: TITLE }], 'cancelled', null);
  assert.deepEqual(writes.map((call) => call[0]), ['repos/owner/repo/issues/7/comments']);
  assert.match(body(writes[0]), /Sada nedoběhla/);
});

test('tiket jmenuje spadlý job, a když ho nezjistí, vznikne i tak', () => {
  assert.match(body(run([], 'failure', [], 'suite / js (failure)\n')[0]), /Nedoběhlo v pořádku: `suite \/ js \(failure\)`/);
  assert.match(body(run([], 'failure', [], new Error('403'))[0]), /job se nepodařilo zjistit/);
});

test('zelený běh otevřený tiket okomentuje a zavře', () => {
  const writes = run([{ number: 7, title: TITLE }, { number: 8, title: 'Jiný tiket' }], 'success');
  assert.deepEqual(writes.map((call) => call.slice(0, 3)), [
    ['repos/owner/repo/issues/7/comments', '-f', `body=Noční běh je zelený: ${url}`],
    ['-X', 'PATCH', 'repos/owner/repo/issues/7'],
  ]);
  assert.ok(writes[1]?.includes('state=closed'));
});

test('zelený běh bez tiketu nic nezapíše', () => {
  assert.deepEqual(run([], 'success'), []);
});

test('dlouhý seznam se zkrátí pod strop tiketu, opakovaný test je jednou a zpětné apostrofy blok neukončí', () => {
  const many = Array.from({ length: 300 }, (_, index) => ({ test: `\`\`\`@owner ${index} ${'x'.repeat(400)}`, file: 'tests/A.php', message: '' }));
  const text = body(run([], 'failure', [...many, ...many])[0]);
  assert.match(text, /Padající testy \(300\)/);
  assert.match(text, /a dalších 100 v běhu/);
  assert.match(text, /^````text$/m);
  assert.ok(text.length < 65_536);
});

test('zelený běh zavře všechny otevřené tikety a pull request téhož názvu mine', () => {
  const writes = run([{ number: 7, title: TITLE }, { number: 8, title: TITLE, pull_request: {} }, { number: 9, title: TITLE }], 'success');
  assert.deepEqual(writes.filter((call) => call[0] === '-X').map((call) => call[2]), ['repos/owner/repo/issues/7', 'repos/owner/repo/issues/9']);
});
