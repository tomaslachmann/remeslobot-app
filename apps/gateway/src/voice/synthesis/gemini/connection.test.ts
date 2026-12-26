import { generateKeyPairSync } from 'node:crypto';
import { once } from 'node:events';
import { createServer, type RequestListener } from 'node:http';
import { setImmediate } from 'node:timers/promises';
import { setFlagsFromString } from 'node:v8';
import { runInNewContext } from 'node:vm';
import { afterEach, expect, it, vi } from 'vitest';
import { phoneResponse } from '../phone/response.ts';
import { geminiSpeech } from './gemini.ts';

const account = {
  project_id: 'test', client_email: 'voice@example.test',
  private_key: generateKeyPairSync('rsa', { modulusLength: 2048 }).privateKey.export({ type: 'pkcs8', format: 'pem' }).toString(),
};
const audio = 'data: {"candidates":[{"content":{"parts":[{"inlineData":{"data":"' + Buffer.alloc(960).toString('base64') + '"}}]}}]}\n\n';
const voice = { voice: 'Hlas', language: 'cs-CZ', model: 'model-hlasu' };
const close: (() => void)[] = [];
/** Fetch v Node 22 po úklidu paměti zapomene na signál rozečtené odpovědi, zrušení se proto zkouší až po něm. */
setFlagsFromString('--expose-gc');
const collectGarbage = runInNewContext('gc') as () => void;

afterEach(() => {
  close.splice(0).forEach((stop) => stop());
  vi.unstubAllGlobals();
});

/** Skutečné spojení na místní server místo Googlu; token se vydá bez sítě. */
async function google(answer: RequestListener) {
  const connection = vi.fn();
  const server = createServer(answer).on('connection', connection).listen(0, '127.0.0.1');
  await once(server, 'listening');
  close.push(() => { server.closeAllConnections(); server.close(); });
  const address = server.address();
  if (!address || typeof address === 'string') throw new Error('Server nemá port.');
  const real = fetch;
  vi.stubGlobal('fetch', async (url: string, init: RequestInit) => url.includes('oauth2')
    ? Response.json({ access_token: 'token', expires_in: 3600 })
    : real(`http://127.0.0.1:${address.port}${new URL(url).pathname}`, init));

  return { connection, speech: geminiSpeech(account, { model: 'model-hlasu', region: 'eu', style: 'Styl' }) };
}

it('první věta jde po spojení ze zahřátí', async () => {
  const requests: string[] = [];
  const { connection, speech } = await google((req, res) => {
    requests.push(req.method!);
    req.resume();
    if (req.method === 'POST') res.end(audio);
    else res.writeHead(404).end('Nenalezeno'.repeat(100_000));
  });
  await speech.warmup!(new AbortController().signal);
  // Přečtené spojení se do zásoby vrací až v dalším kole smyčky.
  await setImmediate();
  const response = phoneResponse('a', speech, vi.fn(), { speech: vi.fn() }, voice);
  await response.write('Dobrý den.');

  expect(requests).toEqual(['GET', 'POST']);
  expect(connection).toHaveBeenCalledOnce();
});

it('zrušení odpovědi zavře rozběhnutý požadavek u poskytovatele', async () => {
  const closed = vi.fn();
  const { speech } = await google((_req, res) => {
    res.once('close', closed);
    res.write(audio);
  });
  const enqueue = vi.fn();
  const response = phoneResponse('a', speech, enqueue, { speech: vi.fn() }, voice);
  const written = response.write('Dobrý den.');
  await vi.waitFor(() => expect(enqueue).toHaveBeenCalledOnce());
  expect(closed).not.toHaveBeenCalled();
  await setImmediate();
  collectGarbage();
  response.cancel();

  await written;
  await vi.waitFor(() => expect(closed).toHaveBeenCalledOnce());
  expect(enqueue).toHaveBeenCalledOnce();
});

it.each([['před prvním zvukem', ''], ['uprostřed věty', audio]])('proud, který ztichne %s, je selhání hlasu a požadavek se zavře', async (_when, sent) => {
  const closed = vi.fn();
  const { speech } = await google((_req, res) => {
    res.once('close', closed);
    res.flushHeaders();
    if (sent) res.write(sent);
    setTimeout(collectGarbage, 20);
  });
  const enqueue = vi.fn();
  const response = phoneResponse('a', speech, enqueue, { speech: vi.fn() }, { ...voice, stallLimitMs: 100 });
  void response.write('První.');
  void response.write('Druhá.');

  await expect(response.end()).rejects.toMatchObject({ event: 'speech_failed' });
  expect(response.running).toBe(false);
  expect(enqueue.mock.calls.map(([item]) => item.kind)).toEqual(sent ? ['audio'] : []);
  await vi.waitFor(() => expect(closed).toHaveBeenCalledOnce());
});
