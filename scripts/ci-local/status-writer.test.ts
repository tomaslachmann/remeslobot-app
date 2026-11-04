import { test } from 'node:test';
import assert from 'node:assert/strict';
import { STOPPED_FOR_GITHUB, statusWriter } from './status-writer.ts';
import { FAKE_REPO, fakeGh } from './test-support/fake-gh.ts';

const posts = (calls: string[]) => calls.filter((call) => call.startsWith('api --method POST')).map((call) => / state=(\w+) -f context=(\S+)/.exec(call)!.slice(1).join(' '));

test('každý zápis ověří režim; po přepnutí na github nic nového nezapíše, jen uzavře vlastní pending', async (t) => {
  const gh = fakeGh(t, { state: 'disabled_manually', nextState: 'active' });
  gh.install();
  let switched = 0;
  const writer = statusWriter(FAKE_REPO, 'a'.repeat(40), () => switched++);
  await writer.write('pending', 'api', 'Čeká');
  await writer.write('success', 'api', 'Prošlo');
  await writer.write('success', 'js', 'Prošlo');
  await writer.closeUnfinished('Nedoběhlo');
  assert.deepEqual(posts(gh.calls()), ['pending api', 'error api']);
  assert.ok(gh.calls().at(-1)!.endsWith(`description=${STOPPED_FOR_GITHUB}`));
  assert.equal(switched, 1);
  assert.equal(writer.stopped, true);
});

test('job s pending bez výsledku dostane na konci error, job s výsledkem ne', async (t) => {
  const gh = fakeGh(t, { state: 'disabled_manually' });
  gh.install();
  const writer = statusWriter(FAKE_REPO, 'a'.repeat(40), () => undefined);
  await writer.write('pending', 'api', 'Čeká');
  await writer.write('pending', 'js', 'Čeká');
  await writer.write('failure', 'api', 'Selhalo');
  await writer.closeUnfinished('Nedoběhlo: lokální CI skončilo chybou');
  assert.deepEqual(posts(gh.calls()), ['pending api', 'pending js', 'failure api', 'error js']);
  assert.equal(writer.stopped, false);
  assert.equal(writer.errors, 0);
});
