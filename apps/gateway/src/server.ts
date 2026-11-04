import { createServer, type Server } from 'node:http';
import { appSockets, APP_PREFIX, type Identify } from './conversation/app-socket.ts';
import { handleInternal, INTERNAL_PREFIX } from './conversation/internal.ts';
import { ConversationRelay } from './conversation/relay.ts';

export interface GatewayOptions {
  /** Sdílené tajemství interního vstupu relé (`GATEWAY_RELAY_SECRET` v API); bez něj je vstup vypnutý. */
  relaySecret?: string | undefined;
  /** Ověření aplikace u API (`GET /me`); bez něj se aplikace nepřipojí. */
  identify?: Identify | undefined;
}

export function createGateway(options: GatewayOptions = {}): Server {
  const relay = new ConversationRelay();
  const server = createServer((req, res) => {
    if (req.method === 'GET' && req.url === '/health') {
      res.writeHead(200, { 'content-type': 'application/json' });
      res.end(JSON.stringify({ status: 'ok' }));
      return;
    }
    if (req.url?.startsWith(INTERNAL_PREFIX)) {
      handleInternal(req, res, relay, options.relaySecret).catch(() => res.writeHead(500).end());
      return;
    }
    res.writeHead(404).end();
  });

  const identify = options.identify ?? (async () => null);
  const upgrade = appSockets(relay, identify);
  server.on('upgrade', (req, socket, head) => {
    if (!req.url?.startsWith(APP_PREFIX)) {
      socket.end('HTTP/1.1 404 Not Found\r\nConnection: close\r\n\r\n');
      return;
    }
    upgrade(req, socket, head).catch(() => socket.destroy());
  });

  return server;
}
