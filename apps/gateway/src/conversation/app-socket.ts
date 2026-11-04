// Spojení aplikace řemeslníka (#219): WebSocket `/conversation/{firma}` s přihlášením
// `Authorization: Bearer …` (token v adrese není, adresy se logují). Kdo se připojuje, ověří
// gateway u API přes kontrakt (`GET /me`): uživatel musí být členem firmy z adresy.
import type { IncomingMessage } from 'node:http';
import type { Duplex } from 'node:stream';
import type { ApiClient } from '@remeslobot/contracts';
import { WebSocketServer } from 'ws';
import type { ConversationRelay } from './relay.ts';

export const APP_PREFIX = '/conversation/';

export type Identify = (authorization: string, companyId: string) => Promise<string | null>;

/** Uživatel z `GET /me`, když je členem firmy `companyId`; jinak `null`. */
export function identifyWith(api: ApiClient): Identify {
  return async (authorization, companyId) => {
    const { data } = await api.GET('/me', { headers: { Authorization: authorization } });
    const member = data?.companies.some((company) => company.id.toLowerCase() === companyId.toLowerCase()) ?? false;

    return member && data !== undefined ? data.id.toLowerCase() : null;
  };
}

export function appSockets(relay: ConversationRelay, identify: Identify) {
  const sockets = new WebSocketServer({ noServer: true });

  return async (req: IncomingMessage, socket: Duplex, head: Buffer): Promise<void> => {
    const [companyId, ...rest] = (req.url ?? '').slice(APP_PREFIX.length).split('?')[0]?.split('/') ?? [];
    const authorization = req.headers.authorization;
    if (!companyId || rest.length > 0 || authorization === undefined || !authorization.startsWith('Bearer ')) {
      return refuse(socket, 401);
    }
    const company = decodeURIComponent(companyId);
    let userId: string | null;
    try {
      userId = await identify(authorization, company);
    } catch {
      return refuse(socket, 503);
    }
    if (userId === null) return refuse(socket, 403);
    const user = userId;

    sockets.handleUpgrade(req, socket, head, (ws) => {
      const remove = relay.add(company, user, ws);
      ws.on('close', remove);
      ws.on('error', remove);
    });
  };
}

function refuse(socket: Duplex, status: 401 | 403 | 503): void {
  socket.end(`HTTP/1.1 ${status} ${status === 503 ? 'Service Unavailable' : status === 403 ? 'Forbidden' : 'Unauthorized'}\r\nConnection: close\r\n\r\n`);
}
