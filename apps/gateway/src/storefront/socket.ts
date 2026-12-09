// Živá výloha (#24): WebSocket `/storefront/live/{slug}`. Přístup určuje podepsaná cookie, kterou
// ověřuje Laravel; gateway jen hlídá stropy spojení a předává `typing` a celé zprávy.
import type { IncomingMessage } from 'node:http';
import type { Duplex } from 'node:stream';
import type { ApiClient, StorefrontEvent } from '@remeslobot/contracts';
import { WebSocket, WebSocketServer } from 'ws';
import { CallGate } from '../connection/call-gate.ts';
import type { SocketChannel } from '../connection/channel.ts';
import { CLOSE_UNAUTHORIZED, ignoreSocketError, MAX_PAYLOAD_BYTES, noticeDeparture, refuse } from '../connection/handshake.ts';
import { Heartbeat } from '../connection/heartbeat.ts';
import { log } from '../logging/logger.ts';
import { clientAddressKey } from './client-address.ts';
import { ConnectionCaps, STOREFRONT_LIMITS, type StorefrontLimits } from './limits.ts';

export const STOREFRONT_PREFIX = '/storefront/live/';

/** Laravel je dočasně nedostupný nebo přetížený; prohlížeč to za chvíli zkusí znovu. */
const CLOSE_RETRY_LATER = 1013;

/** Dlouho se nic nedělo; prohlížeč se znovu připojí, až se vrátí na stránku. */
const CLOSE_IDLE = 1000;

/** Velikost stránky odpovědi Laravelu; plná stránka znamená, že má smysl číst hned dál. */
const PAGE_SIZE = 50;

const TIMEOUT_MS = 3_000;

/** Odmítnutí, které za chvíli může dopadnout jinak (limit, výpadek Laravelu). */
const temporary = (status: number) => status === 429 || status >= 500;

export interface StorefrontOptions {
  api?: ApiClient | undefined;
  origin?: string | undefined;
  /** Kolik reverzních proxy před gateway dopisuje `X-Forwarded-For`; 0 = nevěřit hlavičce. */
  trustedProxies?: number | undefined;
  limits?: Partial<StorefrontLimits> | undefined;
  heartbeatMs?: number | undefined;
}

export function storefrontSockets(options: StorefrontOptions = {}): SocketChannel {
  const { api, origin, trustedProxies = 0 } = options;
  const limits = { ...STOREFRONT_LIMITS, ...options.limits };
  const sockets = new WebSocketServer({ noServer: true, maxPayload: MAX_PAYLOAD_BYTES });
  const heartbeat = new Heartbeat(options.heartbeatMs);
  const caps = new ConnectionCaps(limits);
  const calls = new CallGate(limits.concurrentCalls);

  // Prohlížeč odmítnutí při handshaku uvidí jen jako 1006 a zkoušel by to znovu. Tady ví, že nemá.
  const deny = (req: IncomingMessage, socket: Duplex, head: Buffer) => {
    log.warn('connection_refused', { status: CLOSE_UNAUTHORIZED, prefix: STOREFRONT_PREFIX });
    sockets.handleUpgrade(req, socket, head, (ws) => {
      const timer = setTimeout(() => ws.terminate(), limits.deniedCloseMs);
      timer.unref();
      ws.on('close', () => clearTimeout(timer));
      ws.close(CLOSE_UNAUTHORIZED);
    });
    socket.off('error', ignoreSocketError);
  };

  async function upgrade(req: IncomingMessage, socket: Duplex, head: Buffer): Promise<void> {
    socket.on('error', ignoreSocketError);
    if (api === undefined || origin === undefined) return refuse(socket, 503, STOREFRONT_PREFIX);
    const url = new URL(req.url ?? '/', 'http://gateway');
    const segment = url.pathname.slice(STOREFRONT_PREFIX.length);
    if (!segment || segment.includes('/')) return refuse(socket, 404, STOREFRONT_PREFIX);

    // Strop platí i pro spojení, které se potom odmítne; `ws` navíc může handshake odmítnout bez
    // zavolání obsluhy, proto místo vrací až zavření socketu.
    const release = caps.take(clientAddressKey(req, trustedProxies));
    if (release === null) return refuse(socket, 503, STOREFRONT_PREFIX);
    socket.once('close', release);

    const cookie = req.headers.cookie;
    if (req.headers.origin !== origin || !cookie) return deny(req, socket, head);

    const gone = new AbortController();
    socket.once('close', () => gone.abort(new Error('Klient odešel.')));
    // Odchod klienta volání přeruší, ale chyba to není.
    const noteFailure = (error: unknown) => {
      if (!gone.signal.aborted) log.error('storefront_api_failed', { prefix: STOREFRONT_PREFIX, error });
    };
    const slug = decodeURIComponent(segment);
    let cursor = url.searchParams.get('after') ?? '0:0';
    const pull = () => api.GET('/storefront/{slug}/live', {
      params: { path: { slug }, query: { after: cursor } },
      headers: { Cookie: cookie },
      redirect: 'error',
      signal: AbortSignal.any([gone.signal, AbortSignal.timeout(TIMEOUT_MS)]),
    });

    const stopWatching = noticeDeparture(socket);
    const first = await calls.run(pull, gone.signal).catch((error: unknown) => {
      noteFailure(error);

      return null;
    });
    stopWatching();
    if (first?.data === undefined) return temporary(first?.response.status ?? 503) ? refuse(socket, 503, STOREFRONT_PREFIX) : deny(req, socket, head);

    // Klient odešel, zatímco odpověď doputovala: socket je zavřený a místo by se už nevrátilo.
    if (socket.destroyed) return;
    const releaseSession = caps.takeSession(first.data.session_key);
    if (releaseSession === null) return refuse(socket, 503, STOREFRONT_PREFIX);
    socket.once('close', releaseSession);

    const initial = first.data;
    sockets.handleUpgrade(req, socket, head, (ws) => {
      let timer: ReturnType<typeof setTimeout> | undefined;
      let typing: boolean | undefined;
      let lastChange = Date.now();
      const forget = heartbeat.add(ws);
      ws.on('close', () => {
        forget();
        clearTimeout(timer);
      });
      ws.on('error', () => ws.terminate());

      const send = (event: StorefrontEvent) => ws.send(JSON.stringify(event));
      const publish = (data: typeof initial) => {
        if (ws.readyState !== WebSocket.OPEN) return;
        if (typing !== data.typing) {
          typing = data.typing;
          lastChange = Date.now();
          send({ type: 'typing', active: typing });
        }
        for (const message of data.messages) {
          send({
            type: 'message', id: message.id, text: message.text, cursor: message.cursor, author: { kind: message.author.kind, name: message.author.name },
            ...(message.quick_replies === undefined ? {} : { quickReplies: message.quick_replies }),
          });
          cursor = message.cursor;
          lastChange = Date.now();
        }
        const quiet = Date.now() - lastChange;
        if (quiet >= limits.maxIdleMs) {
          ws.close(CLOSE_IDLE);
          return;
        }
        const delay = data.messages.length >= PAGE_SIZE ? 0 : data.typing || quiet < limits.activeWindowMs ? limits.activePollMs : limits.idlePollMs;
        timer = setTimeout(poll, delay);
        timer.unref();
      };
      const poll = () => {
        void calls.run(pull, gone.signal).then((result) => {
          if (result.data !== undefined) {
            publish(result.data);
          } else {
            log.warn('storefront_poll_refused', { status: result.response.status, prefix: STOREFRONT_PREFIX });
            ws.close(temporary(result.response.status) ? CLOSE_RETRY_LATER : CLOSE_UNAUTHORIZED);
          }
        }).catch((error: unknown) => {
          noteFailure(error);
          ws.close(CLOSE_RETRY_LATER);
        });
      };
      publish(initial);
    });
    socket.off('error', ignoreSocketError);
  }

  return {
    prefix: STOREFRONT_PREFIX,
    upgrade,
    close: () => {
      heartbeat.stop();
      for (const ws of sockets.clients) ws.terminate();
      sockets.close();
    },
  };
}
