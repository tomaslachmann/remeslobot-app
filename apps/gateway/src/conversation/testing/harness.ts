// Pomůcky testů gateway (#219): spuštění gateway s falešným API (`GET /me`), připojení
// aplikace a zpráva od API na interní port. Po testu `stopAll()` vše zavře.
import type { AddressInfo } from 'node:net';
import { createApiClient, type ConversationStreamMessage } from '@remeslobot/contracts';
import { WebSocket, type ClientOptions } from 'ws';
import { createGateway, type Gateway, type GatewayOptions } from '../../server.ts';
import { identifyWith } from '../identify.ts';

export const COMPANY = '0195aaaa-0000-7000-8000-000000000001';
export const COMPANY_B = '0195aaaa-0000-7000-8000-00000000000b';
export const USER = '0195bbbb-0000-7000-8000-000000000002';
export const SECRET = 'tajne-rele';
export const TOKEN = 'Bearer token-remeslnika';

export const delta: ConversationStreamMessage = { type: 'turn_event', turn_id: 'tah-1', event: { type: 'text_delta', text: 'Zítra máš ' } };

/** Co falešné API ví: platný token, čí je a firmy, kterých je uživatel členem; test je smí měnit. */
export interface Access {
  token: string;
  user: string;
  companies: string[];
}

export function access(): Access {
  return { token: TOKEN, user: USER, companies: [COMPANY, COMPANY_B] };
}

export function fakeApi(known: Access) {
  return createApiClient('http://api.test/api', {
    fetch: async (request: Request) => request.headers.get('authorization') === known.token
      ? Response.json({ id: known.user.toUpperCase(), name: 'Petr', missing: [], companies: known.companies.map((id) => ({ id, name: 'Firma', role: 'owner' })) })
      : Response.json({ message: 'Nepřihlášen.' }, { status: 401 }),
  });
}

export interface Running {
  app: number;
  internal: number;
}

const gateways: Gateway[] = [];
const clients: WebSocket[] = [];

export async function start(options: GatewayOptions = { relaySecret: SECRET, identify: identifyWith(fakeApi(access())) }): Promise<Running> {
  const gateway = createGateway(options);
  gateways.push(gateway);

  return { app: await listen(gateway.app), internal: await listen(gateway.internal) };
}

async function listen(server: Gateway['app']): Promise<number> {
  await new Promise<void>((done) => server.listen(0, done));

  return (server.address() as AddressInfo).port;
}

export async function stopAll(): Promise<void> {
  for (const client of clients.splice(0)) client.terminate();
  await Promise.all(gateways.splice(0).flatMap((gateway) => [gateway.app, gateway.internal]).map(
    (server) => new Promise<void>((done) => server.close(() => done())),
  ));
}

export interface App {
  ws: WebSocket;
  received: unknown[];
  closed: Promise<number>;
}

/** Aplikace se připojí; vrátí spojení a přijaté zprávy, nebo stav odmítnutí. */
export function connect(port: number, company: string, authorization?: string, options: ClientOptions = {}, query = ''): Promise<App | number> {
  return new Promise((resolve) => {
    const headers = authorization === undefined ? {} : { Authorization: authorization };
    const ws = new WebSocket(`ws://127.0.0.1:${port}/conversation/${company}${query}`, { ...options, headers });
    clients.push(ws);
    const received: unknown[] = [];
    const closed = new Promise<number>((done) => ws.on('close', (code) => done(code)));
    ws.on('message', (data) => received.push(JSON.parse(String(data))));
    ws.on('open', () => resolve({ ws, received, closed }));
    ws.on('unexpected-response', (_req, res) => resolve(res.statusCode ?? 0));
    ws.on('error', () => resolve(0));
  });
}

export async function connected(port: number, company = COMPANY, options: ClientOptions = {}): Promise<App> {
  const app = await connect(port, company, TOKEN, options);
  if (typeof app === 'number') throw new Error(`Spojení odmítnuto: ${app}`);

  return app;
}

export function post(port: number, company: string, user: string, message: unknown, authorization = `Bearer ${SECRET}`): Promise<Response> {
  return fetch(`http://127.0.0.1:${port}/internal/conversation/${company}/${user}`, {
    method: 'POST',
    headers: { Authorization: authorization, 'content-type': 'application/json' },
    body: JSON.stringify(message),
  });
}

export const tick = (ms = 50) => new Promise((done) => setTimeout(done, ms));
