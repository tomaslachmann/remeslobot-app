// Spojení aplikace řemeslníka (#219): WebSocket `/conversation/{firma}` s přihlášením
// `Authorization: Bearer …` (token v adrese není, adresy se logují). Kdo se připojuje, ověří
// gateway u API (`identify.ts`); otevřená spojení hlídá `Watcher` (ping/pong a opakované ověření).
import type { IncomingMessage } from 'node:http';
import type { Duplex } from 'node:stream';
import { WebSocketServer } from 'ws';
import type { Identify, Identity } from './identify.ts';
import type { ConversationRelay } from './relay.ts';
import { Watcher, type WatchOptions } from './watcher.ts';

export const APP_PREFIX = '/conversation/';

/** Aplikace do streamu nic neposílá; větší zprávu gateway odmítne (zavře spojení s 1009). */
export const MAX_PAYLOAD_BYTES = 1024;

export interface AppSockets {
  upgrade(req: IncomingMessage, socket: Duplex, head: Buffer): Promise<void>;
  close(): void;
}

export function appSockets(relay: ConversationRelay, identify: Identify, options: WatchOptions = {}): AppSockets {
  const sockets = new WebSocketServer({ noServer: true, maxPayload: MAX_PAYLOAD_BYTES });
  const watcher = new Watcher(identify, options);

  const upgrade = async (req: IncomingMessage, socket: Duplex, head: Buffer): Promise<void> => {
    // Klient může spojení shodit kdykoli během ověření (ECONNRESET); bez posluchače by chyba
    // socketu shodila celou gateway. Po předání do `ws` hlídá chyby on.
    socket.on('error', ignore);
    const [companyId, ...rest] = (req.url ?? '').slice(APP_PREFIX.length).split('?')[0]?.split('/') ?? [];
    const authorization = req.headers.authorization;
    if (!companyId || rest.length > 0 || authorization === undefined || !authorization.startsWith('Bearer ')) {
      return refuse(socket, 401);
    }
    const company = decodeURIComponent(companyId);
    let identity: Identity;
    try {
      identity = await identify(authorization, company);
    } catch {
      return refuse(socket, 503);
    }
    if ('refused' in identity) return refuse(socket, identity.refused);
    const user = identity.user;

    sockets.handleUpgrade(req, socket, head, (ws) => {
      const remove = relay.add(company, user, ws);
      const unwatch = watcher.add(ws, authorization, company, user);
      const forget = () => {
        remove();
        unwatch();
      };
      ws.on('close', forget);
      ws.on('error', forget);
    });
    socket.off('error', ignore);
  };

  return { upgrade, close: () => watcher.stop() };
}

function ignore(): void {}

const REASONS = { 401: 'Unauthorized', 403: 'Forbidden', 503: 'Service Unavailable' } as const;

function refuse(socket: Duplex, status: keyof typeof REASONS): void {
  if (!socket.writable) {
    socket.destroy();
    return;
  }
  socket.end(`HTTP/1.1 ${status} ${REASONS[status]}\r\nConnection: close\r\n\r\n`);
}
