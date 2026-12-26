import { createHash, createHmac, generateKeyPairSync, randomUUID, verify } from 'node:crypto';
import { once } from 'node:events';
import { mkdtempSync, readdirSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createApiClient } from '@remeslobot/contracts';
import { afterEach, expect, it, vi } from 'vitest';
import { WebSocket } from 'ws';
import { voiceServer } from '../../app/server.ts';
import { developmentRecording } from '../recording/development.ts';
import type { Connected } from '../telephony.ts';
import { vonage } from './adapter.ts';

const { publicKey, privateKey } = generateKeyPairSync('rsa', { modulusLength: 2048 });
const options = {
  apiKey: 'key', signatureSecret: 'test-secret', origin: 'wss://voice.example.test',
  applicationId: randomUUID(), privateKey: Buffer.from(privateKey.export({ type: 'pkcs8', format: 'pem' })).toString('base64'),
};
const answer = { uuid: randomUUID(), from: '420777111222', to: '420777333444' };
const cleanup: (() => void)[] = [];
const http = fetch;

afterEach(() => {
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
  cleanup.splice(0).reverse().forEach((fn) => fn());
});

function signed(payload: object, age = 0) {
  const part = (data: object) => Buffer.from(JSON.stringify(data)).toString('base64url');
  const input = part({ alg: 'HS256' }) + '.' + part({
    iss: 'Vonage', iat: Math.floor(Date.now() / 1000) - age, api_key: options.apiKey,
    payload_hash: createHash('sha256').update(JSON.stringify(payload)).digest('hex'),
  });
  return 'Bearer ' + input + '.' + createHmac('sha256', options.signatureSecret).update(input).digest('base64url');
}

async function start(record?: ReturnType<typeof developmentRecording>) {
  const connected = vi.fn<Connected>();
  const output = vi.spyOn(console, 'log').mockImplementation(() => {});
  const server = voiceServer(createApiClient('http://api.test'), async function* () {}, 24000, async () => {}, vonage({ ...options, record }, connected));
  server.listen(0, '127.0.0.1');
  await once(server, 'listening');
  cleanup.push(() => { server.closeAllConnections(); server.close(); });
  const address = server.address();
  if (!address || typeof address === 'string') throw new Error('Chybí port.');
  const host = '127.0.0.1:' + address.port;
  const post = (route: string, payload: object, token = signed(payload)) => http('http://' + host + '/phone/' + route, {
    method: 'POST', headers: token ? { authorization: token } : {}, body: JSON.stringify(payload),
  });
  const open = (uri: string) => {
    const socket = new WebSocket('ws://' + host + new URL(uri).pathname);
    cleanup.push(() => socket.terminate());
    return socket;
  };
  return { post, open, connected, output };
}

it('bez platného podpisu, s jiným tělem nebo mimo časové okno hovor nepřijme', async () => {
  const { post, connected } = await start();
  for (const token of ['', 'Bearer x.y.z', signed({ ...answer, to: '111' }), signed(answer, 310), signed(answer, -60)]) {
    expect((await post('answer', answer, token)).status).toBe(401);
  }
  expect(connected).not.toHaveBeenCalled();
});

it('přijme jen jedno spojení, přepojí, zavěsí a konec ohlásí právě jednou', async () => {
  const { post, open, connected, output } = await start();
  const result = await post('answer', answer);
  const actions = await result.json();
  expect(actions).toEqual([{ action: 'connect', endpoint: [{
    type: 'websocket', uri: expect.stringMatching(/^wss:\/\/voice\.example\.test\/media\//), 'content-type': 'audio/l16;rate=16000',
  }] }]);
  expect((await post('answer', answer)).status).toBe(409);
  const uri = actions[0].endpoint[0].uri;
  const socket = open(uri);
  await once(socket, 'open');
  await once(open(uri), 'error');
  expect(connected).toHaveBeenCalledTimes(1);
  const [call] = connected.mock.calls[0]!;
  const ended = vi.fn();
  call.ended.addEventListener('abort', ended);
  const send = vi.fn(async (_url: string, _init: RequestInit) => new Response(null, { status: 204 }));
  vi.stubGlobal('fetch', send);
  await call.transfer('+420777555666');
  await call.hangup();
  expect(send.mock.calls.map(([, request]) => JSON.parse(String(request.body)))).toEqual([
    { action: 'transfer', destination: { type: 'ncco', ncco: [
      { action: 'connect', from: answer.to, endpoint: [{ type: 'phone', number: '420777555666' }] },
    ] } },
    { action: 'hangup' },
  ]);
  for (const [url, request] of send.mock.calls) {
    expect(url).toBe('https://api.nexmo.com/v1/calls/' + answer.uuid);
    expect(request.method).toBe('PUT');
    const jwt = new Headers(request.headers).get('authorization')!.slice(7);
    const [header, payload, signature] = jwt.split('.');
    expect(verify('RSA-SHA256', Buffer.from(header + '.' + payload), publicKey, Buffer.from(signature!, 'base64url'))).toBe(true);
    expect(JSON.parse(Buffer.from(payload!, 'base64url').toString()).application_id).toBe(options.applicationId);
  }
  send.mockResolvedValueOnce(new Response('interní detail operátora', { status: 503 }));
  await expect(call.transfer('420777555666')).rejects.toThrow('Řízení hovoru selhalo (HTTP 503).');
  expect(ended).not.toHaveBeenCalled();
  const done = { uuid: answer.uuid, status: 'completed' };
  expect((await post('event', done, '')).status).toBe(401);
  expect(ended).not.toHaveBeenCalled();
  await post('event', done);
  await post('event', done);
  expect(ended).toHaveBeenCalledTimes(1);
  const logs = JSON.stringify(output.mock.calls);
  expect(logs).toContain('completed');
  expect(logs).not.toContain(answer.from);
  expect(logs).not.toContain(answer.uuid);
});

it('nahrávání vyžaduje výslovný vývojový režim, upozorní a uloží jen místní stopy', async () => {
  expect(developmentRecording({})).toBeUndefined();
  for (const NODE_ENV of ['production', 'test', '']) {
    expect(() => developmentRecording({ NODE_ENV, VOICE_RECORD_CALLS: 'true' })).toThrow('VOICE_RECORD_CALLS');
  }
  const dir = mkdtempSync(join(tmpdir(), 'record-'));
  cleanup.push(() => rmSync(dir, { recursive: true, force: true }));
  const { post, open, connected } = await start(developmentRecording({ NODE_ENV: 'development', VOICE_RECORD_CALLS: 'true' }, dir));
  const actions = await (await post('answer', answer)).json();
  expect(actions.map((a: { action: string }) => a.action)).toEqual(['talk', 'connect']);
  expect(actions[0].text).toContain('nahrává');
  const socket = open(actions[1].endpoint[0].uri);
  await once(socket, 'open');
  const [, media] = connected.mock.calls[0]!;
  socket.send(Buffer.alloc(640, 1));
  media.outbound.writer()({ kind: 'audio', responseId: 'test', segmentId: 1, pcm: Buffer.alloc(640, 2) });
  await once(socket, 'message');
  socket.close();
  await once(socket, 'close');
  await vi.waitFor(() => {
    const files = readdirSync(dir).sort();
    expect(files).toHaveLength(2);
    expect(files.map((file) => readFileSync(join(dir, file)))).toEqual([Buffer.alloc(640, 1), Buffer.alloc(640, 2)]);
  });
});
