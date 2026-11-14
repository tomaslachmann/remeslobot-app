import { test, mock } from 'node:test';
import assert from 'node:assert/strict';
import { setImmediate } from 'node:timers/promises';

let judgeResolve!: (v: { allowed: boolean; reason: string }) => void;
mock.module('../src/modes/realtime/output/model-check.ts', {
  namedExports: { modelCheck: () => () => new Promise(resolve => { judgeResolve = resolve; }) },
});
const { textSpeechOutput } = await import('../src/modes/realtime/output/text-speech.ts');

function setup() {
  const sent: Record<string, any>[] = [];
  const written: string[] = [];
  const logs: { type: string; data: Record<string, unknown> }[] = [];
  let softStopResolve!: (v: any) => void;
  let softStops = 0;
  let flushes = 0;
  const output = textSpeechOutput({
    option: (key) => key === 'check' ? 'repair' : null,
    outbound: {
      stopAtSegmentEnd: () => { softStops++; return new Promise(resolve => { softStopResolve = resolve; }); },
      flush: () => { flushes++; return 100; },
    } as any,
    send: event => { sent.push(event); return 'evt'; },
    log: (type, data) => logs.push({ type, data }),
    spoken() {}, label: 'test',
    checkContext: (id) => ({ responseId: id, phase: 'conversation', instructions: '', profile: null,
      callerTurns: [], generatedAssistantTurns: [], toolResults: [] }),
    tagNextResponse() {},
  }, {
    pending: true,
    pendingFor: () => true,
    close() {},
    begin: () => ({ write: s => written.push(s), end() {}, cancel() {} }),
  });
  return { output, sent, written, logs, softStops: () => softStops, flushes: () => flushes,
    finishBoundary: (audioStarted: boolean) => softStopResolve({ boundary: 'segment_end', audioStarted, droppedMs: 300 }) };
}

test('repair waits for complete TTS segment, does not issue Vonage clear', async () => {
  const s = setup();
  s.output.handle({ type: 'response.created', response: { id: 'A' } }, 0);
  s.output.handle({ type: 'response.output_text.delta', response_id: 'A', item_id: 'item-A', delta: 'Termín je rezervovaný.' }, 0);
  s.output.handle({ type: 'response.output_text.done', response_id: 'A', item_id: 'item-A', text: 'Termín je rezervovaný.' }, 0);
  await setImmediate();
  judgeResolve({ allowed: false, reason: 'Termín není potvrzený.' });
  await setImmediate();
  assert.equal(s.softStops(), 1);
  assert.equal(s.flushes(), 0);
  assert.ok(s.sent.some(event => event.type === 'response.cancel'));
  s.output.handle({ type: 'response.done', response: { id: 'A', status: 'cancelled' } }, 0);
  assert.equal(s.sent.filter(event => event.type === 'response.create').length, 0);
  s.finishBoundary(true);
  await setImmediate();
  assert.equal(s.sent.filter(event => event.type === 'response.create').length, 1);
  assert.equal(s.flushes(), 0);
});

test('caller barge-in flushes instantly and drops pending repair', async () => {
  const s = setup();
  s.output.handle({ type: 'response.created', response: { id: 'A' } }, 0);
  s.output.handle({ type: 'response.output_text.delta', response_id: 'A', delta: 'Nějaké tvrzení.' }, 0);
  s.output.handle({ type: 'response.output_text.done', response_id: 'A', text: 'Nějaké tvrzení.' }, 0);
  await setImmediate();
  judgeResolve({ allowed: false, reason: 'Chyba.' });
  await setImmediate();
  s.output.bargeIn(123);
  assert.equal(s.flushes(), 1);
  s.output.handle({ type: 'response.done', response: { id: 'A', status: 'cancelled' } }, 0);
  s.finishBoundary(true);
  await setImmediate();
  assert.equal(s.sent.filter(event => event.type === 'response.create').length, 0);
});

test('late rejection for A is retained while newer response B is active', async () => {
  const s = setup();
  s.output.handle({ type: 'response.created', response: { id: 'A' } }, 0);
  s.output.handle({ type: 'response.output_text.delta', response_id: 'A', item_id: 'item-A', delta: 'Neověřená cena.' }, 0);
  s.output.handle({ type: 'response.output_text.done', response_id: 'A', item_id: 'item-A', text: 'Neověřená cena.' }, 0);
  s.output.handle({ type: 'response.done', response: { id: 'A', status: 'completed' } }, 0);
  s.output.handle({ type: 'response.created', response: { id: 'B' } }, 1);
  await setImmediate();
  judgeResolve({ allowed: false, reason: 'Cena není podložená.' });
  await setImmediate();
  assert.equal(s.sent.some(event => event.type === 'response.cancel' && event.response_id === 'B'), false);
  s.finishBoundary(true);
  await setImmediate();
  assert.equal(s.sent.filter(event => event.type === 'response.create').length, 0);
  s.output.handle({ type: 'response.done', response: { id: 'B', status: 'completed' } }, 2);
  assert.equal(s.sent.filter(event => event.type === 'response.create').length, 1);
});
