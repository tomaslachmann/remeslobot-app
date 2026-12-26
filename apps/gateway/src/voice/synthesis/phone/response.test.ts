import { generateKeyPairSync } from 'node:crypto';
import { EventEmitter, once } from 'node:events';
import { afterEach, expect, it, vi } from 'vitest';
import { callJournal } from '../../calls/journal.ts';
import { geminiSpeech } from '../gemini/gemini.ts';
import type { SpeechSynthesizer } from '../speech.ts';
import { phoneResponse, type SpeechItem } from './response.ts';

const account = {
  project_id: 'test', client_email: 'voice@example.test',
  private_key: generateKeyPairSync('rsa', { modulusLength: 2048 }).privateKey.export({ type: 'pkcs8', format: 'pem' }).toString(),
};
const settings = { model: 'test', region: 'eu', style: 'Rodilá česká mluvčí' };

afterEach(() => {
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

function provider(events: string) {
  const send = vi.fn(async (url: string, init: RequestInit) => {
    if (url.includes('oauth2')) return Response.json({ access_token: 'token', expires_in: 3600 });
    if (init.method === 'HEAD') return new Response(null);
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
  const response = phoneResponse('a', fake, (item) => queue.push(item), { speech: vi.fn() });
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

it('Gemini zahřeje spojení, vrátí zvuk s koncovým tichem a zaznamená spotřebu bez textu', async () => {
  const { send, speech } = provider(
    'data: {"candidates":[{"content":{"parts":[{"inlineData":{"data":"AAwADAAK"}}]}}]}\n\n' +
    'data: {"usageMetadata":{"promptTokensDetails":[{"modality":"TEXT","tokenCount":3}],"candidatesTokensDetails":[{"modality":"AUDIO","tokenCount":150}]}}\n\n',
  );
  const output = vi.spyOn(console, 'log').mockImplementation(() => {});
  await speech.warmup!(new AbortController().signal);
  const queue: SpeechItem[] = [];
  const response = phoneResponse('a', speech, (item) => queue.push(item), callJournal(null));
  await response.write('Soukromá věta.');
  await response.end();

  expect(send).toHaveBeenCalledTimes(3);
  expect(send.mock.calls[1]![1].method).toBe('HEAD');
  const config = JSON.parse(String(send.mock.calls[2]![1].body)).generationConfig;
  expect(config.speechConfig).toEqual({ languageCode: 'cs-CZ', voiceConfig: { voice: 'Kore' } });
  expect(config.responseFormat[0].audio.sampleRate).toBe(24_000);
  expect(queue.map((item) => item.kind)).toEqual(['audio', 'segment_end']);
  const first = queue[0]!;
  if (first.kind !== 'audio') throw new Error('Chybí zvuk.');
  expect(first.pcm.readInt16LE(0)).toBe(3072);
  expect(first.pcm.readInt16LE(2)).toBe(2731);
  expect(first.pcm.subarray(4)).toEqual(Buffer.alloc(636));
  const logs = output.mock.calls.map(([line]) => JSON.parse(String(line)));
  expect(logs[1]).toMatchObject({ event: 'speech_synthesized', inputTokens: 3, outputTokens: 150, complete: true });
  expect(logs[2]).toMatchObject({ event: 'tts_anomaly', journalId: logs[0].journalId });
  expect(JSON.stringify(logs)).not.toContain('Soukromá');
});

it('chyba SSE zastaví i čekající úseky a předá stav volajícímu', async () => {
  const { speech, send } = provider('data: {"error":{"code":429}}\n\n');
  const enqueue = vi.fn();
  const response = phoneResponse('a', speech, enqueue, { speech: vi.fn() });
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
  }, { speech: vi.fn() });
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
  const first = phoneResponse('a', fake, enqueue, journal);
  const second = phoneResponse('b', fake, enqueue, journal);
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
    const response = phoneResponse('a', fake, (item) => queue.push(item), { speech: vi.fn() });
    void response.write('Ahoj.');
    await expect(response.end()).rejects.toMatchObject({ event: 'speech_failed' });
    expect(queue.some((item) => item.kind === 'segment_end')).toBe(false);
  }
});
