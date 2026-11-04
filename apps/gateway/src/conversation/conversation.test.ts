import type { Server } from 'node:http';
import type { AddressInfo } from 'node:net';
import { createApiClient, type ConversationStreamMessage } from '@remeslobot/contracts';
import { afterEach, describe, expect, it } from 'vitest';
import { WebSocket } from 'ws';
import { createGateway } from '../server.ts';
import { identifyWith } from './app-socket.ts';

const COMPANY = '0195aaaa-0000-7000-8000-000000000001';
const USER = '0195bbbb-0000-7000-8000-000000000002';
const SECRET = 'tajne-rele';
const TOKEN = 'Bearer token-remeslnika';

// API v testu: `GET /me` zná jen token řemeslníka, který je členem firmy COMPANY.
const api = createApiClient('http://api.test/api', {
  fetch: async (request: Request) => request.headers.get('authorization') === TOKEN
    ? Response.json({ id: USER.toUpperCase(), name: 'Petr', missing: [], companies: [{ id: COMPANY, name: 'Hájek', role: 'owner' }] })
    : Response.json({ message: 'Nepřihlášen.' }, { status: 401 }),
});

let server: Server;
afterEach(() => new Promise<void>((done) => server.close(() => done())));

async function start(): Promise<number> {
  server = createGateway({ relaySecret: SECRET, identify: identifyWith(api) });
  await new Promise<void>((done) => server.listen(0, done));
  return (server.address() as AddressInfo).port;
}

/** Aplikace se připojí; vrátí spojení a přijaté zprávy, nebo stav odmítnutí. */
function connect(port: number, company: string, authorization?: string): Promise<{ ws: WebSocket; received: unknown[] } | number> {
  return new Promise((resolve) => {
    const ws = new WebSocket(`ws://127.0.0.1:${port}/conversation/${company}`, authorization === undefined ? {} : { headers: { Authorization: authorization } });
    const received: unknown[] = [];
    ws.on('message', (data) => received.push(JSON.parse(String(data))));
    ws.on('open', () => resolve({ ws, received }));
    ws.on('unexpected-response', (_req, res) => resolve(res.statusCode ?? 0));
    ws.on('error', () => resolve(0));
  });
}

function post(port: number, user: string, message: unknown, secret = SECRET): Promise<Response> {
  return fetch(`http://127.0.0.1:${port}/internal/conversation/${COMPANY}/${user}`, {
    method: 'POST',
    headers: { Authorization: `Bearer ${secret}`, 'content-type': 'application/json' },
    body: JSON.stringify(message),
  });
}

const delta: ConversationStreamMessage = { type: 'turn_event', turn_id: 'tah-1', event: { type: 'text_delta', text: 'Zítra máš ' } };

describe('relé rozhovoru', () => {
  it('zpráva od API dojde do aplikace řemeslníka, který je členem firmy', async () => {
    const port = await start();
    const app = await connect(port, COMPANY, TOKEN);
    if (typeof app === 'number') throw new Error(`Spojení odmítnuto: ${app}`);

    expect((await post(port, USER, delta)).status).toBe(202);
    expect((await post(port, USER, { type: 'entry_added', seq: 3 })).status).toBe(202);
    await new Promise((done) => setTimeout(done, 50));

    expect(app.received).toEqual([delta, { type: 'entry_added', seq: 3 }]);
    app.ws.close();
  });

  it('zpráva jinému uživateli do aplikace nedojde', async () => {
    const port = await start();
    const app = await connect(port, COMPANY, TOKEN);
    if (typeof app === 'number') throw new Error(`Spojení odmítnuto: ${app}`);

    await post(port, '0195cccc-0000-7000-8000-000000000003', delta);
    await new Promise((done) => setTimeout(done, 50));

    expect(app.received).toEqual([]);
    app.ws.close();
  });

  it('aplikace bez přihlášení nebo mimo firmu se nepřipojí', async () => {
    const port = await start();

    expect(await connect(port, COMPANY)).toBe(401);
    expect(await connect(port, COMPANY, 'Bearer cizi')).toBe(403);
    expect(await connect(port, '0195dddd-0000-7000-8000-000000000004', TOKEN)).toBe(403);
  });

  it('interní vstup bez tajemství nebo se zprávou mimo slovník odmítne', async () => {
    const port = await start();

    expect((await post(port, USER, delta, 'spatne')).status).toBe(401);
    expect((await post(port, USER, { type: 'tool_call_start' })).status).toBe(422);
    expect((await fetch(`http://127.0.0.1:${port}/internal/conversation/${COMPANY}/${USER}`)).status).toBe(404);
  });

  it('bez tajemství je interní vstup vypnutý', async () => {
    server = createGateway();
    await new Promise<void>((done) => server.listen(0, done));
    const { port } = server.address() as AddressInfo;

    expect((await post(port, USER, delta)).status).toBe(503);
  });
});
