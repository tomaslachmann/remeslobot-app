import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { readOverviews } from './overview.ts';

// Stažené artefakty: jméno podsložky a obsah jejího failures.json.
function downloaded(t: TestContext, artifacts: Record<string, string>): string {
  const path = mkdtempSync(join(tmpdir(), 'nightly-'));
  t.after(() => rmSync(path, { recursive: true, force: true }));
  for (const [name, content] of Object.entries(artifacts)) {
    mkdirSync(join(path, name));
    writeFileSync(join(path, name, 'failures.json'), content);
  }
  return path;
}

const failure = (name: string) => ({ test: name, file: 'tests/A.php', message: 'm' });

test('sloučí spadlé testy a nedoběhlé části ze všech artefaktů', (t) => {
  const directory = downloaded(t, {
    'test-failures-1': JSON.stringify({ failures: [failure('a')], unfinished: [] }),
    'test-failures-1-integration-2': JSON.stringify({ failures: [failure('b')], unfinished: ['integration-3'] }),
  });
  assert.deepEqual(readOverviews(directory), {
    failures: [failure('a'), failure('b')],
    unfinished: ['test-failures-1-integration-2/integration-3'],
  });
});

test('prázdný, rozbitý nebo cizí přehled je nedoběhlý a ostatní se neztratí', (t) => {
  for (const content of ['', 'PHP Fatal error: …', 'null', '{}']) {
    const directory = downloaded(t, { bad: content, good: JSON.stringify({ failures: [failure('a')], unfinished: [] }) });
    assert.deepEqual(readOverviews(directory), { failures: [failure('a')], unfinished: ['bad'] }, content);
  }
});

test('bez artefaktů je přehled null', (t) => {
  const directory = downloaded(t, {});
  assert.equal(readOverviews(directory), null);
  assert.equal(readOverviews(join(directory, 'nic')), null);
});
