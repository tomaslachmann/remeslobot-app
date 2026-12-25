import { once } from 'node:events';
import { Readable } from 'node:stream';
import { createApiClient } from '@remeslobot/contracts';
import { afterEach, expect, it, vi } from 'vitest';
import { speechFrames } from './gemini.ts';
import { voiceServer } from './server.ts';
import type { SpeechSynthesizer } from './speech.ts';

const company = '11111111-1111-4111-8111-111111111111';
const id = '22222222-2222-4222-8222-222222222222';
const headers = { authorization: 'Bearer test' };
const close: (() => void)[] = [];
afterEach(() => { close.splice(0).forEach((stop) => stop()); });

async function listen(speech: SpeechSynthesizer, changes = {}) {
  const api = createApiClient('http://api.test', { fetch: async (req) => {
    expect(req.headers.get('authorization')).toBe(headers.authorization);
    const url = new URL(req.url);
    if (url.pathname === '/me') return Response.json({ id: 'worker', companies: [{ id: company }] });
    if (url.pathname === '/companies/' + company) return Response.json({ assistant: { name: 'Bára' } });
    expect(url.searchParams.get('after_seq')).toBe('6');
    expect(url.searchParams.get('limit')).toBe('1');
    return Response.json({ entries: [{ seq: 7, id, author: 'assistant', kind: 'text_assistant', text: '**Cena** 42 Kč.', ...changes }] });
  } });
  const server = voiceServer(api, speech);
  server.listen(0, '127.0.0.1');
  await once(server, 'listening');
  close.push(() => { server.closeAllConnections(); server.close(); });
  const address = server.address();
  if (!address || typeof address === 'string') throw new Error();
  return 'http://127.0.0.1:' + address.port + '/companies/' + company + '/speech/7/' + id + '.wav';
}

it('první zvuk odejde před koncem syntézy, odpojení telefonu ji zastaví', async () => {
  let stopped = () => {};
  const cancelled = new Promise<void>((resolve) => { stopped = resolve; });
  const url = await listen(async function* ({ text, voice, signal }) {
    expect([text, voice]).toEqual(['Cena 42 Kč.', 'Kore']);
    yield Buffer.from([1, 2]);
    await once(signal, 'abort');
    stopped();
  });
  const response = await fetch(url, { headers });
  expect(response.status).toBe(200);
  expect(response.headers.get('cache-control')).toContain('no-store');
  const reader = response.body!.getReader();
  let bytes = Buffer.alloc(0);
  while (bytes.length < 46) bytes = Buffer.concat([bytes, (await reader.read()).value!]);
  expect(bytes.toString('ascii', 0, 4)).toBe('RIFF');
  expect(bytes.readUInt32LE(24)).toBe(24000);
  expect(bytes.subarray(44)).toEqual(Buffer.from([1, 2]));
  expect((await fetch(url, { headers })).status).toBe(429);
  await reader.cancel();
  await cancelled;
});

it.each([{ id: 'jiný' }, { seq: 8 }, { author: 'tradesman' }, { kind: 'block' }, { proposal_id: 'p' }])('nečte cizí záznam ani kartu %o', async (changes) => {
  const speech = vi.fn(async function* () { yield Buffer.alloc(2); });
  const url = await listen(speech, changes);
  expect((await fetch(url)).status).toBe(401);
  expect((await fetch(url, { headers })).status).toBe(404);
  expect(speech).not.toHaveBeenCalled();
});

it('událost Gemini rozdělená mezi pakety se přečte jednou', async () => {
  const input = Readable.from(['da', 'ta: {"candidates":[{"content":{"parts":[{"inlineData":{"data":"AQI="}}]}}]}\r', '\n\r\n']);
  const frames = [];
  for await (const frame of speechFrames(input)) frames.push(frame);
  expect(frames).toEqual([Buffer.from([1, 2])]);
});
