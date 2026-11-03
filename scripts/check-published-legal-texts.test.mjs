import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { spawnSync, execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const script = fileURLToPath(new URL('./check-published-legal-texts.mjs', import.meta.url));
const RECORD = 'apps/api/app/Domain/Users/LegalDocuments/published.json';

function fixture(t) {
  const root = mkdtempSync(join(tmpdir(), 'legal-texts-'));
  t.after(() => rmSync(root, { recursive: true, force: true }));
  const git = (...args) => execFileSync('git', args, { cwd: root, encoding: 'utf8' }).trim();
  git('init', '-q');
  git('config', 'user.email', 'test@example.com');
  git('config', 'user.name', 'Test');
  const record = (entries) => {
    const file = join(root, RECORD);
    mkdirSync(dirname(file), { recursive: true });
    writeFileSync(file, JSON.stringify(entries, null, 4) + '\n');
  };
  const commit = () => {
    git('add', '-A');
    git('commit', '-q', '--allow-empty', '-m', 'x');
    return git('rev-parse', 'HEAD');
  };
  const run = (base) => spawnSync(process.execPath, [script, base, root], { encoding: 'utf8' });
  return { record, commit, run };
}

test('nové znění se smí přidat, vydané zůstává', (t) => {
  const { record, commit, run } = fixture(t);
  record({ 'a/2026-11-03.1.cs.md': 'aaa' });
  const base = commit();
  record({ 'a/2026-11-03.1.cs.md': 'aaa', 'a/2026-11-04.1.cs.md': 'bbb' });
  assert.equal(run(base).status, 0);
});

test('změněný i smazaný otisk vydaného znění neprojde', (t) => {
  const { record, commit, run } = fixture(t);
  record({ 'a/2026-11-03.1.cs.md': 'aaa', 'b/2026-11-03.1.cs.md': 'bbb' });
  const base = commit();
  record({ 'a/2026-11-03.1.cs.md': 'ccc' });
  const result = run(base);
  assert.equal(result.status, 1);
  assert.match(result.stderr, /a\/2026-11-03\.1\.cs\.md: otisk vydaného znění se změnil/);
  assert.match(result.stderr, /b\/2026-11-03\.1\.cs\.md: vydané znění zmizelo/);
});

test('bez záznamu v základní revizi není co hlídat, neznámá revize je chyba', (t) => {
  const { record, commit, run } = fixture(t);
  const base = commit();
  record({ 'a/2026-11-03.1.cs.md': 'aaa' });
  assert.equal(run(base).status, 0);
  assert.equal(run('0000000000000000000000000000000000000000').status, 0);
  assert.equal(run('deadbeef').status, 1);
});
