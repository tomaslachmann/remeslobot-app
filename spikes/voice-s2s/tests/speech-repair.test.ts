import { test, mock } from 'node:test';
import assert from 'node:assert/strict';
import { setImmediate } from 'node:timers/promises';
let decide: (v: { allowed: boolean; reason: string }) => void;
mock.module('../src/modes/realtime/output/model-check.ts', { namedExports: { modelCheck: () => () => new Promise(r => { decide = r; }) } });
const { textSpeechOutput } = await import('../src/modes/realtime/output/text-speech.ts');
function setup() {
  const sent: any[] = [], written: string[] = []; let flushes = 0;
  const output = textSpeechOutput({ option: (key) => key === 'check' ? 'repair' : null, outbound: { flush() { flushes++; return 100; } } as any, send: e => { sent.push(e); return ''; }, log() {}, spoken() {}, label: 'test' }, { pending: false, close() {}, begin: () => ({ write: s => { written.push(s); }, end() {}, cancel() {} }) });
  output.handle({ type: 'response.created', response: { id: 'r' } }, 0);
  output.handle({ type: 'response.output_text.delta', response_id: 'r', delta: 'Máte rezervaci.' }, 0);
  output.handle({ type: 'response.output_text.done', response_id: 'r', text: 'Máte rezervaci.' }, 0);
  return { output, sent, written, flushes: () => flushes };
}
test('repair waits for cancellation acknowledgement and clears speech first', async () => {
  const s = setup(); assert.deepEqual(s.written, ['Máte rezervaci.']);
  await setImmediate(); decide({ allowed: false, reason: 'Rezervace nemá oporu.' }); await setImmediate();
  assert.equal(s.flushes(), 1); assert.deepEqual(s.sent.map(e => e.type), ['response.cancel']);
  s.output.handle({ type: 'response.done', response: { id: 'r', status: 'cancelled' } }, 0);
  assert.deepEqual(s.sent.map(e => e.type), ['response.cancel', 'conversation.item.create', 'response.create']); s.output.close?.();
});
test('caller speech drops pending correction', async () => {
  const s = setup(); await setImmediate(); decide({ allowed: false, reason: 'Bez opory' }); await setImmediate();
  s.output.bargeIn(1);
  s.output.handle({ type: 'response.done', response: { id: 'r', status: 'cancelled' } }, 2);
  assert.equal(s.sent.some(e => e.type === 'response.create'), false); s.output.close?.();
});
