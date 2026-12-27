import { test } from 'node:test';
import assert from 'node:assert/strict';
import { reportNightlyRun, TITLE, type Api } from './report.ts';
import type { Failure } from '../red-main/decide.ts';

const url = 'https://github.com/owner/repo/actions/runs/1';
const failure = { test: 'it spočítá cenu', file: '/home/runner/work/r/r/apps/api/tests/Feature/PriceTest.php::it spočítá cenu', message: 'tajná zpráva aserce' };

function run(issues: { number: number; title: string }[], green: boolean, failures: Failure[] = []) {
  const calls: string[][] = [];
  const api: Api = (args) => {
    calls.push(args);
    return args[0] === '--paginate' ? issues.map((issue) => JSON.stringify(issue)).join('\n') : '';
  };
  reportNightlyRun(api, { repo: 'owner/repo', url, green, failures });
  const [list, ...writes] = calls;
  assert.match(list?.[1] ?? '', /state=open&creator=github-actions%5Bbot%5D/);
  return writes;
}

const body = (call: string[] | undefined): string => call?.find((arg) => arg.startsWith('body='))?.slice(5) ?? '';

test('pád bez otevřeného tiketu založí jeden se štítkem needs-triage', () => {
  const writes = run([{ number: 3, title: 'Jiný tiket' }], false, [failure]);
  assert.equal(writes.length, 1);
  assert.equal(writes[0]?.[0], 'repos/owner/repo/issues');
  assert.ok(writes[0]?.includes(`title=${TITLE}`));
  assert.ok(writes[0]?.includes('labels[]=needs-triage'));
  assert.match(body(writes[0]), /tests\/Feature\/PriceTest\.php — it spočítá cenu/);
  assert.match(body(writes[0]), new RegExp(url));
});

test('do tiketu nejde zpráva aserce ani cesta runneru', () => {
  const text = body(run([], false, [failure])[0]);
  assert.doesNotMatch(text, /tajná|home\/runner/);
});

test('opakovaný pád jen okomentuje nejstarší otevřený tiket', () => {
  const writes = run([{ number: 9, title: TITLE }, { number: 7, title: TITLE }], false, [failure]);
  assert.deepEqual(writes.map((call) => call[0]), ['repos/owner/repo/issues/7/comments']);
});

test('pád bez spadlých testů to řekne', () => {
  assert.match(body(run([], false)[0]), /Seznam padajících testů není/);
});

test('zelený běh otevřený tiket okomentuje a zavře', () => {
  const writes = run([{ number: 7, title: TITLE }, { number: 8, title: 'Jiný tiket' }], true);
  assert.deepEqual(writes.map((call) => call.slice(0, 3)), [
    ['repos/owner/repo/issues/7/comments', '-f', `body=Noční běh je zelený: ${url}`],
    ['-X', 'PATCH', 'repos/owner/repo/issues/7'],
  ]);
  assert.ok(writes[1]?.includes('state=closed'));
});

test('zelený běh bez tiketu nic nezapíše', () => {
  assert.deepEqual(run([], true), []);
});

test('dlouhý seznam se zkrátí pod strop tiketu, opakovaný test je jednou a zpětné apostrofy blok neukončí', () => {
  const many = Array.from({ length: 300 }, (_, index) => ({ test: `\`\`\`@owner ${index} ${'x'.repeat(400)}`, file: 'tests/A.php', message: '' }));
  const text = body(run([], false, [...many, ...many])[0]);
  assert.match(text, /Padající testy \(300\)/);
  assert.match(text, /a dalších 100 v běhu/);
  assert.match(text, /^````text$/m);
  assert.ok(text.length < 65_536);
});
