// Ochrana úvodní věty: krátké „Dobrý den“ volajícího přes ni ji neutne, delší řeč ano.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { setTimeout as delay } from 'node:timers/promises';
import { greetingGuard } from '../src/modes/realtime/greeting-guard.ts';

function setup(byModel: boolean, graceMs = 40) {
  const sent: Record<string, any>[] = [];
  const logs: string[] = [];
  let interrupts = 0;
  const state = { playing: true };
  const guard = greetingGuard({
    enabled: true, byModel, graceMs, playing: () => state.playing,
    send: (event) => sent.push(event), interrupt: () => { interrupts++; }, log: (type) => logs.push(type),
  });
  return { guard, sent, logs, state, interrupts: () => interrupts };
}

test('greet=code: krátké pozdravení přes úvodní větu ji nepřeruší a odpověď na něj se zruší', () => {
  const s = setup(false);
  assert.equal(s.guard.observe({ type: 'input_audio_buffer.speech_started' }, 0), true, 'skočení do řeči se odloží');
  assert.equal(s.guard.observe({ type: 'input_audio_buffer.speech_stopped' }, 600), true);
  s.guard.observe({ type: 'response.created', response: { id: 'A' } }, 610);
  assert.equal(s.interrupts(), 0);
  assert.deepEqual(s.sent, [{ type: 'response.cancel', response_id: 'A' }]);
  assert.ok(s.logs.includes('greeting_overlap_ignored'));
  s.guard.close();
});

test('greet=code: delší řeč přes úvodní větu je skutečné přerušení', async () => {
  const s = setup(false);
  assert.equal(s.guard.observe({ type: 'input_audio_buffer.speech_started' }, 0), true);
  await delay(80);
  assert.equal(s.interrupts(), 1);
  assert.ok(s.logs.includes('greeting_interrupted'));
  s.guard.close();
});

test('greet=code: po doznění úvodní věty už hlídač nic neodkládá a první odpověď relace neruší', () => {
  const s = setup(false);
  s.state.playing = false;
  assert.equal(s.guard.observe({ type: 'input_audio_buffer.speech_started' }, 0), false);
  s.guard.observe({ type: 'response.created', response: { id: 'A' } }, 10);
  assert.deepEqual(s.sent, []);
  s.guard.close();
});

test('greet=model: pozdrav je první odpověď modelu a trvá do jejího konce a doznění', () => {
  const s = setup(true);
  s.guard.observe({ type: 'response.created', response: { id: 'G' } }, 0);
  s.state.playing = false;
  assert.equal(s.guard.observe({ type: 'input_audio_buffer.speech_started' }, 5), true, 'odpověď pozdravu ještě běží');
  assert.equal(s.guard.observe({ type: 'input_audio_buffer.speech_stopped' }, 300), true);
  s.guard.observe({ type: 'response.done', response: { id: 'G' } }, 400);
  assert.equal(s.guard.observe({ type: 'input_audio_buffer.speech_started' }, 500), false, 'pozdrav skončil a nezní');
  s.guard.close();
});
