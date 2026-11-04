import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { FAKE_REPO, fakeGh } from './test-support/fake-gh.ts';

function run(gh: ReturnType<typeof fakeGh>, script: string, ...args: string[]) {
  return spawnSync(process.execPath, [fileURLToPath(new URL(script, import.meta.url)), ...args], { encoding: 'utf8', env: { ...process.env, PATH: gh.path } });
}

const switches = (calls: string[]) => calls.filter((call) => call.startsWith('workflow '));

test('bez argumentu vypíše režim podle stavu workflow a nic nemění', (t) => {
  const cases: [string, string][] = [
    ['active', 'github'],
    ['disabled_manually', 'local'],
    ['disabled_inactivity', 'local'],
  ];
  for (const [state, mode] of cases) {
    const gh = fakeGh(t, { state });
    const result = run(gh, '../ci-mode.ts');
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.stdout, new RegExp(`^${mode}:`));
    assert.deepEqual(switches(gh.calls()), []);
  }
});

test('local workflow vypne, github ho zapne; stejný režim nic nevolá', (t) => {
  const toLocal = fakeGh(t, { state: 'active' });
  const local = run(toLocal, '../ci-mode.ts', 'local');
  assert.equal(local.status, 0, local.stderr);
  assert.deepEqual(switches(toLocal.calls()), [`workflow disable ci.yml --repo ${FAKE_REPO}`]);
  assert.equal(toLocal.state(), 'disabled_manually');
  assert.match(local.stdout, /^local:/);

  const toGithub = fakeGh(t, { state: 'disabled_manually' });
  assert.match(run(toGithub, '../ci-mode.ts', 'github').stdout, /^github:/);
  assert.deepEqual(switches(toGithub.calls()), [`workflow enable ci.yml --repo ${FAKE_REPO}`]);
  assert.equal(toGithub.state(), 'active');

  const same = fakeGh(t, { state: 'disabled_manually' });
  run(same, '../ci-mode.ts', 'local');
  assert.deepEqual(switches(same.calls()), []);
});

test('neznámý režim ani neznámý stav workflow nic nepřepnou', (t) => {
  const wrong = fakeGh(t, { state: 'active' });
  assert.equal(run(wrong, '../ci-mode.ts', 'both').status, 2);
  assert.deepEqual(wrong.calls(), []);
  const unknown = fakeGh(t, { state: 'disabled_fork' });
  const result = run(unknown, '../ci-mode.ts', 'github');
  assert.notEqual(result.status, 0);
  assert.match(result.stderr, /ve stavu „disabled_fork“/);
  assert.deepEqual(switches(unknown.calls()), []);
});

test('lokální CI se zapnutým workflow odmítne běžet dřív, než cokoli spustí nebo zapíše', (t) => {
  const gh = fakeGh(t, { state: 'active' });
  const result = run(gh, '../ci-local.ts', '406');
  assert.equal(result.status, 2);
  assert.match(result.stderr, /zapnutý \(režim github\).*\n.*node scripts\/ci-mode\.ts local/);
  assert.deepEqual(gh.calls(), ['repo view --json nameWithOwner --jq .nameWithOwner', `api repos/${FAKE_REPO}/actions/workflows/ci.yml --jq .state`]);
});
