import { randomUUID } from 'node:crypto';
import type { Server } from 'node:http';
import { WebSocket, WebSocketServer } from 'ws';
import { frameBytes, Outbound } from './outbound.ts';

export type CallMedia = {
  outbound: Outbound;
  close: () => void;
  onSent: (listener: (pcm: Buffer) => void) => () => void;
  signal: AbortSignal;
  onAudio: (listener: (pcm: Buffer) => void) => () => void;
};

type Connect = (media: CallMedia) => void;

/** Cestu vydává pouze obsluha příchozího hovoru (#250). Číslo ani ID hovoru v URL nejsou. */
export function attachCallMedia(server: Server) {
  const sockets = new WebSocketServer({ noServer: true, maxPayload: 16_384 });
  const pending = new Map<string, Connect>();
  server.on('upgrade', (request, socket, head) => {
    const path = request.url ?? '';
    const connect = pending.get(path);
    if (!connect) {
      socket.end('HTTP/1.1 403 Forbidden\r\nConnection: close\r\n\r\n', () => socket.destroy());
      return;
    }
    pending.delete(path);
    sockets.handleUpgrade(request, socket, head, (ws) => bind(ws, connect));
  });
  server.once('close', () => {
    pending.clear();
    sockets.close();
  });

  return function reserve(connect: Connect) {
    const path = '/media/' + randomUUID();
    pending.set(path, connect);
    setTimeout(() => pending.delete(path), 60_000).unref();
    return path;
  };
}

function bind(ws: WebSocket, connect: Connect) {
  const controller = new AbortController();
  const listeners = new Set<(pcm: Buffer) => void>();
  const sent = new Set<(pcm: Buffer) => void>();
  const outbound = new Outbound((data) => {
    if (ws.readyState !== WebSocket.OPEN) return;
    ws.send(data);
    if (Buffer.isBuffer(data)) for (const listener of sent) listener(data);
  });
  const close = () => {
    outbound.close();
    listeners.clear();
    sent.clear();
    controller.abort();
  };
  ws.once('close', close);
  ws.once('error', close);
  ws.on('message', (data, binary) => {
    // Úvodní webSocket:connected a další řídicí zprávy nejsou zvuk.
    if (!binary) return;
    if (!Buffer.isBuffer(data) || data.length !== frameBytes) {
      close();
      ws.close(1003);
      return;
    }
    for (const listener of listeners) listener(data);
  });
  connect({
    outbound, signal: controller.signal,
    close: () => ws.close(),
    onSent(listener) {
      sent.add(listener);
      return () => { sent.delete(listener); };
    },
    onAudio(listener) {
      listeners.add(listener);
      return () => { listeners.delete(listener); };
    },
  });
}
