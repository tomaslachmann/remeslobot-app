import { expect, it } from 'vitest';
import { redact, removedFields } from './redact.ts';

const KEY = 'tajny-klic-123';

it('každé pole ze seznamu zmizí v jakékoli hloubce, ostatní zůstanou', () => {
  const secret = Object.fromEntries([...removedFields].map((field) => [field, { value: 'tajné' }]));
  expect(redact({ type: 'x', ...secret, nested: [{ ...secret, Authorization: 'tajné', usage: { text_tokens: 3 } }] }, KEY))
    .toEqual({ type: 'x', nested: [{ usage: { text_tokens: 3 } }] });
});

it('id relace a konverzace zmizí, id pro párování událostí zůstanou', () => {
  expect(redact({
    type: 'x', event_id: 'event_1', session: { id: 'sess_1', model: 'm' }, conversation: { id: 'conv_1' },
    response: { id: 'resp_1', output: [{ id: 'item_1', call_id: 'call_1' }] },
  }, KEY)).toEqual({
    type: 'x', event_id: 'event_1', session: { model: 'm' }, conversation: {},
    response: { id: 'resp_1', output: [{ id: 'item_1', call_id: 'call_1' }] },
  });
});

it.each([
  ['klíč relace', KEY],
  ['zkrácený klíč', 'sk-proj-abc***xyz'],
  ['dočasný klíč', 'ek_abc123'],
  ['organizace', 'org-AbC123'],
  ['projekt', 'proj_AbC123'],
  ['relace', 'sess_AbC123'],
  ['požadavek', 'req_abc123'],
  ['IPv4', '203.0.113.7'],
  ['IPv6', '2001:db8::7'],
])('%s zmizí i zevnitř textu', (_name, secret) => {
  const redacted = JSON.stringify(redact({ type: 'error', error: { message: `Chyba pro ${secret}. Konec v 10:30:00.` } }, KEY));
  expect(redacted).toContain('Chyba pro [odstraněno]. Konec v 10:30:00.');
});

it('ze zvuku zůstane jen délka, text a argumenty celé', () => {
  const audio = Buffer.alloc(480).toString('base64');
  expect(redact({ type: 'input_audio_buffer.append', audio }, KEY)).toEqual({ type: 'input_audio_buffer.append', audio: { audio_bytes: 480 } });
  expect(redact({ type: 'response.output_audio.delta', delta: audio }, KEY)).toEqual({ type: 'response.output_audio.delta', delta: { audio_bytes: 480 } });
  const delta = { type: 'response.function_call_arguments.delta', delta: '{"day":' };
  expect(redact(delta, KEY)).toEqual(delta);
});
