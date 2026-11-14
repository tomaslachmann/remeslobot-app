import assert from 'node:assert/strict';
import { mock, test } from 'node:test';
import type { CallContext } from '../src/modes/mode.ts';
import type { RealtimeVariant } from '../src/modes/realtime/realtime-session.ts';

let variant: RealtimeVariant;
mock.module('../src/modes/realtime/realtime-session.ts', {
  namedExports: { openRealtime(value: RealtimeVariant) { variant = value; return {}; } },
});
const { brainMode } = await import('../src/modes/realtime/brain/brain-mode.ts');

test('logged completed/cancelled sequence executes each tool once and sends one follow-up', async () => {
  for (const name of ['check_availability', 'record_inquiry']) {
    const journal: Record<string, unknown>[] = [];
    const sent: Record<string, unknown>[] = [];
    brainMode.open({
      call: 'test', option: () => null, journal: { write: (event: Record<string, unknown>) => journal.push(event) }, hangUp() {},
    } as unknown as CallContext);
    const session = { send: (event: Record<string, unknown>) => { sent.push(event); return 'event'; }, log() {} };
    const call = { type: 'function_call', status: 'completed', name, call_id: 'tool-1', arguments: '{}' };
    const response = { id: 'A', status: 'completed', output: [call] };
    await variant.responseDone!(response, 0, session);
    await variant.responseDone!({ ...response, status: 'cancelled' }, 82, session);
    await variant.responseDone!(response, 99, session);
    await variant.responseDone!({ ...response, id: 'B' }, 100, session); // Same call ID in another response.
    assert.equal(journal.filter((event) => event.type === 'tool_call').length, 1, name);
    assert.equal(sent.filter((event) => event.type === 'conversation.item.create').length, 1, name);
    assert.equal(sent.filter((event) => event.type === 'response.create').length, 1, name);
    await variant.responseDone!({ id: 'C', status: 'completed', output: [{ ...call, call_id: 'tool-2' }] }, 200, session);
    assert.equal(journal.filter((event) => event.type === 'tool_call').length, 2, 'A genuinely new call must still run');
  }
});

test('cancelled, incomplete and failed responses do not execute tools or request follow-ups', async () => {
  const sent: unknown[] = [];
  brainMode.open({
    call: 'test', option: () => null, journal: { write() { throw new Error('Must not execute a tool'); } }, hangUp() {},
  } as unknown as CallContext);
  const session = { send: (event: Record<string, unknown>) => { sent.push(event); return 'event'; }, log() {} };
  for (const status of ['cancelled', 'incomplete', 'failed']) {
    await variant.responseDone!({ id: status, status, output: [{ type: 'function_call', status: 'completed', name: 'record_inquiry', call_id: status, arguments: '{}' }] }, 0, session);
  }
  await variant.responseDone!({ id: 'partial', status: 'completed', output: [{ type: 'function_call', status: 'in_progress', name: 'record_inquiry', call_id: 'partial', arguments: '{' }] }, 0, session);
  assert.deepEqual(sent, []);
});

test('tool result reaches the judge evidence right after the tool ran', async () => {
  const evidence: Record<string, unknown>[] = [];
  brainMode.open({ call: 'test', option: () => null, journal: { write() {} }, hangUp() {} } as unknown as CallContext);
  const session = { send: () => 'event', log() {}, recordTool: (item: Record<string, unknown>) => evidence.push(item) };
  await variant.responseDone!({ id: 'E', status: 'completed', output: [{ type: 'function_call', status: 'completed', name: 'check_availability', call_id: 'tool-e', arguments: '{}' }] }, 0, session);
  assert.equal(evidence.length, 1);
  assert.equal(evidence[0]!.callId, 'tool-e');
  assert.equal(evidence[0]!.name, 'check_availability');
  assert.ok(evidence[0]!.result !== undefined);
});
