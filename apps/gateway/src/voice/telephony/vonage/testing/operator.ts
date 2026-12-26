import { createHash, createHmac, generateKeyPairSync, randomUUID } from 'node:crypto';
import { once } from 'node:events';
import { createApiClient } from '@remeslobot/contracts';
import { afterEach, expect, vi } from 'vitest';
import { WebSocket } from 'ws';
import { voiceServer } from '../../../app/server.ts';
import type { CallMedia } from '../../../media/socket.ts';
import type { Connected } from '../../telephony.ts';
import { vonage } from '../adapter.ts';

const pair = generateKeyPairSync('rsa', { modulusLength: 2048 });
export const applicationKey = pair.publicKey;
export const options = {
  apiKey: 'key', signatureSecret: 'test-secret', origin: 'wss://voice.example.test',
  applicationId: randomUUID(), privateKey: Buffer.from(pair.privateKey.export({ type: 'pkcs8', format: 'pem' })).toString('base64'),
};
export const answer = { uuid: randomUUID(), from: '420777111222', to: '420777333444' };
/** Úklid po testu, spustí se v opačném pořadí. */
export const cleanup: (() => unknown)[] = [];
// Testy řízení hovoru nahrazují globální fetch; operátor volá službu dál tím skutečným.
const http = fetch;

afterEach(async () => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
  // Nejdřív zavřít spojení: pozdní zápis do deníku by spadl do logu dalšího testu.
  for (const fn of cleanup.splice(0).reverse()) await fn();
  vi.restoreAllMocks();
});

type Forgery = { claims?: object; header?: object; secret?: string };

/** Podpis webhooku od Vonage nad syrovým tělem; test může změnit jednu jeho část. */
export function signed(body: string, { claims, header, secret = options.signatureSecret }: Forgery = {}) {
  const part = (data: object) => Buffer.from(JSON.stringify(data)).toString('base64url');
  const input = part({ alg: 'HS256', ...header }) + '.' + part({
    iss: 'Vonage', iat: Math.floor(Date.now() / 1000), api_key: options.apiKey, application_id: options.applicationId,
    payload_hash: createHash('sha256').update(body).digest('hex'), ...claims,
  });
  return 'Bearer ' + input + '.' + createHmac('sha256', secret).update(input).digest('base64url');
}

/** Služba s modulem Vonage a operátor, který jí posílá webhooky a otevírá média. */
export async function operator(change: { record?: ((media: CallMedia) => void) | undefined; signatureSecret?: string } = {}) {
  const connected = vi.fn<Connected>();
  const output = vi.spyOn(console, 'log').mockImplementation(() => {});
  const server = voiceServer(createApiClient('http://api.test'), async function* () {}, 24000, async () => {}, vonage({ ...options, ...change }, connected));
  server.listen(0, '127.0.0.1');
  await once(server, 'listening');
  cleanup.push(async () => {
    server.close();
    server.closeAllConnections();
    await vi.waitFor(() => expect(connected.mock.calls.every(([, media]) => media.signal.aborted)).toBe(true));
  });
  const address = server.address();
  if (!address || typeof address === 'string') throw new Error('Chybí port.');
  const host = '127.0.0.1:' + address.port;
  const send = (route: string, body: string, token = signed(body)) => http('http://' + host + '/phone/' + route, {
    method: 'POST', headers: token ? { authorization: token } : {}, body,
  });
  const post = (route: string, payload: object) => send(route, JSON.stringify(payload));
  const open = (uri: string) => {
    const socket = new WebSocket('ws://' + host + new URL(uri).pathname);
    cleanup.push(() => socket.terminate());
    return socket;
  };
  /** Přijatý hovor s připojenými médii. */
  async function connect(payload: object = answer) {
    const actions = await (await post('answer', payload)).json();
    const uri: string = actions.at(-1).endpoint[0].uri;
    const socket = open(uri);
    await once(socket, 'open');
    const [call, media] = connected.mock.lastCall!;
    const ended = vi.fn();
    call.ended.addEventListener('abort', ended);
    return { call, media, socket, uri, ended };
  }
  const logs = () => output.mock.calls.map(([line]) => JSON.parse(line));
  return { send, post, open, connect, connected, logs };
}
