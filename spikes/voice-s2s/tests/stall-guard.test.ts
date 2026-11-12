import assert from 'node:assert/strict';
import { test, type TestContext } from 'node:test';
import { stallGuard } from '../src/modes/realtime/stall-guard.ts';

const created = (id: string) => ({ type: 'response.created', response: { id } });
const done = (id: string, status = 'cancelled') => ({ type: 'response.done', response: { id, status } });

function setup(t: TestContext) {
  t.mock.timers.enable({ apis: ['setTimeout', 'Date'], now: 0 });
  const sent: Record<string, unknown>[] = [];
  const logs: { type: string; data: Record<string, unknown> }[] = [];
  const guard = stallGuard({ send: (event) => sent.push(event), log: (type, data) => logs.push({ type, data }) });
  t.after(() => guard.close());
  return { guard, sent, logs, tick: (ms: number) => t.mock.timers.tick(ms) };
}

test('stalled response is cancelled and retried once, only after its cancellation', (t) => {
  const { guard, sent, tick } = setup(t);
  guard.observe(created('A'));
  tick(3_000);
  assert.deepEqual(sent, [{ type: 'response.cancel', response_id: 'A' }]);
  guard.observe(done('A'));
  guard.observe(done('A'));
  assert.deepEqual(sent, [{ type: 'response.cancel', response_id: 'A' }, { type: 'response.create' }]);
  guard.observe(created('retry'));
  tick(5_000);
  assert.equal(sent.length, 2);
});

test('late completion of A cannot disable the watchdog for B', (t) => {
  const { guard, sent, tick } = setup(t);
  guard.observe(created('A'));
  guard.observe(done('A', 'completed'));
  guard.observe(created('B'));
  tick(1_000);
  guard.observe(done('A'));
  guard.observe(created('B')); // Duplicate creation must not restart the timeout either.
  tick(2_000);
  assert.deepEqual(sent, [{ type: 'response.cancel', response_id: 'B' }]);
});

test('new response supersedes a pending retry, even with a late cancellation acknowledgement', (t) => {
  const { guard, sent, tick } = setup(t);
  guard.observe(created('A'));
  tick(3_000);
  guard.observe(created('B'));
  tick(1_500);
  guard.observe(done('A'));
  assert.deepEqual(sent, [{ type: 'response.cancel', response_id: 'A' }]);
});

test('missing cancellation acknowledgement logs a timeout without creating a conflicting response', (t) => {
  const { guard, sent, logs, tick } = setup(t);
  guard.observe(created('A'));
  tick(3_000);
  tick(1_500);
  assert.deepEqual(sent, [{ type: 'response.cancel', response_id: 'A' }]);
  assert.ok(logs.some((entry) => entry.type === 'response_cancel_timeout' && entry.data.response === 'A'));
  guard.observe(done('A'));
  assert.equal(sent.filter((event) => event.type === 'response.create').length, 1);
});

test('normal completion racing with cancellation does not regenerate the answer', (t) => {
  const { guard, sent, tick } = setup(t);
  guard.observe(created('A'));
  tick(3_000);
  guard.observe(done('A', 'completed'));
  tick(2_000);
  assert.deepEqual(sent, [{ type: 'response.cancel', response_id: 'A' }]);
});

test('caller speech or closing the session cancels pending recovery', (t) => {
  const { guard, sent, tick } = setup(t);
  guard.observe(created('A'));
  tick(3_000);
  guard.observe({ type: 'input_audio_buffer.speech_started' });
  guard.observe(done('A'));
  tick(2_000);
  assert.deepEqual(sent, [{ type: 'response.cancel', response_id: 'A' }]);
  guard.observe(created('B'));
  tick(3_000);
  guard.close();
  guard.observe(done('B'));
  tick(2_000);
  assert.deepEqual(sent, [{ type: 'response.cancel', response_id: 'A' }, { type: 'response.cancel', response_id: 'B' }]);
});
