import { createApiClient } from '@remeslobot/contracts';
import { afterEach, expect, it } from 'vitest';
import { WebSocket } from 'ws';
import { start, stopAll } from '../conversation/testing/harness.ts';

const origin = 'http://vyloha.test';
const cookie = 'storefront=signed';
const clients: WebSocket[] = [];

afterEach(async () => {
  for (const client of clients.splice(0)) client.terminate();
  await stopAll();
});

function connect(port: number, after = '0:0', from = origin, session = cookie) {
  const ws = new WebSocket(`ws://127.0.0.1:${port}/storefront/live/podlahy?after=${after}`, {
    origin: from,
    headers: { Cookie: session },
  });
  clients.push(ws);
  const received: unknown[] = [];
  ws.on('message', (data) => received.push(JSON.parse(String(data))));
  const opened = new Promise<number>((resolve) => {
    ws.on('open', () => resolve(101));
    ws.on('unexpected-response', (_request, response) => {
      response.resume();
      ws.terminate();
      resolve(response.statusCode ?? 0);
    });
    ws.on('error', () => resolve(0));
  });

  return { ws, opened, received };
}

it('předá jen typing a celou zprávu, po výpadku dočte od klientova kurzoru', async () => {
  const first = { id: 'first', text: 'První odpověď.', cursor: '1:2' };
  const second = { id: 'second', text: 'Druhá odpověď.', cursor: '2:3' };
  let typing = true;
  let messages: (typeof first)[] = [];
  const api = createApiClient('http://api.test/api', {
    fetch: async (request) => {
      expect(request.headers.get('cookie')).toBe(cookie);
      const url = new URL(request.url);
      expect(url.pathname).toBe('/api/storefront/podlahy/live');
      const after = url.searchParams.get('after');
      return Response.json({
        typing,
        messages: messages.filter((message) => message.cursor > (after ?? '0:0')).map((message) => ({ ...message, text_delta: 'skryté' })),
        events: [{ type: 'text_delta', text: 'skryté' }, { type: 'block' }, { type: 'proposal' }],
      });
    },
  });
  const { app } = await start({ storefrontApi: api, storefrontOrigin: origin, storefrontPollMs: 10 });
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
  const resumed = connect(app, first.cursor);
  expect(await resumed.opened).toBe(101);
  await expect.poll(() => resumed.received).toEqual([{ type: 'typing', active: false }, { type: 'message', ...second }]);
});

it('odmítne cizí origin a cookie, kterou nepotvrdil Laravel', async () => {
  const requests: string[] = [];
  const api = createApiClient('http://api.test/api', {
    fetch: async (request) => {
      requests.push(request.headers.get('cookie') ?? '');
      return Response.json({}, { status: 404 });
    },
  });
  const { app } = await start({ storefrontApi: api, storefrontOrigin: origin });
  expect(await connect(app, '0:0', 'https://cizi.test').opened).toBe(403);
  expect(await connect(app, '0:0', origin, 'storefront=invalid').opened).toBe(403);
  expect(requests).toEqual(['storefront=invalid']);
});

it('servíruje prohlížeči spustitelný skript z TypeScriptu', async () => {
  const { app } = await start({});
  const response = await fetch(`http://127.0.0.1:${app}/storefront-client.js`);
  expect(response.headers.get('content-type')).toContain('text/javascript');
  const script = await response.text();
  expect(() => new Function(script)).not.toThrow();
  expect(script).toContain('Bára píše…');
});
