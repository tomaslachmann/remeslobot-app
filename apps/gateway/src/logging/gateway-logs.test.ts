// Log gateway přes skutečné švy (#757): spojení a volání jdou běžící gateway, test čte, co došlo
// na stdout. Chyby v testech schválně nesou token, cookie, relaci i text zprávy.
import { createApiClient } from '@remeslobot/contracts';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { WebSocket } from 'ws';
import { APP_PREFIX } from '../conversation/app-socket.ts';
import { identifyWith } from '../conversation/identify.ts';
import { INTERNAL_PREFIX } from '../conversation/internal.ts';
import { COMPANY, connect, connected, post, SECRET, start, stopAll, tick, TOKEN, USER, type Running } from '../conversation/testing/harness.ts';
import { STOREFRONT_PREFIX } from '../storefront/socket.ts';

const ORIGIN = 'http://vyloha.test';
const COOKIE = 'storefront=tajna-cookie';
const SESSION = 'tajna-relace-42';
const TEXT = 'Tajný text zákazníka o podlaze';
const LEAK = `GET /me: ${TOKEN}; ${COOKIE}; ${SESSION}; ${TEXT}`;
/** Adresa, kterou `decodeURIComponent` nepřečte: nejkratší cesta ke skutečné chybě v upgradu i relé. */
const MALFORMED = '%E0%A4%A';

const output = vi.spyOn(console, 'log').mockImplementation(() => {});

beforeEach(() => output.mockClear());

afterEach(async () => {
  for (const client of clients.splice(0)) client.terminate();
  await stopAll();
});

const logged = () => output.mock.calls.map(([line]) => JSON.parse(String(line)) as Record<string, unknown>);

function expectNoSecrets(): void {
  const printed = output.mock.calls.flat().join('\n');
  for (const secret of [TOKEN, 'token-remeslnika', COOKIE, 'tajna-cookie', SESSION, TEXT]) expect(printed).not.toContain(secret);
}

const clients: WebSocket[] = [];

function storefront(port: number, { slug = 'podlahy', anonymous = false }: { slug?: string; anonymous?: boolean } = {}) {
  const ws = new WebSocket(`ws://127.0.0.1:${port}${STOREFRONT_PREFIX}${slug}?after=0:0`, { origin: ORIGIN, headers: anonymous ? {} : { Cookie: COOKIE } });
  clients.push(ws);
  const closed = new Promise<number>((resolve) => ws.on('close', (code) => resolve(code)));
  const refused = new Promise<number>((resolve) => {
    ws.on('unexpected-response', (_request, response) => {
      response.resume();
      ws.terminate();
      resolve(response.statusCode ?? 0);
    });
    ws.on('error', () => resolve(0));
  });

  return { closed, refused };
}

function runningStorefront(reply: (request: Request) => Response | Promise<Response>): Promise<Running> {
  const api = createApiClient('http://api.test/api', { fetch: async (request: Request) => reply(request) });

  return start({ storefront: { api, origin: ORIGIN, limits: { activePollMs: 5 } } });
}

const answer = (messages: { id: string; text: string; cursor: string; author: { kind: 'assistant' | 'tradesman'; name: string } }[] = []) =>
  Response.json({ typing: false, messages, session_key: SESSION });

it('výpadek GET /me zanechá řádek bez textu chyby a aplikace dostane 503', async () => {
  const { app } = await start({ identify: async () => { throw new Error(LEAK); } });

  expect(await connect(app, COMPANY, TOKEN)).toBe(503);

  expect(logged()).toEqual([
    { level: 'error', event: 'identify_failed', prefix: APP_PREFIX, error: 'Error' },
    { level: 'warn', event: 'connection_refused', status: 503, prefix: APP_PREFIX },
  ]);
  expectNoSecrets();
});

it('vypršení GET /me je v logu poznat', async () => {
  const hanging = createApiClient('http://api.test/api', {
    fetch: (request: Request) => new Promise<Response>((_resolve, reject) => {
      request.signal.addEventListener('abort', () => reject(request.signal.reason as Error));
    }),
  });
  const { app } = await start({ identify: identifyWith(hanging, 10) });

  expect(await connect(app, COMPANY, TOKEN)).toBe(503);

  expect(logged()).toContainEqual({ level: 'error', event: 'identify_failed', prefix: APP_PREFIX, error: 'TimeoutError' });
});

it.each([
  ['chyba s vymyšleným jménem', () => Object.assign(new Error('x'), { name: LEAK })],
  ['vyhozený text', () => LEAK],
  ['objekt s tokenem', () => ({ authorization: TOKEN, message: TEXT })],
])('%s se do logu nedostane', async (_name, thrown) => {
  const { app } = await start({ identify: async () => { throw thrown(); } });

  expect(await connect(app, COMPANY, TOKEN)).toBe(503);

  expect(logged()).toContainEqual({ level: 'error', event: 'identify_failed', prefix: APP_PREFIX, error: 'unknown' });
  expectNoSecrets();
});

it('odmítnuté spojení aplikace zanechá stav a kanál, ne adresu ani token', async () => {
  const { app } = await start({ identify: async () => ({ refused: 403 }) });

  expect(await connect(app, COMPANY, undefined, {}, `?token=${SESSION}`)).toBe(401);
  expect(await connect(app, COMPANY, TOKEN)).toBe(403);

  expect(logged()).toEqual([
    { level: 'warn', event: 'connection_refused', status: 401, prefix: APP_PREFIX },
    { level: 'warn', event: 'connection_refused', status: 403, prefix: APP_PREFIX },
  ]);
  expect(output.mock.calls.flat().join('\n')).not.toContain(COMPANY);
  expectNoSecrets();
});

it('spojení na neznámou adresu zanechá 404 bez adresy', async () => {
  const { app } = await start({});
  const ws = new WebSocket(`ws://127.0.0.1:${app}/neco/${SESSION}`);
  clients.push(ws);

  await new Promise<void>((done) => ws.on('error', () => done()));

  expect(logged()).toEqual([{ level: 'warn', event: 'connection_refused', status: 404 }]);
  expectNoSecrets();
});

it('chyba upgradu zanechá řádek a spojení skončí', async () => {
  const { app } = await runningStorefront(() => answer());

  expect(await storefront(app, { slug: MALFORMED }).refused).toBe(0);

  expect(logged()).toEqual([{ level: 'error', event: 'upgrade_failed', prefix: STOREFRONT_PREFIX, error: 'URIError' }]);
});

it('chyba interního relé zanechá řádek bez těla zprávy', async () => {
  const { internal } = await start({ relaySecret: SECRET });

  const res = await post(internal, MALFORMED, USER, { type: 'turn_event', turn_id: 'tah-1', event: { type: 'text_delta', text: TEXT } });

  expect(res.status).toBe(500);
  expect(logged()).toEqual([{ level: 'error', event: 'relay_failed', status: 500, prefix: INTERNAL_PREFIX, error: 'URIError' }]);
  expectNoSecrets();
});

it('výpadek API při opakovaném ověření zanechá řádek a spojení zůstane', async () => {
  let failing = false;
  const identify = async () => {
    if (failing) throw new Error(LEAK);

    return { user: USER };
  };
  const { app } = await start({ identify, recheckMs: 5 });
  const conn = await connected(app);

  failing = true;
  await vi.waitFor(() => expect(logged()).toContainEqual({ level: 'warn', event: 'identify_recheck_failed', error: 'Error' }));

  expect(conn.ws.readyState).toBe(conn.ws.OPEN);
  expectNoSecrets();
});

it('výloha: chyba prvního volání zanechá řádek bez cookie a prohlížeč dostane 503', async () => {
  const { app } = await runningStorefront(() => { throw new TypeError(LEAK); });

  expect(await storefront(app).refused).toBe(503);

  expect(logged()).toEqual([
    { level: 'error', event: 'storefront_api_failed', prefix: STOREFRONT_PREFIX, error: 'TypeError' },
    { level: 'warn', event: 'connection_refused', status: 503, prefix: STOREFRONT_PREFIX },
  ]);
  expectNoSecrets();
});

it('výloha: chyba dalšího čtení zanechá řádek bez relace a textu, spojení se zavře 1013', async () => {
  let calls = 0;
  const { app } = await runningStorefront(() => {
    calls += 1;
    if (calls > 1) throw new Error(LEAK);

    return answer([{ id: 'a', text: TEXT, cursor: '1:1', author: { kind: 'assistant', name: 'Bára' } }]);
  });

  expect(await storefront(app).closed).toBe(1013);

  expect(logged()).toEqual([{ level: 'error', event: 'storefront_api_failed', prefix: STOREFRONT_PREFIX, error: 'Error' }]);
  expectNoSecrets();
});

it('výloha: odmítnuté čtení zanechá stav API a spojení se zavře jako dřív', async () => {
  let calls = 0;
  const { app } = await runningStorefront(() => {
    calls += 1;

    return calls > 1 ? Response.json({ message: TEXT }, { status: 500 }) : answer();
  });

  expect(await storefront(app).closed).toBe(1013);

  expect(logged()).toEqual([{ level: 'warn', event: 'storefront_poll_refused', status: 500, prefix: STOREFRONT_PREFIX }]);
  expectNoSecrets();
});

it('výloha: spojení bez cookie zanechá kód zavření', async () => {
  const { app } = await runningStorefront(() => answer());

  expect(await storefront(app, { anonymous: true }).closed).toBe(1008);

  expect(logged()).toEqual([{ level: 'warn', event: 'connection_refused', status: 1008, prefix: STOREFRONT_PREFIX }]);
});

it('odchod klienta během čtení není chyba', async () => {
  let arrived: () => void = () => {};
  const reached = new Promise<void>((done) => { arrived = done; });
  const { app } = await runningStorefront((request) => new Promise<Response>((_resolve, reject) => {
    request.signal.addEventListener('abort', () => reject(request.signal.reason as Error));
    arrived();
  }));

  const ws = new WebSocket(`ws://127.0.0.1:${app}${STOREFRONT_PREFIX}podlahy`, { origin: ORIGIN, headers: { Cookie: COOKIE } });
  clients.push(ws);
  ws.on('error', () => {});
  await reached;
  ws.terminate();
  await tick();

  expect(logged()).toEqual([]);
});
