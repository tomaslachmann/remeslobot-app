import { createApiClient } from '@remeslobot/contracts';
import type { ServerResponse } from 'node:http';
import { createConnection } from 'node:net';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { WebSocket } from 'ws';
import { start, stopAll, tick } from '../conversation/testing/harness.ts';
import type { StorefrontLimits } from './limits.ts';

const origin = 'http://vyloha.test';
const cookie = 'storefront=signed';
const clients: WebSocket[] = [];

afterEach(async () => {
  for (const client of clients.splice(0)) client.terminate();
  await stopAll();
});

function connect(port: number, { after = '0:0', from = origin, session = cookie, forwardedFor }: { after?: string; from?: string; session?: string; forwardedFor?: string } = {}) {
  const ws = new WebSocket(`ws://127.0.0.1:${port}/storefront/live/podlahy?after=${after}`, {
    origin: from,
    headers: { Cookie: session, ...(forwardedFor === undefined ? {} : { 'X-Forwarded-For': forwardedFor }) },
  });
  clients.push(ws);
  const received: unknown[] = [];
  ws.on('message', (data) => received.push(JSON.parse(String(data))));
  const closed = new Promise<number>((resolve) => ws.on('close', (code) => resolve(code)));
  const opened = new Promise<number>((resolve) => {
    ws.on('open', () => resolve(101));
    ws.on('unexpected-response', (_request, response) => {
      response.resume();
      ws.terminate();
      resolve(response.statusCode ?? 0);
    });
    ws.on('error', () => resolve(0));
  });

  return { ws, opened, received, closed };
}

/** Odpověď Laravelu v klidu; klíč relace je tady cookie, není-li řečeno jinak. */
function idle(request: Request, sessionKey = request.headers.get('cookie') ?? '') {
  return Response.json({ typing: false, messages: [], session_key: sessionKey });
}

/** Falešný Laravel: počítá volání, co odpoví, určí test. */
function laravel(reply: (url: URL, request: Request) => Response | Promise<Response> = (_url, request) => idle(request)) {
  const requests: string[] = [];
  const api = createApiClient('http://api.test/api', {
    fetch: async (request) => {
      requests.push(request.headers.get('cookie') ?? '');

      return reply(new URL(request.url), request);
    },
  });

  return { api, requests };
}

const running = (api: ReturnType<typeof createApiClient>, limits: Partial<StorefrontLimits> = {}, trustedProxies = 0) =>
  start({ storefront: { api, origin, trustedProxies, limits: { activePollMs: 10, ...limits } } });

it('předá jen typing a celou zprávu, po výpadku dočte od klientova kurzoru', async () => {
  const first = { id: 'first', text: 'První odpověď.', cursor: '1:2', author: { kind: 'tradesman', name: 'Jan Hájek' } };
  const second = { id: 'second', text: 'Druhá odpověď.', cursor: '2:3', author: { kind: 'assistant', name: 'Bára' } };
  let typing = true;
  let messages: (typeof first)[] = [];
  const { api } = laravel((url, request) => {
    expect(request.headers.get('cookie')).toBe(cookie);
    expect(url.pathname).toBe('/api/storefront/podlahy/live');
    const after = url.searchParams.get('after');

    return Response.json({
      typing,
      session_key: 'relace',
      messages: messages.filter((message) => message.cursor > (after ?? '0:0')).map((message) => ({ ...message, text_delta: 'skryté', author: { ...message.author, secret: 'skryté' } })),
      events: [{ type: 'text_delta', text: 'skryté' }, { type: 'block' }, { type: 'proposal' }],
    });
  });
  const { app } = await running(api);
  const current = connect(app);
  expect(await current.opened).toBe(101);
  await expect.poll(() => current.received).toEqual([{ type: 'typing', active: true }]);
  typing = false;
  messages = [first];
  await expect.poll(() => current.received).toEqual([
    { type: 'typing', active: true }, { type: 'typing', active: false }, { type: 'message', ...first },
  ]);
  current.ws.terminate();
  messages = [first, second];
  const resumed = connect(app, { after: first.cursor });
  expect(await resumed.opened).toBe(101);
  await expect.poll(() => resumed.received).toEqual([{ type: 'typing', active: false }, { type: 'message', ...second }]);
});

it('tlačítka s časy z nabídky (quick_replies) předá jako quickReplies, zpráva bez nich je nemá', async () => {
  const offer = { id: 'offer', text: 'Mohu v těchto časech.', cursor: '1:2', author: { kind: 'assistant', name: 'Bára' }, quick_replies: ['Ve středu 11. listopadu v 10:00', 'Ve středu 11. listopadu ve 12:00'] };
  const plain = { id: 'plain', text: 'Dobrý den.', cursor: '2:3', author: { kind: 'assistant', name: 'Bára' } };
  const { api } = laravel((url) => Response.json({ typing: false, session_key: 'relace', messages: [offer, plain].filter((message) => message.cursor > (url.searchParams.get('after') ?? '0:0')) }));
  const { app } = await running(api);
  const current = connect(app);

  await current.opened;
  const { quick_replies: quickReplies, ...rest } = offer;
  await expect.poll(() => current.received).toEqual([{ type: 'typing', active: false }, { type: 'message', ...rest, quickReplies }, { type: 'message', ...plain }]);
});

it('zprávu zákazníka (autor customer) předá stejnou událostí jako odpovědi', async () => {
  const own = { id: 'own', text: 'Kdy můžete?', cursor: '1:1', author: { kind: 'customer', name: '' } };
  const { api } = laravel((url) => Response.json({ typing: false, session_key: 'relace', messages: [own].filter((message) => message.cursor > (url.searchParams.get('after') ?? '0:0')) }));
  const { app } = await running(api);
  const current = connect(app);

  await current.opened;
  await expect.poll(() => current.received).toEqual([{ type: 'typing', active: false }, { type: 'message', ...own }]);
});

describe('odmítnutí', () => {
  it('cizí origin a cookie, kterou nepotvrdil Laravel: spojení přijme a zavře 1008, ať prohlížeč nezkouší znovu', async () => {
    const { api, requests } = laravel(() => Response.json({}, { status: 404 }));
    const { app } = await running(api);

    const foreign = connect(app, { from: 'https://cizi.test' });
    expect(await foreign.opened).toBe(101);
    expect(await foreign.closed).toBe(1008);
    const invalid = connect(app, { session: 'storefront=invalid' });
    expect(await invalid.opened).toBe(101);
    expect(await invalid.closed).toBe(1008);
    expect(requests).toEqual(['storefront=invalid']);
  });

  it.each([429, 500])('Laravel odpověděl %i: dočasné odmítnutí, ne 1008', async (status) => {
    const { api } = laravel(() => Response.json({}, { status }));
    const { app } = await running(api);

    expect(await connect(app).opened).toBe(503);
  });

  it.each([[429, 1013], [500, 1013], [404, 1008]])('když Laravel při dotazování vrátí %i, zavře spojení %i', async (status, code) => {
    let failing = false;
    const { api } = laravel((_url, request) => (failing ? Response.json({}, { status }) : idle(request)));
    const { app } = await running(api);
    const current = connect(app);
    expect(await current.opened).toBe(101);

    failing = true;

    expect(await current.closed).toBe(code);
  });
});

describe('stropy veřejného kanálu', () => {
  it('strop relace drží klíč od Laravelu, ne podoba cookie: přidaná položka ani nové šifrování ho neobejdou', async () => {
    const { api } = laravel((_url, request) => idle(request, 'hmac-relace'));
    const { app } = await running(api, { connectionsPerSession: 2, activePollMs: 60_000, idlePollMs: 60_000 });
    const open = [connect(app, { session: 'storefront=iv-1' }), connect(app, { session: 'storefront=iv-2' })];
    expect(await Promise.all(open.map(({ opened }) => opened))).toEqual([101, 101]);

    expect(await connect(app, { session: 'storefront=iv-1; x=1' }).opened).toBe(503);
    expect(await connect(app, { session: 'storefront=iv-3' }).opened).toBe(503);

    open[0]?.ws.terminate();
    await open[0]?.closed;
    await expect.poll(async () => connect(app, { session: 'storefront=iv-4' }).opened).toBe(101);
  });

  it('jiná relace má vlastní počítadlo', async () => {
    const { api } = laravel();
    const { app } = await running(api, { connectionsPerSession: 1, activePollMs: 60_000, idlePollMs: 60_000 });

    expect(await connect(app, { session: 'storefront=a' }).opened).toBe(101);
    expect(await connect(app, { session: 'storefront=b' }).opened).toBe(101);
  });

  it('nad stropem adresy ani celku Laravel nevolá', async () => {
    const { api, requests } = laravel();
    const { app } = await running(api, { connectionsPerAddress: 1, activePollMs: 60_000, idlePollMs: 60_000 });
    expect(await connect(app, { session: 'storefront=a' }).opened).toBe(101);
    const before = requests.length;

    expect(await connect(app, { session: 'storefront=b' }).opened).toBe(503);
    expect(requests).toHaveLength(before);
  });

  it('nad stropem spojení na adresu odmítne i s jinou cookie; za proxy počítá adresu z hlavičky', async () => {
    const { api, requests } = laravel();
    const { app } = await running(api, { connectionsPerAddress: 1, activePollMs: 60_000, idlePollMs: 60_000 }, 1);

    expect(await connect(app, { session: 'storefront=a', forwardedFor: '198.51.100.7' }).opened).toBe(101);
    const before = requests.length;
    // Podvržená první položka nic nezmění: proxy dopisuje skutečnou adresu na konec.
    expect(await connect(app, { session: 'storefront=b', forwardedFor: '10.0.0.1, 198.51.100.7' }).opened).toBe(503);
    expect(requests).toHaveLength(before);
    expect(await connect(app, { session: 'storefront=c', forwardedFor: '198.51.100.8' }).opened).toBe(101);
  });

  it('bez důvěryhodné proxy hlavičku ignoruje a strop obejít nejde', async () => {
    const { api } = laravel();
    const { app } = await running(api, { connectionsPerAddress: 1, activePollMs: 60_000, idlePollMs: 60_000 });

    expect(await connect(app, { session: 'storefront=a', forwardedFor: '198.51.100.7' }).opened).toBe(101);
    expect(await connect(app, { session: 'storefront=b', forwardedFor: '198.51.100.8' }).opened).toBe(503);
  });

  it('nad celkovým stropem odmítne každého a odmítnutá cookie místo neblokuje', async () => {
    let allowed = false;
    const { api } = laravel((_url, request) => (allowed ? idle(request) : Response.json({}, { status: 404 })));
    const { app } = await running(api, { connectionsTotal: 1, activePollMs: 60_000, idlePollMs: 60_000 });

    expect(await connect(app, { session: 'storefront=bad' }).closed).toBe(1008);
    allowed = true;
    expect(await connect(app, { session: 'storefront=a' }).opened).toBe(101);
    expect(await connect(app, { session: 'storefront=b' }).opened).toBe(503);
  });

  it('handshake, který `ws` odmítne, místo v stropu nezabere', async () => {
    const { api } = laravel();
    const { app } = await running(api, { connectionsPerSession: 1, activePollMs: 60_000, idlePollMs: 60_000 });

    const broken = createConnection(app, '127.0.0.1').resume();
    broken.write(`GET /storefront/live/podlahy HTTP/1.1\r\nHost: x\r\nConnection: Upgrade\r\nUpgrade: websocket\r\nOrigin: ${origin}\r\nCookie: ${cookie}\r\n\r\n`);
    await new Promise((done) => broken.once('close', done));

    await expect.poll(async () => connect(app).opened).toBe(101);
  });

  it('odmítnuté spojení zabírá místo ve stropu a nepotvrzené zavření ho nedrží', async () => {
    const { api } = laravel();
    const { app } = await running(api, { connectionsPerAddress: 1, deniedCloseMs: 200, activePollMs: 60_000, idlePollMs: 60_000 });

    // Klient bez potvrzení zavření: dostane 101 a 1008, ale sám nic neudělá.
    const silent = createConnection(app, '127.0.0.1');
    const answered = new Promise((done) => silent.once('data', done));
    const closed = new Promise((done) => silent.once('close', done));
    silent.write(`GET /storefront/live/podlahy HTTP/1.1\r\nHost: x\r\nConnection: Upgrade\r\nUpgrade: websocket\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nOrigin: https://cizi.test\r\n\r\n`);
    await answered;
    expect(await connect(app).opened).toBe(503);

    await closed;
    await expect.poll(async () => connect(app).opened).toBe(101);
  });

  it('kdo čekal ve frontě a odešel, Laravel už nevolá', async () => {
    let finish = () => {};
    let held = true;
    const { api, requests } = laravel(async (_url, request) => {
      if (held) {
        held = false;
        await new Promise<void>((done) => { finish = done; });
      }

      return idle(request);
    });
    const { app } = await running(api, { concurrentCalls: 1, activePollMs: 60_000, idlePollMs: 60_000 });
    const first = connect(app, { session: 'storefront=a' });
    await expect.poll(() => requests.length).toBe(1);
    const waiting = connect(app, { session: 'storefront=b' });
    await tick(20);
    waiting.ws.terminate();
    await tick(20);

    finish();

    expect(await first.opened).toBe(101);
    await tick(20);
    expect(requests).toEqual(['storefront=a']);
  });

  it('souběh volání Laravelu nepřekročí strop', async () => {
    let active = 0;
    let highest = 0;
    const { api } = laravel(async () => {
      highest = Math.max(highest, ++active);
      await tick(5);
      active -= 1;

      return Response.json({ typing: true, messages: [], session_key: 'relace' });
    });
    const { app } = await running(api, { concurrentCalls: 2, activePollMs: 1 });
    const sessions = ['a', 'b', 'c', 'd', 'e'].map((name) => connect(app, { session: `storefront=${name}` }));

    await Promise.all(sessions.map(({ opened }) => opened));
    await tick(60);

    expect(highest).toBe(2);
  });
});

describe('zátěž dotazováním', () => {
  it('v klidu se dotazuje pomalu, během tahu rychle', async () => {
    let typing = false;
    const { api, requests } = laravel(() => Response.json({ typing, messages: [], session_key: 'relace' }));
    const { app } = await running(api, { activePollMs: 5, idlePollMs: 60_000, activeWindowMs: 0 });
    const current = connect(app);
    expect(await current.opened).toBe(101);
    await tick(40);
    // Jen ověření při připojení; do další minuty se v klidu nikdo neptá.
    expect(requests).toHaveLength(1);

    typing = true;
    const { app: busyApp } = await running(api, { activePollMs: 5, idlePollMs: 60_000, activeWindowMs: 0 });
    const busy = connect(busyApp);
    expect(await busy.opened).toBe(101);
    await expect.poll(() => requests.length).toBeGreaterThan(4);
  });

  it('spojení bez změny po nejdelší době zavře, a tím ho přestane dotazovat', async () => {
    const { api, requests } = laravel();
    const { app } = await running(api, { activePollMs: 1, idlePollMs: 1, activeWindowMs: 0, maxIdleMs: 15 });
    const current = connect(app);

    expect(await current.closed).toBe(1000);
    const after = requests.length;
    await tick(30);
    expect(requests).toHaveLength(after);
  });
});

it('když se skript nedá připravit, odpoví 500 a výjimka gateway neshodí', async () => {
  vi.resetModules();
  vi.doMock('node:module', () => ({ stripTypeScriptTypes: () => { throw new Error('nejde přeložit'); } }));
  const { storefrontAsset } = await import('./asset.ts');
  const response = { writeHead: vi.fn(() => response), end: vi.fn() };

  storefrontAsset(response as unknown as ServerResponse);

  expect(response.writeHead).toHaveBeenCalledWith(500);
  vi.doUnmock('node:module');
});
