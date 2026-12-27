import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { readOverview } from './overview.ts';

function directory(t: TestContext, content?: string): string {
  const path = mkdtempSync(join(tmpdir(), 'nightly-'));
  t.after(() => rmSync(path, { recursive: true, force: true }));
  if (content !== undefined) writeFileSync(join(path, 'failures.json'), content);
  return path;
}

test('čitelný přehled vrátí spadlé testy', (t) => {
  const failure = { test: 'it x', file: 'tests/A.php', message: 'm' };
  assert.deepEqual(readOverview(directory(t, JSON.stringify({ failures: [failure] }))), [failure]);
});

test('chybějící, prázdný, rozbitý nebo cizí přehled je null, ne výjimka', (t) => {
  for (const content of [undefined, '', 'PHP Fatal error: …', 'null', '{}']) {
    assert.equal(readOverview(directory(t, content)), null, String(content));
  }
});
