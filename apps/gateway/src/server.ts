import type { ApiClient } from '@remeslobot/contracts';
import { createServer, type Server, type ServerResponse } from 'node:http';
import { appSockets, APP_PREFIX } from './conversation/app-socket.ts';
import type { Identify } from './conversation/identify.ts';
import { handleInternal, INTERNAL_PREFIX } from './conversation/internal.ts';
import { ConversationRelay } from './conversation/relay.ts';
import type { WatchOptions } from './conversation/watcher.ts';
import { storefrontAsset } from './storefront/asset.ts';
import { STOREFRONT_PREFIX, storefrontSockets } from './storefront/socket.ts';

export interface GatewayOptions extends WatchOptions {
  /** Sdílené tajemství interního vstupu relé (`GATEWAY_RELAY_SECRET` v API); bez něj je vstup vypnutý. */
  relaySecret?: string | undefined;
  /** Ověření aplikace u API (`GET /me`); bez něj se aplikace nepřipojí. */
  identify?: Identify | undefined;
  storefrontApi?: ApiClient | undefined;
  storefrontOrigin?: string | undefined;
  storefrontPollMs?: number | undefined;
}

/**
 * Gateway má dva servery nad jedním relé: `app` je veřejný (health a WebSocket aplikací),
 * `internal` přijímá zprávy od API a na veřejný port se nevystavuje (review L6).
 */
export interface Gateway {
  app: Server;
  internal: Server;
}

export function createGateway(options: GatewayOptions = {}): Gateway {
  const relay = new ConversationRelay();
  const storefront = storefrontSockets(options.storefrontApi, options.storefrontOrigin, options.storefrontPollMs);
  const app = createServer((req, res) => {
    if (health(req.method, req.url, res)) return;
    if (req.method === 'GET' && req.url === '/storefront-client.js') {
      storefrontAsset(res);
      return;
    }
    res.writeHead(404).end();
  });

  const sockets = appSockets(relay, options.identify ?? (async () => ({ refused: 401 })), options);
  app.on('upgrade', (req, socket, head) => {
    if (req.url?.startsWith(STOREFRONT_PREFIX)) {
      storefront.upgrade(req, socket, head).catch(() => socket.destroy());
      return;
    }
    if (!req.url?.startsWith(APP_PREFIX)) {
      socket.end('HTTP/1.1 404 Not Found\r\nConnection: close\r\n\r\n');
      return;
    }
    sockets.upgrade(req, socket, head).catch(() => socket.destroy());
  });
  app.on('close', () => { sockets.close(); storefront.close(); });

  const internal = createServer((req, res) => {
    if (health(req.method, req.url, res)) return;
    if (req.url?.startsWith(INTERNAL_PREFIX)) {
      handleInternal(req, res, relay, options.relaySecret).catch(() => res.writeHead(500).end());
      return;
    }
    res.writeHead(404).end();
  });

  return { app, internal };
}

function health(method: string | undefined, url: string | undefined, res: ServerResponse): boolean {
  if (method !== 'GET' || url !== '/health') return false;
  res.writeHead(200, { 'content-type': 'application/json' });
  res.end(JSON.stringify({ status: 'ok' }));

  return true;
}
