import { generateKeyPairSync } from 'node:crypto';
import { EventEmitter, once } from 'node:events';
import { setTimeout as delay } from 'node:timers/promises';
import { afterEach, expect, it, vi } from 'vitest';
import { callJournal } from '../../calls/journal.ts';
import { geminiSpeech } from '../gemini/gemini.ts';
import { SpeechFailed, type SpeechSynthesizer } from '../speech.ts';
import { phoneResponse, type SpeechItem } from './response.ts';

const account = {
  project_id: 'test', client_email: 'voice@example.test',
  private_key: generateKeyPairSync('rsa', { modulusLength: 2048 }).privateKey.export({ type: 'pkcs8', format: 'pem' }).toString(),
};
const voice = { voice: 'Kore', language: 'cs-CZ', model: 'model-hlasu' };
const settings = { model: 'test', region: 'eu', style: 'Rodilá česká mluvčí' };

afterEach(() => {
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

function provider(events: string) {
  const send = vi.fn(async (url: string, init: RequestInit) => {
    if (url.includes('oauth2')) return Response.json({ access_token: 'token', expires_in: 3600 });
    return new Response(events, { headers: { 'content-type': 'text/event-stream' } });
  });
  vi.stubGlobal('fetch', send);
  return { send, speech: geminiSpeech(account, settings) };
}

it('tři věty skončí každá vlastní značkou, i když se vzorek rozpadne mezi pakety', async () => {
  const queue: SpeechItem[] = [];
  const fake: SpeechSynthesizer = async function* ({ text }) {
    const pcm = Buffer.alloc(960);
    for (let i = 0; i < pcm.length; i += 2) pcm.writeInt16LE(Number(text), i);
    yield pcm.subarray(0, 7);
    yield pcm.subarray(7);
  };
  const response = phoneResponse('a', fake, (item) => queue.push(item), { speech: vi.fn() }, voice);
  for (const text of ['1', '2', '3']) void response.write(text);
  expect(response.running).toBe(true);
  await response.end();

  expect(response.running).toBe(false);
  expect(queue.map((item) => [item.responseId, item.segmentId, item.kind])).toEqual([
    ['a', 1, 'audio'], ['a', 1, 'segment_end'],
    ['a', 2, 'audio'], ['a', 2, 'segment_end'],
    ['a', 3, 'audio'], ['a', 3, 'segment_end'],
  ]);
  for (const item of queue) {
    if (item.kind !== 'audio') continue;
    expect(item.pcm.length).toBe(640);
    expect(item.pcm.readInt16LE(638)).toBe(item.segmentId);
  }
});

it('Gemini vrátí zvuk s koncovým tichem a zaznamená spotřebu bez textu', async () => {
  const { send, speech } = provider(
    'data: {"candidates":[{"content":{"parts":[{"inlineData":{"data":"AAwADAAK"}}]}}]}\n\n' +
    'data: {"usageMetadata":{"promptTokensDetails":[{"modality":"TEXT","tokenCount":3}],"candidatesTokensDetails":[{"modality":"AUDIO","tokenCount":150}]}}\n\n',
  );
  const output = vi.spyOn(console, 'log').mockImplementation(() => {});
  const queue: SpeechItem[] = [];
  const response = phoneResponse('a', speech, (item) => queue.push(item), callJournal(null), voice);
  await response.write('Soukromá věta.');
  await response.end();

  expect(send).toHaveBeenCalledTimes(2);
  const config = JSON.parse(String(send.mock.calls[1]![1].body)).generationConfig;
  expect(config.speechConfig).toEqual({ languageCode: 'cs-CZ', voiceConfig: { voice: 'Kore' } });
  expect(config.responseFormat[0].audio.sampleRate).toBe(24_000);
  expect(queue.map((item) => item.kind)).toEqual(['audio', 'segment_end']);
  const logs = output.mock.calls.map(([line]) => JSON.parse(String(line)));
  expect(logs.slice(1)).toEqual([{
    level: 'info', event: 'speech_synthesized', journalId: logs[0].journalId, segmentId: 1, model: 'model-hlasu',
    seconds: 0.02, complete: true, cancelled: false, inputTokens: 3, outputTokens: 150,
  }]);
  expect(JSON.stringify(logs)).not.toContain('Soukromá');
});

it('chyba SSE zastaví i čekající úseky a předá stav volajícímu', async () => {
  const { speech, send } = provider('data: {"error":{"code":429}}\n\n');
  const enqueue = vi.fn();
  const response = phoneResponse('a', speech, enqueue, { speech: vi.fn() }, voice);
  void response.write('První.');
  void response.write('Druhá.');
  await expect(response.end()).rejects.toMatchObject({ status: 429 });
  expect(send).toHaveBeenCalledTimes(2);
  expect(enqueue).not.toHaveBeenCalled();
  expect(response.running).toBe(false);
});

it('zrušení po prvním rámci zastaví i zbytek téhož SSE a následující větu', async () => {
  const { speech, send } = provider('data: {"candidates":[{"content":{"parts":[{"inlineData":{"data":"' + Buffer.alloc(1920).toString('base64') + '"}}]}}]}\n\n');
  const queue: SpeechItem[] = [];
  const response = phoneResponse('a', speech, (item) => {
    queue.push(item);
    response.cancel();
  }, { speech: vi.fn() }, voice);
  void response.write('První.');
  void response.write('Další.');
  await response.end();

  expect(send.mock.calls[1]![1].signal?.aborted).toBe(true);
  expect(send).toHaveBeenCalledTimes(2);
  expect(queue.map((item) => item.kind)).toEqual(['audio']);
  expect(response.running).toBe(false);
});

it('dvě odpovědi mají vlastní stav a zrušení i při opožděném zvuku', async () => {
  const events = new EventEmitter();
  const started = once(events, 'started');
  const fake: SpeechSynthesizer = async function* () {
    events.emit('started');
    await once(events, 'ready');
    yield Buffer.alloc(960);
  };
  const enqueue = vi.fn();
  const journal = { speech: vi.fn() };
  const first = phoneResponse('a', fake, enqueue, journal, voice);
  const second = phoneResponse('b', fake, enqueue, journal, voice);
  void first.write('První.');
  void second.write('Druhá.');
  await started;
  first.cancel();
  expect(first.running).toBe(false);
  expect(second.running).toBe(true);
  events.emit('ready');
  await Promise.all([first.end(), second.end()]);
  expect(enqueue.mock.calls.map(([item]) => item.responseId)).toEqual(['b', 'b']);
});

it('neúplný vzorek ani prázdný proud nedostanou značku konce', async () => {
  for (const bytes of [0, 1, 961]) {
    const queue: SpeechItem[] = [];
    const fake: SpeechSynthesizer = async function* () { yield Buffer.alloc(bytes); };
    const response = phoneResponse('a', fake, (item) => queue.push(item), { speech: vi.fn() }, voice);
    void response.write('Ahoj.');
    await expect(response.end()).rejects.toMatchObject({ event: 'speech_failed' });
    expect(queue.some((item) => item.kind === 'segment_end')).toBe(false);
  }
});

it('poslední rámec doplní tichem, ne zbytkem předchozího rámce', async () => {
  const queue: SpeechItem[] = [];
  const loud = Buffer.alloc(960 + 480);
  for (let i = 0; i < loud.length; i += 2) loud.writeInt16LE(10_000, i);
  const response = phoneResponse('a', async function* () { yield loud; }, (item) => queue.push(item), { speech: vi.fn() }, voice);
  await response.write('Ahoj.');

  const last = queue[1]!;
  if (queue.length !== 3 || last.kind !== 'audio') throw new Error('Chybí doplněný rámec.');
  expect(last.pcm.readInt16LE(200)).toBe(10_000);
  // Polovina rámce a dozvuk filtru, dál už jen ticho.
  expect(last.pcm.subarray(320 + 44)).toEqual(Buffer.alloc(276));
});

// 10 znaků: 2 × 1,9 tokenu na znak a vteřina navíc je 2,52 s.
it.each([[126, false], [127, true]])('řeč o %i rámcích na deset znaků je anomálie: %s, i když ji zákazník přeruší', async (frames, anomaly) => {
  for (const interrupted of [false, true]) {
    const journal = { speech: vi.fn() };
    const kinds: string[] = [];
    const response = phoneResponse('a', async function* () { yield Buffer.alloc(960 * frames); }, (item) => {
      kinds.push(item.kind);
      if (interrupted && kinds.length === frames) response.cancel();
    }, journal, voice);
    await response.write('a'.repeat(10));

    expect(kinds.includes('segment_end')).toBe(!interrupted);
    expect(journal.speech).toHaveBeenCalledExactlyOnceWith(
      expect.objectContaining({ seconds: frames / 50, complete: !interrupted, cancelled: interrupted }), anomaly,
    );
  }
});

it('blábolící hlas je v deníku hovoru jako varování bez textu', async () => {
  const output = vi.spyOn(console, 'log').mockImplementation(() => {});
  const response = phoneResponse('a', async function* () { yield Buffer.alloc(48_000 * 5); }, vi.fn(), callJournal(null), voice);
  await response.write('Soukromá.');

  const logs = output.mock.calls.map(([line]) => JSON.parse(String(line)));
  expect(logs[2]).toEqual({
    level: 'warn', event: 'tts_anomaly', journalId: logs[0].journalId, segmentId: 1, model: 'model-hlasu',
    seconds: 5, complete: true, cancelled: false,
  });
  expect(JSON.stringify(logs)).not.toContain('Soukromá');
});

it('zápis po zrušení se tiše splní a nic nesyntetizuje', async () => {
  const synthesize = vi.fn<SpeechSynthesizer>();
  const response = phoneResponse('a', synthesize, vi.fn(), { speech: vi.fn() }, voice);
  response.cancel();

  await expect(response.write('Pozdě.')).resolves.toBeUndefined();
  expect(synthesize).not.toHaveBeenCalled();
});

it('zápis po chybě odmítne původní chybou, další úsek nespustí a deník zná stav', async () => {
  const { speech, send } = provider('data: {"error":{"code":429}}\n\n');
  const journal = { speech: vi.fn() };
  const response = phoneResponse('a', speech, vi.fn(), journal, voice);
  await expect(response.write('První.')).rejects.toMatchObject({ status: 429 });

  await expect(response.write('Druhá.')).rejects.toMatchObject({ status: 429 });
  expect(send).toHaveBeenCalledTimes(2);
  expect(journal.speech).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ segmentId: 1, complete: false, cancelled: false, status: 429 }), false);
});

it('zápis po end je chyba volajícího', async () => {
  const response = phoneResponse('a', vi.fn<SpeechSynthesizer>(), vi.fn(), { speech: vi.fn() }, voice);
  await response.end();

  expect(() => response.write('Pozdě.')).toThrow('uzavřená');
});

it('limit ticha běží od posledního zvuku, ne od začátku věty', async () => {
  const slow: SpeechSynthesizer = async function* () {
    for (let i = 0; i < 6; i++) {
      await delay(60);
      yield Buffer.alloc(960);
    }
  };
  const queue: SpeechItem[] = [];
  const response = phoneResponse('a', slow, (item) => queue.push(item), { speech: vi.fn() }, { ...voice, stallLimitMs: 200 });
  await response.write('Ahoj.');

  expect(queue).toHaveLength(7);
});

it.each([
  ['obecnou chybou', () => { throw new Error('AbortError'); }],
  ['tichým koncem', () => {}],
])('vypršení limitu je selhání hlasu, i když poskytovatel skončí %s', async (_how, finish) => {
  const queue: SpeechItem[] = [];
  const response = phoneResponse('a', async function* ({ signal }) {
    yield Buffer.alloc(960);
    await once(signal, 'abort');
    finish();
  }, (item) => queue.push(item), { speech: vi.fn() }, { ...voice, stallLimitMs: 20 });

  await expect(response.write('Ahoj.')).rejects.toMatchObject({ event: 'speech_failed' });
  expect(queue.map((item) => item.kind)).toEqual(['audio']);
});

it('chyba před end neshodí službu, end ji předá později', async () => {
  const response = phoneResponse('a', async function* () { throw new SpeechFailed('speech_failed', 429); }, vi.fn(), { speech: vi.fn() }, voice);
  void response.write('Ahoj.');
  await delay(10);

  await expect(response.end()).rejects.toMatchObject({ status: 429 });
});
