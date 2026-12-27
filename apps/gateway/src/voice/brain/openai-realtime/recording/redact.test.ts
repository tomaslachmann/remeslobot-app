import { expect, it } from 'vitest';
import { looksLikeKey, redact } from './redact.ts';

const KEY = 'tajny-klic.1+23';
const removed = '[odstraněno]';

it.each([
  'client_secret', 'authorization', 'headers', 'organization', 'project_id', 'session_id', 'conversation_id', 'expires_at',
  'rate_limits', 'account', 'response_headers', 'cokoli_nového',
])('hodnota pole %s, které není povolené, se nezapíše v žádné hloubce', (field) => {
  expect(redact({ type: 'x', [field]: { name: 'tajné' }, response: { output: [{ [field]: 'tajné', text: 'ano' }] } }, KEY))
    .toEqual({ type: 'x', [field]: removed, response: { output: [{ [field]: removed, text: 'ano' }] } });
});

it('id relace a konverzace zmizí, id pro párování událostí zůstanou', () => {
  expect(redact({
    type: 'x', event_id: 'event_1', session: { id: 'abc', model: 'm' }, conversation: { id: 'abc' },
    response: { id: 'resp_1', output: [{ id: 'item_1', call_id: 'call_1' }] },
  }, KEY)).toEqual({
    type: 'x', event_id: 'event_1', session: { id: removed, model: 'm' }, conversation: { id: removed },
    response: { id: 'resp_1', output: [{ id: 'item_1', call_id: 'call_1' }] },
  });
});

it.each([
  ['klíč', KEY],
  ['klíč velkými písmeny', KEY.toUpperCase()],
  ['zkrácený klíč', 'sk-proj-abc***xyz'],
  ['klíč s velkou předponou', 'SK-PROJ-ABC'],
  ['dočasný klíč', 'ek_abc123'],
  ['organizace', 'org-AbC123'],
  ['projekt', 'proj_AbC123'],
  ['relace', 'sess_AbC123'],
  ['požadavek', 'req_abc123'],
  ['skupina', 'grp_abc123'],
  ['uživatel', 'user-AbC123'],
  ['IPv4', '203.0.113.7'],
  ['IPv6', '2001:db8::7'],
])('%s zmizí zevnitř textu i z názvu pole', (_name, secret) => {
  const message = `Chyba pro ${secret}. Konec v 10:30:00.`;
  expect(redact({ type: 'error', error: { message }, [secret]: 1 }, KEY))
    .toEqual({ type: 'error', error: { message: `Chyba pro ${removed}. Konec v 10:30:00.` }, [removed]: removed });
});

it.each([
  ['addr:2001:db8::beef', `addr:${removed}`],
  ['2001:db8::beef: odmítnuto', `${removed}: odmítnuto`],
  ['z ::1', `z ${removed}`],
  ['user-friendly user_id', 'user-friendly user_id'],
  ['zítřek-pozítří', 'zítřek-pozítří'],
  ['balíček-dárek', 'balíček-dárek'],
  ['balíček-dárek'.normalize('NFD'), 'balíček-dárek'.normalize('NFD')],
  ['klíč:sk-abc123, ek_abc123', `klíč:${removed}, ${removed}`],
])('okraje textu: %s', (text, expected) => {
  expect(redact({ type: 'x', text }, KEY)).toEqual({ type: 'x', text: expected });
});

it.each([
  ['input_audio_buffer.append', 'audio'],
  ['response.output_audio.delta', 'delta'],
  ['response.audio.delta', 'delta'],
  ['neco.noveho', 'delta'],
])('ze zvuku v %s zůstane jen délka', (type, field) => {
  expect(redact({ type, [field]: Buffer.alloc(480).toString('base64') }, KEY)).toEqual({ type, [field]: { audio_bytes: 480 } });
});

it.each([
  'response.output_text.delta', 'response.output_audio_transcript.delta', 'response.function_call_arguments.delta',
  'conversation.item.input_audio_transcription.delta',
])('text v %s zůstane celý', (type) => {
  expect(redact({ type, delta: '{"day":' }, KEY)).toEqual({ type, delta: '{"day":' });
});

it('pojistka pozná klíč bez ohledu na velikost písmen i předponu, kterou čištění mine', () => {
  expect(looksLikeKey(`x${KEY.toUpperCase()}x`, KEY)).toBe(true);
  expect(looksLikeKey('x_sk-abc', KEY)).toBe(true);
  expect(looksLikeKey('1EK_abc', KEY)).toBe(true);
  expect(looksLikeKey('task_id, risk-free', KEY)).toBe(false);
  expect(looksLikeKey('balíček- a zítřek-pozítří', KEY)).toBe(false);
  expect(looksLikeKey('balíček-'.normalize('NFD'), KEY)).toBe(false);
});
