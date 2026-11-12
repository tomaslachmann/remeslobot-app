import assert from 'node:assert/strict';
import { test } from 'node:test';
import { responseEvents } from '../src/modes/realtime/response-events.ts';
import { TextHistory } from '../src/modes/realtime/history/text-history.ts';
import { textSpeechOutput } from '../src/modes/realtime/output/text-speech.ts';
import type { OutputDeps } from '../src/modes/realtime/output/output.ts';

test('completed then cancelled is dispatched only once; other responses remain independent', () => {
  const accept = responseEvents();
  assert.equal(accept({ type: 'response.created', response: { id: 'A' } }), true);
  assert.equal(accept({ type: 'response.created', response: { id: 'A' } }), false);
  assert.equal(accept({ type: 'response.done', response: { id: 'A', status: 'completed' } }), true);
  assert.equal(accept({ type: 'response.created', response: { id: 'B' } }), true);
  assert.equal(accept({ type: 'response.done', response: { id: 'A', status: 'cancelled' } }), false);
  assert.equal(accept({ type: 'response.done', response: { id: 'B', status: 'completed' } }), true);
});

test('late completion cannot trigger history replacement while another response is active', () => {
  const history = new TextHistory();
  const sent: Record<string, unknown>[] = [];
  const session = { send: (event: Record<string, unknown>) => { sent.push(event); return 'event'; }, log() {} };
  const observe = (event: { type: string; [key: string]: unknown }) => history.observe(event, session);
  observe({ type: 'response.created', response: { id: 'A' } });
  observe({ type: 'response.done', response: { id: 'A', status: 'completed' } });
  observe({ type: 'response.created', response: { id: 'B' } });
  observe({ type: 'conversation.item.added', previous_item_id: null, item: { id: 'user', type: 'message', role: 'user', content: [{ type: 'input_audio' }] } });
  observe({ type: 'conversation.item.added', previous_item_id: 'user', item: { id: 'assistant', type: 'message', role: 'assistant', content: [] } });
  observe({ type: 'conversation.item.input_audio_transcription.completed', item_id: 'user', transcript: 'Odpoledne.' });
  observe({ type: 'response.done', response: { id: 'A', status: 'cancelled' } });
  assert.equal(sent.length, 0);
  observe({ type: 'response.done', response: { id: 'B', status: 'completed' } });
  assert.deepEqual(sent.map((event) => event.type), ['conversation.item.create', 'conversation.item.delete']);
});

test('late completion leaves the current text response available for barge-in cancellation', () => {
  const sent: Record<string, unknown>[] = [];
  const output = textSpeechOutput({
    outbound: { playing: false, flush: () => 0 } as unknown as OutputDeps['outbound'],
    label: 'model', send: (event) => { sent.push(event); return 'event'; },
    log() {}, spoken() {}, option: () => null,
  }, { pending: false, begin: () => { throw new Error('No text expected'); }, close() {} });
  output.handle({ type: 'response.created', response: { id: 'B' } }, 0);
  output.handle({ type: 'response.done', response: { id: 'A' } }, 1);
  output.bargeIn(2);
  assert.deepEqual(sent, [{ type: 'response.cancel', response_id: 'B' }]);
});
