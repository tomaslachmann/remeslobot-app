import { randomUUID } from 'node:crypto';
import type { Server } from 'node:http';
import { WebSocket, WebSocketServer } from 'ws';
import { ignoreSocketError, refuse } from '../../connection/handshake.ts';
import { Heartbeat } from '../../connection/heartbeat.ts';
import { log } from '../../logging/logger.ts';
import { frameBytes, Outbound } from './outbound.ts';

const prefix = '/media/';
const pathTtlMs = 60_000;
/** Hovor nesmí na mrtvé lince čekat jako výchozí kanál; skončí nejpozději do dvou úderů. */
const callHeartbeatMs = 5_000;
/** Půl vteřiny neodeslaného zvuku: linka stojí a skočení do řeči by přišlo až za ním. */
const maxBufferedBytes = 25 * frameBytes;
const closeInvalidData = 1003;
const closeInternalError = 1011;

type AudioListener = (pcm: Buffer) => void | Promise<void>;

export type CallMedia = {
  outbound: Outbound;
  close: () => void;
  /** Rámec v okamžiku odeslání; zazní až o 100 ms později, na začátku jich odejde pět najednou. */
  onSent: (listener: AudioListener) => () => void;
  signal: AbortSignal;
  onAudio: (listener: AudioListener) => () => void;
};

type Connect = (media: CallMedia) => void | Promise<void>;

/** Cestu vydává pouze obsluha příchozího hovoru (#250). Číslo ani ID hovoru v URL nejsou. */
export function attachCallMedia(server: Server, heartbeatMs = callHeartbeatMs) {
  const sockets = new WebSocketServer({ noServer: true, maxPayload: 16_384 });
  const heartbeat = new Heartbeat(heartbeatMs);
  const pending = new Map<string, Connect>();
  server.on('upgrade', (request, socket, head) => {
    socket.on('error', ignoreSocketError);
    const path = request.url ?? '';
    const connect = pending.get(path);
    if (!connect) return refuse(socket, 403, prefix);
    pending.delete(path);
    sockets.handleUpgrade(request, socket, head, (ws) => {
      ws.once('close', heartbeat.add(ws));
      bind(ws, connect);
    });
    socket.off('error', ignoreSocketError);
  });
  // Nastane až po konci posledního hovoru, běžící hovory neukončuje.
  server.once('close', () => {
    heartbeat.stop();
    sockets.close();
  });

  return function reserve(connect: Connect) {
    const path = prefix + randomUUID();
    pending.set(path, connect);
    setTimeout(() => pending.delete(path), pathTtlMs).unref();
    return path;
  };
}

function bind(ws: WebSocket, connect: Connect) {
  const controller = new AbortController();
  const listeners = new Set<AudioListener>();
  const sent = new Set<AudioListener>();
  const outbound = new Outbound((data) => {
    if (ws.readyState !== WebSocket.OPEN) return;
    ws.send(data);
    if (Buffer.isBuffer(data)) for (const listener of sent) void guard(() => listener(data));
    if (ws.bufferedAmount <= maxBufferedBytes) return;
    log.warn('call_media_stalled', { prefix });
    close();
    // Zavírací rámec by čekal za zadrženým zvukem.
    ws.terminate();
  }, () => ws.bufferedAmount > 0);
  const close = () => {
    outbound.close();
    listeners.clear();
    sent.clear();
    controller.abort();
  };
  /** Chyba odběratele ukončí jen jeho hovor, ne celou službu. */
  const guard = async (run: () => void | Promise<void>) => {
    try {
      await run();
    } catch (error) {
      log.error('call_media_failed', { prefix, error });
      close();
      ws.close(closeInternalError);
    }
  };
  ws.once('close', close);
  ws.on('error', close);
  ws.on('message', (data, binary) => {
    // Úvodní websocket:connected a další řídicí zprávy nejsou zvuk.
    if (!binary) return;
    if (!Buffer.isBuffer(data) || data.length !== frameBytes) {
      close();
      ws.close(closeInvalidData);
      return;
    }
    for (const listener of listeners) void guard(() => listener(data));
  });
  void guard(() => connect({
    outbound, signal: controller.signal,
    // Zvuk i syntéza končí hned; mrtvá linka by zavření potvrdila až po sekundách.
    close() {
      close();
      ws.close();
    },
    onSent(listener) {
      sent.add(listener);
      return () => { sent.delete(listener); };
    },
    onAudio(listener) {
      listeners.add(listener);
      return () => { listeners.delete(listener); };
    },
  }));
}
