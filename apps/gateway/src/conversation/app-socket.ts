// Spojení aplikace řemeslníka (#219): WebSocket `/conversation/{firma}` s přihlášením
// `Authorization: Bearer …` (token v adrese není, adresy se logují). Kdo se připojuje, ověří
// gateway u API (`identify.ts`); otevřená spojení hlídá `Watcher` (ping/pong a opakované ověření).
import type { IncomingMessage } from 'node:http';
import type { Duplex } from 'node:stream';
import { WebSocketServer } from 'ws';
import type { SocketChannel } from '../connection/channel.ts';
import { ignoreSocketError, MAX_PAYLOAD_BYTES, refuse } from '../connection/handshake.ts';
import { log } from '../logging/logger.ts';
import type { Identify, Identity } from './identify.ts';
import type { ConversationRelay } from './relay.ts';
import { Watcher, type WatchOptions } from './watcher.ts';

export const APP_PREFIX = '/conversation/';

export function appSockets(relay: ConversationRelay, identify: Identify, options: WatchOptions = {}): SocketChannel {
  const sockets = new WebSocketServer({ noServer: true, maxPayload: MAX_PAYLOAD_BYTES });
  const watcher = new Watcher(identify, options);

  const upgrade = async (req: IncomingMessage, socket: Duplex, head: Buffer): Promise<void> => {
    socket.on('error', ignoreSocketError);
    const [companyId, ...rest] = (req.url ?? '').slice(APP_PREFIX.length).split('?')[0]?.split('/') ?? [];
    const authorization = req.headers.authorization;
    if (!companyId || rest.length > 0 || authorization === undefined || !authorization.startsWith('Bearer ')) {
      return refuse(socket, 401, APP_PREFIX);
    }
    const company = decodeURIComponent(companyId);
    let identity: Identity;
    try {
      identity = await identify(authorization, company);
    } catch (error) {
      log.error('identify_failed', { prefix: APP_PREFIX, error });

      return refuse(socket, 503, APP_PREFIX);
    }
    if ('refused' in identity) return refuse(socket, identity.refused, APP_PREFIX);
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
    socket.off('error', ignoreSocketError);
  };

  return { prefix: APP_PREFIX, upgrade, close: () => watcher.stop() };
}
