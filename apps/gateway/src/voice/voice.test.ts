import { generateKeyPairSync } from 'node:crypto';
import { once } from 'node:events';
import { Readable } from 'node:stream';
import { createApiClient } from '@remeslobot/contracts';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { voiceServer } from './app/server.ts';
import { geminiSpeech, speechFrames } from './synthesis/gemini/gemini.ts';
import { SpeechFailed, type SpeechSynthesizer } from './synthesis/speech.ts';

const company = '11111111-1111-4111-8111-111111111111';
const entry = '22222222-2222-4222-8222-222222222222';
const other = '33333333-3333-4333-8333-333333333333';
const headers = { authorization: 'Bearer tajny-token' };
const spoken = { user_id: 'worker', text: '**Cena** 42 Kč.', voice: 'Hlas', language: 'cs-CZ' };

const output = vi.spyOn(console, 'log').mockImplementation(() => {});
const logged = () => output.mock.calls.map(([line]) => JSON.parse(String(line)) as Record<string, unknown>);
const close: (() => void)[] = [];
beforeEach(() => { output.mockClear(); });
afterEach(() => {
  close.splice(0).forEach((stop) => stop());
  vi.unstubAllGlobals();
});

async function listen(speech: SpeechSynthesizer, answer: () => Response = () => Response.json(spoken)) {
  const asked = vi.fn<(path: string, authorization: string | null) => void>();
  const api = createApiClient('http://api.test', { fetch: async (req) => {
    asked(new URL(req.url).pathname, req.headers.get('authorization'));
    return answer();
  } });
  const server = voiceServer(api, speech, 24_000);
  server.listen(0, '127.0.0.1');
  await once(server, 'listening');
  close.push(() => { server.closeAllConnections(); server.close(); });
  const address = server.address();
  if (!address || typeof address === 'string') throw new Error('Server nemá port.');
  const url = (id: string) => `http://127.0.0.1:${address.port}/companies/${company}/speech/${id}.wav`;

  return { url, asked };
}

/** Syntéza, která po prvním rámci čeká na zrušení. */
function endless() {
  const cancelled: string[] = [];
  let calls = 0;
  const speech: SpeechSynthesizer = async function* ({ signal }) {
    const call = `přečtení ${++calls}`;
    yield Buffer.from([1, 2]);
    if (!signal.aborted) await new Promise((resolve) => { signal.addEventListener('abort', resolve, { once: true }); });
    cancelled.push(call);
    signal.throwIfAborted();
  };

  return { speech, cancelled };
}

it('první zvuk odejde před koncem syntézy, odpojení telefonu ji zastaví a není to chyba', async () => {
  const { speech, cancelled } = endless();
  const { url, asked } = await listen(speech);
  const response = await fetch(url(entry), { headers });
  expect(response.status).toBe(200);
  expect(response.headers.get('cache-control')).toContain('no-store');
  const reader = response.body!.getReader();
  let bytes = Buffer.alloc(0);
  while (bytes.length < 46) bytes = Buffer.concat([bytes, (await reader.read()).value!]);
  expect(bytes.toString('ascii', 0, 4)).toBe('RIFF');
  expect(bytes.readUInt32LE(24)).toBe(24_000);
  expect(bytes.subarray(44)).toEqual(Buffer.from([1, 2]));

  await reader.cancel();
  await vi.waitFor(() => expect(logged()).toHaveLength(1));

  expect(cancelled).toEqual(['přečtení 1']);
  expect(logged()[0]).toMatchObject({ level: 'info', event: 'speech_synthesized', complete: false });
  expect(asked.mock.calls).toEqual([[`/companies/${company}/conversation/entries/${entry}/speech`, headers.authorization]]);
});

it('text, hlas a jazyk určí API; text se čte bez značek', async () => {
  const speech = vi.fn<SpeechSynthesizer>(async function* ({ observe }) {
    yield Buffer.alloc(48_000);
    observe({ inputTokens: 5, outputTokens: 25 });
  });
  const { url } = await listen(speech);

  await (await fetch(url(entry), { headers })).arrayBuffer();

  expect(speech.mock.calls[0]?.[0]).toMatchObject({ text: 'Cena 42 Kč.', voice: 'Hlas', language: 'cs-CZ', sampleRate: 24_000 });
  await vi.waitFor(() => expect(logged()).toEqual([{ level: 'info', event: 'speech_synthesized', seconds: 1, complete: true, inputTokens: 5, outputTokens: 25 }]));
});

it('ťuknutí na jinou odpověď předchozí čtení zastaví a začne nové', async () => {
  const { speech, cancelled } = endless();
  const { url } = await listen(speech);
  const first = await fetch(url(entry), { headers });
  const interrupted = first.arrayBuffer().then(() => 'dočteno', () => 'přerušeno');

  const second = await fetch(url(other), { headers });

  expect(second.status).toBe(200);
  expect(await interrupted).toBe('přerušeno');
  expect(cancelled).toEqual(['přečtení 1']);
  await second.body!.cancel();
});

it.each([401, 403, 404])('odmítnutí API %i dostane telefon beze změny a nic se nesyntetizuje', async (status) => {
  const speech = vi.fn<SpeechSynthesizer>();
  const { url } = await listen(speech, () => Response.json({ message: 'Ne.' }, { status }));

  expect((await fetch(url(entry), { headers })).status).toBe(status);
  expect(speech).not.toHaveBeenCalled();
});

it('bez tokenu se na API ani neptá', async () => {
  const { url, asked } = await listen(vi.fn<SpeechSynthesizer>());

  expect((await fetch(url(entry))).status).toBe(401);
  expect(asked).not.toHaveBeenCalled();
});

it('selhání syntézy je v logu se stavem, bez textu odpovědi a bez tokenu', async () => {
  const { url } = await listen(async function* () { throw new SpeechFailed('speech_token_failed', 403); });

  expect((await fetch(url(entry), { headers })).status).toBe(502);

  expect(logged()).toEqual([{ level: 'error', event: 'speech_token_failed', status: 403, error: 'Error' }]);
  expect(output.mock.calls.flat().join()).not.toMatch(/Cena|tajny-token/);
});

it('syntéza bez zvuku je selhání, ne prázdná nahrávka', async () => {
  const { url } = await listen(async function* () {});

  expect((await fetch(url(entry), { headers })).status).toBe(502);
  expect(logged()).toEqual([{ level: 'error', event: 'speech_failed', error: 'Error' }]);
});

it('výpadek API je v logu a telefon dostane 502', async () => {
  const { url } = await listen(vi.fn<SpeechSynthesizer>(), () => Response.json({ message: 'Cena' }, { status: 500 }));

  expect((await fetch(url(entry), { headers })).status).toBe(502);
  expect(logged()).toEqual([{ level: 'error', event: 'speech_api_failed', status: 500 }]);
});

it('nedostupné API se v logu odliší od selhání hlasu', async () => {
  const { url } = await listen(vi.fn<SpeechSynthesizer>(), () => { throw new TypeError('Cena'); });

  expect((await fetch(url(entry), { headers })).status).toBe(502);
  expect(logged()).toEqual([{ level: 'error', event: 'speech_api_failed', error: 'TypeError' }]);
});

it('text nad mez jednoho čtení se nesyntetizuje', async () => {
  const speech = vi.fn<SpeechSynthesizer>();
  const { url } = await listen(speech, () => Response.json({ ...spoken, text: 'a'.repeat(2001) }));

  expect((await fetch(url(entry), { headers })).status).toBe(422);
  expect(speech).not.toHaveBeenCalled();
});

it('zaseknutá syntéza se po dvou minutách zvuku utne a je v logu', async () => {
  const { url } = await listen(async function* () { for (;;) yield Buffer.alloc(48_000 * 50); });

  await expect(fetch(url(entry), { headers }).then((response) => response.arrayBuffer())).rejects.toThrow();
  await vi.waitFor(() => expect(logged().map(({ event }) => event)).toEqual(['speech_synthesized', 'speech_failed']));
});

it('druhý dotaz na totéž čtení nespustí druhou placenou syntézu', async () => {
  const { speech, cancelled } = endless();
  const synthesize = vi.fn(speech);
  const { url } = await listen(synthesize);
  const first = await fetch(url(entry), { headers });

  expect((await fetch(url(entry), { headers })).status).toBe(429);
  expect(synthesize).toHaveBeenCalledOnce();
  expect(cancelled).toEqual([]);
  await first.body!.cancel();
});

const privateKey = generateKeyPairSync('rsa', { modulusLength: 2048 }).privateKey.export({ type: 'pkcs8', format: 'pem' }).toString();
const account = { project_id: 'projekt', client_email: 'hlas@projekt.test', private_key: privateKey };
const settings = { model: 'model-hlasu', region: 'eu', style: 'Rodilá česká mluvčí' };
const request = { text: 'Dobrý den.', voice: 'Hlas', language: 'cs-CZ', sampleRate: 48_000, signal: new AbortController().signal, observe: () => {} };

it('požadavek na Gemini nese model, region, hlas, jazyk, styl a frekvenci z nastavení', async () => {
  const sent = vi.fn(async (url: string, _init: RequestInit) => url.includes('oauth2')
    ? Response.json({ access_token: 'pristup', expires_in: 3600 })
    : new Response('data: {"candidates":[{"content":{"parts":[{"inlineData":{"data":"AQI="}}]}}]}\r\n\r\n'));
  vi.stubGlobal('fetch', sent);

  const frames = [];
  for await (const frame of geminiSpeech(account, settings)(request)) frames.push(frame);

  expect(frames).toEqual([Buffer.from([1, 2])]);
  const [url, init] = sent.mock.calls[1]!;
  expect(url).toBe('https://aiplatform.eu.rep.googleapis.com/v1/projects/projekt/locations/eu/publishers/google/models/model-hlasu:streamGenerateContent?alt=sse');
  expect(JSON.parse(String(init.body))).toEqual({
    contents: [{ role: 'user', parts: [{ text: 'Dobrý den.', speechMetadata: { style: 'Rodilá česká mluvčí' } }] }],
    generationConfig: {
      responseModalities: ['AUDIO'],
      responseFormat: [{ audio: { mimeType: 'AUDIO_L16', sampleRate: 48_000 } }],
      speechConfig: { languageCode: 'cs-CZ', voiceConfig: { voice: 'Hlas' } },
    },
  });
});

it('špatný účet a přetížený Google se v selhání poznají', async () => {
  const failure = async (tokenStatus: number, speechStatus: number) => {
    vi.stubGlobal('fetch', async (url: string) => url.includes('oauth2')
      ? Response.json({ access_token: 'pristup', expires_in: 3600 }, { status: tokenStatus })
      : new Response('Cena', { status: speechStatus }));
    try {
      for await (const _frame of geminiSpeech(account, settings)(request));
    } catch (error) {
      return error;
    }
    return undefined;
  };

  expect(await failure(401, 200)).toMatchObject({ event: 'speech_token_failed', status: 401 });
  expect(await failure(200, 429)).toMatchObject({ event: 'speech_failed', status: 429 });
});

it('událost Gemini rozdělená mezi pakety se přečte jednou a spotřeba se ohlásí', async () => {
  const input = Readable.from(['da', 'ta: {"candidates":[{"content":{"parts":[{"inlineData":{"data":"AQI="}}]}}],"usageMetadata":{"promptTokensDetails":[{"modality":"TEXT","tokenCount":3}],"candidatesTokensDetails":[{"modality":"AUDIO","tokenCount":7}]}}\r', '\n\r\n']);
  const observe = vi.fn();
  const frames = [];
  for await (const frame of speechFrames(input, observe)) frames.push(frame);
  expect(frames).toEqual([Buffer.from([1, 2])]);
  expect(observe).toHaveBeenCalledExactlyOnceWith({ inputTokens: 3, outputTokens: 7 });
});

it('chyba Gemini uprostřed proudu a useknutá událost jsou selhání, ne konec řeči', async () => {
  const read = async (input: string) => { for await (const _frame of speechFrames(Readable.from([input]), () => {})); };

  await expect(read('data: {"error":{"code":503}}\n\n')).rejects.toMatchObject({ event: 'speech_failed', status: 503 });
  await expect(read('data: {"candidates":[]}')).rejects.toMatchObject({ event: 'speech_failed' });
});
