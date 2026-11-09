import { createServer, type Server, type ServerResponse } from 'node:http';
import type { SocketChannel } from './connection/channel.ts';
import { refuse } from './connection/handshake.ts';
import { appSockets } from './conversation/app-socket.ts';
import type { Identify } from './conversation/identify.ts';
import { handleInternal, INTERNAL_PREFIX } from './conversation/internal.ts';
import { ConversationRelay } from './conversation/relay.ts';
import { log } from './logging/logger.ts';
import type { WatchOptions } from './conversation/watcher.ts';
import { storefrontAsset } from './storefront/asset.ts';
import { storefrontSockets, type StorefrontOptions } from './storefront/socket.ts';

export interface GatewayOptions extends WatchOptions {
  /** Sdílené tajemství interního vstupu relé (`GATEWAY_RELAY_SECRET` v API); bez něj je vstup vypnutý. */
  relaySecret?: string | undefined;
  /** Ověření aplikace u API (`GET /me`); bez něj se aplikace nepřipojí. */
  identify?: Identify | undefined;
  /** Živá výloha; bez `api` a `origin` je vypnutá. */
  storefront?: StorefrontOptions | undefined;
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
  const app = createServer((req, res) => {
    if (health(req.method, req.url, res)) return;
    if (req.method === 'GET' && req.url === '/storefront-client.js') {
      storefrontAsset(res);
      return;
    }
    res.writeHead(404).end();
  });

  const channels: SocketChannel[] = [
    appSockets(relay, options.identify ?? (async () => ({ refused: 401 })), options),
    storefrontSockets(options.storefront),
  ];
  app.on('upgrade', (req, socket, head) => {
    const channel = channels.find(({ prefix }) => req.url?.startsWith(prefix));
    if (channel === undefined) {
      refuse(socket, 404);
      return;
    }
    channel.upgrade(req, socket, head).catch((error: unknown) => {
      log.error('upgrade_failed', { prefix: channel.prefix, error });
      socket.destroy();
    });
  });
  app.on('close', () => { for (const channel of channels) channel.close(); });

  const internal = createServer((req, res) => {
    if (health(req.method, req.url, res)) return;
    if (req.url?.startsWith(INTERNAL_PREFIX)) {
      handleInternal(req, res, relay, options.relaySecret).catch((error: unknown) => {
        log.error('relay_failed', { status: 500, prefix: INTERNAL_PREFIX, error });
        res.writeHead(500).end();
      });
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
