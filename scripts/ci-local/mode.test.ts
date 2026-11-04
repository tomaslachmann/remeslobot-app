import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { chmodSync, existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const REPO = 'owner/repo';

// Falešné `gh` bez sítě: stav workflow drží v souboru, každé volání zapíše do logu.
function fakeGh(t: TestContext, state: string) {
  const directory = mkdtempSync(join(tmpdir(), 'ci-mode-'));
  t.after(() => rmSync(directory, { recursive: true, force: true }));
  const stateFile = join(directory, 'state');
  const log = join(directory, 'calls');
  writeFileSync(stateFile, state);
  writeFileSync(
    join(directory, 'gh'),
    `#!/bin/bash
echo "$*" >> '${log}'
case "$*" in
  "repo view --json nameWithOwner --jq .nameWithOwner") echo '${REPO}' ;;
  "api repos/${REPO}/actions/workflows/ci.yml --jq .state") cat '${stateFile}' ;;
  "workflow disable ci.yml --repo ${REPO}") printf disabled_manually > '${stateFile}' ;;
  "workflow enable ci.yml --repo ${REPO}") printf active > '${stateFile}' ;;
  *) echo "nečekané volání gh: $*" >&2; exit 1 ;;
esac
`,
  );
  chmodSync(join(directory, 'gh'), 0o755);
  const run = (script: string, ...args: string[]) => {
    const result = spawnSync(process.execPath, [fileURLToPath(new URL(script, import.meta.url)), ...args], {
      encoding: 'utf8',
      env: { ...process.env, PATH: `${directory}:${process.env.PATH}` },
    });
    return { ...result, state: readFileSync(stateFile, 'utf8'), calls: existsSync(log) ? readFileSync(log, 'utf8').trim().split('\n') : [] };
  };
  return { run };
}

const switches = (calls: string[]) => calls.filter((call) => call.startsWith('workflow '));

test('bez argumentu vypíše režim podle stavu workflow a nic nemění', (t) => {
  const cases: [string, string][] = [
    ['active', 'github'],
    ['disabled_manually', 'local'],
    ['disabled_inactivity', 'local'],
  ];
  for (const [state, mode] of cases) {
    const result = fakeGh(t, state).run('../ci-mode.ts');
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.stdout, new RegExp(`^${mode}:`));
    assert.deepEqual(switches(result.calls), []);
  }
});

test('local workflow vypne, github ho zapne; stejný režim nic nevolá', (t) => {
  const toLocal = fakeGh(t, 'active').run('../ci-mode.ts', 'local');
  assert.equal(toLocal.status, 0, toLocal.stderr);
  assert.deepEqual(switches(toLocal.calls), [`workflow disable ci.yml --repo ${REPO}`]);
  assert.equal(toLocal.state, 'disabled_manually');
  assert.match(toLocal.stdout, /^local:/);

  const toGithub = fakeGh(t, 'disabled_manually').run('../ci-mode.ts', 'github');
  assert.deepEqual(switches(toGithub.calls), [`workflow enable ci.yml --repo ${REPO}`]);
  assert.equal(toGithub.state, 'active');
  assert.match(toGithub.stdout, /^github:/);

  const same = fakeGh(t, 'disabled_manually').run('../ci-mode.ts', 'local');
  assert.deepEqual(switches(same.calls), []);
});

test('neznámý režim ani neznámý stav workflow nic nepřepnou', (t) => {
  const wrong = fakeGh(t, 'active').run('../ci-mode.ts', 'both');
  assert.equal(wrong.status, 2);
  assert.deepEqual(wrong.calls, []);
  const unknown = fakeGh(t, 'disabled_fork').run('../ci-mode.ts', 'github');
  assert.notEqual(unknown.status, 0);
  assert.match(unknown.stderr, /ve stavu „disabled_fork“/);
  assert.deepEqual(switches(unknown.calls), []);
});

test('lokální CI se zapnutým workflow odmítne běžet dřív, než cokoli spustí nebo zapíše', (t) => {
  const result = fakeGh(t, 'active').run('../ci-local.ts', '406');
  assert.equal(result.status, 2);
  assert.match(result.stderr, /zapnutý \(režim github\).*\n.*node scripts\/ci-mode\.ts local/);
  assert.deepEqual(result.calls, ['repo view --json nameWithOwner --jq .nameWithOwner', `api repos/${REPO}/actions/workflows/ci.yml --jq .state`]);
});
