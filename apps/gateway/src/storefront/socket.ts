import type { IncomingMessage } from 'node:http';
import type { Duplex } from 'node:stream';
import type { ApiClient, StorefrontEvent } from '@remeslobot/contracts';
import { WebSocket, WebSocketServer } from 'ws';

export const STOREFRONT_PREFIX = '/storefront/live/';

export function storefrontSockets(api: ApiClient | undefined, origin: string | undefined, intervalMs = 750) {
  const sockets = new WebSocketServer({ noServer: true, maxPayload: 1024 });

  async function upgrade(req: IncomingMessage, socket: Duplex, head: Buffer): Promise<void> {
    const ignore = () => {};
    socket.on('error', ignore);
    const url = new URL(req.url ?? '/', 'http://gateway');
    const segment = url.pathname.slice(STOREFRONT_PREFIX.length);
    const cookie = req.headers.cookie;
    if (api === undefined || origin === undefined || req.headers.origin !== origin || !cookie) {
      socket.end('HTTP/1.1 403 Forbidden\r\nConnection: close\r\n\r\n');
      return;
    }
    if (!segment || segment.includes('/')) {
      socket.end('HTTP/1.1 404 Not Found\r\nConnection: close\r\n\r\n');
      return;
    }

    const slug = decodeURIComponent(segment);
    let cursor = url.searchParams.get('after') ?? '0:0';
    const pull = () => api.GET('/storefront/{slug}/live', {
      params: { path: { slug }, query: { after: cursor } },
      headers: { Cookie: cookie },
      redirect: 'error',
      signal: AbortSignal.timeout(3_000),
    });

    const first = await pull().catch(() => null);
    if (first?.data === undefined) {
      const denied = first !== null && first.response.status < 500;
      socket.end(`HTTP/1.1 ${denied ? '403 Forbidden' : '503 Service Unavailable'}\r\nConnection: close\r\n\r\n`);
      return;
    }

    const initial = first.data;
    if (socket.destroyed) return;
    sockets.handleUpgrade(req, socket, head, (ws) => {
      let timer: ReturnType<typeof setTimeout> | undefined;
      let typing: boolean | undefined;
      let alive = true;
      const heartbeat = setInterval(() => {
        if (!alive) {
          ws.terminate();
          return;
        }
        alive = false;
        ws.ping();
      }, 30_000);
      heartbeat.unref();
      const stop = () => {
        clearInterval(heartbeat);
        clearTimeout(timer);
      };
      ws.on('close', stop);
      ws.on('error', () => { stop(); ws.terminate(); });
      ws.on('pong', () => { alive = true; });

      const send = (event: StorefrontEvent) => ws.send(JSON.stringify(event));
      const publish = (data: typeof initial) => {
        if (ws.readyState !== WebSocket.OPEN) return;
        if (typing !== data.typing) {
          typing = data.typing;
          send({ type: 'typing', active: typing });
        }
        for (const message of data.messages) {
          send({ type: 'message', id: message.id, text: message.text, cursor: message.cursor });
          cursor = message.cursor;
        }
        timer = setTimeout(() => {
          void pull().then(({ data: next, response }) => {
            if (next !== undefined) {
              publish(next);
            } else {
              ws.close(response.status < 500 ? 1008 : 1013);
            }
          }).catch(() => ws.close(1013));
        }, data.messages.length >= 50 ? 0 : intervalMs);
        timer.unref();
      };
      publish(initial);
    });
    socket.off('error', ignore);
  }

  return { upgrade, close: () => { for (const ws of sockets.clients) ws.terminate(); sockets.close(); } };
}
