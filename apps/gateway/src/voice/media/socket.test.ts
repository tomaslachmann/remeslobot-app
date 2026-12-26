import { once } from 'node:events';
import { createServer } from 'node:http';
import { setTimeout as delay } from 'node:timers/promises';
import { afterEach, expect, it, vi } from 'vitest';
import { WebSocket } from 'ws';
import { phoneResponse } from '../synthesis/phone/response.ts';
import { attachCallMedia, type CallMedia } from './socket.ts';

const cleanups: (() => void)[] = [];
afterEach(() => { cleanups.splice(0).forEach((close) => close()); });

/** Simulátor přehrává PCM16 po 20 ms, zachytí i textové povely zpět k operátorovi. */
async function simulator() {
  const server = createServer();
  const reserve = attachCallMedia(server);
  server.listen(0, '127.0.0.1');
  await once(server, 'listening');
  const address = server.address();
  if (!address || typeof address === 'string') throw new Error('Chybí port.');
  const received: (Buffer | string)[] = [];
  const connect = vi.fn<(media: CallMedia) => void>();
  const path = reserve(connect);
  const open = (route: string) => {
    const ws = new WebSocket('ws://127.0.0.1:' + address.port + route);
    ws.on('message', (data, binary) => received.push(binary ? data as Buffer : data.toString()));
    cleanups.push(() => ws.terminate());
    return ws;
  };
  cleanups.push(() => server.close());
  const socket = open(path);
  await once(socket, 'open');
  const media = connect.mock.calls[0]![0];
  async function replay(pcm: Buffer) {
    socket.send('{"event":"websocket:connected"}');
    for (let offset = 0; offset < pcm.length; offset += 640) {
      socket.send(pcm.subarray(offset, offset + 640));
      await delay(20);
    }
  }
  return { open, path, connect, media, received, replay, socket };
}

it('jen jeden hovor s platnou cestou, zvuk dostávají jen přihlášení odběratelé', async () => {
  const { open, path, connect, media, replay, socket } = await simulator();
  for (const route of ['/media/', '/media/neplatny', path]) {
    const [error] = await once(open(route), 'error');
    expect(error.message).toContain('403');
  }
  expect(connect).toHaveBeenCalledTimes(1);
  const listen = vi.fn();
  const unsubscribe = media.onAudio(listen);
  await replay(Buffer.alloc(1280, 3));
  await vi.waitFor(() => expect(listen).toHaveBeenCalledTimes(2));
  unsubscribe();
  await replay(Buffer.alloc(640));
  socket.close();
  await once(socket, 'close');
  await vi.waitFor(() => expect(media.signal.aborted).toBe(true));
  expect(listen.mock.calls).toEqual([[Buffer.alloc(640, 3)], [Buffer.alloc(640, 3)]]);
});

it('skočení do řeči po celé větě vyprázdní frontu i pro pozdní rámce', async () => {
  const { media: { outbound }, received, socket } = await simulator();
  const write = outbound.writer();
  const response = phoneResponse('a', async function* ({ text }) {
    yield Buffer.alloc(text === 'První.' ? 960 : 960 * 50, 1);
  }, write, { speech: vi.fn() });
  await response.write('První.');
  await response.write('Druhá.');
  await response.end();
  await vi.waitFor(() => expect(received.length).toBeGreaterThan(1));
  outbound.clear();
  write({ kind: 'audio', responseId: 'a', segmentId: 3, pcm: Buffer.alloc(640) });
  await vi.waitFor(() => expect(received.at(-1)).toBe('{"action":"clear"}'));
  const count = received.length;
  await delay(60);
  expect(received).toHaveLength(count);
  expect(outbound.played('a', 1)).toBe('response');
  expect(outbound.played('a', 2)).toBeUndefined();
  expect(socket.readyState).toBe(WebSocket.OPEN);
});

it('oprava přes WebSocket dohraje otevřený úsek a další větu zahodí bez clear', async () => {
  const { media: { outbound }, received, socket } = await simulator();
  const write = outbound.writer();
  write({ kind: 'audio', responseId: 'a', segmentId: 1, pcm: Buffer.alloc(640, 1) });
  await once(socket, 'message');
  const stop = outbound.stopAtSegmentEnd('a');
  write({ kind: 'audio', responseId: 'a', segmentId: 1, pcm: Buffer.alloc(640, 2) });
  write({ kind: 'segment_end', responseId: 'a', segmentId: 1 });
  write({ kind: 'audio', responseId: 'a', segmentId: 2, pcm: Buffer.alloc(640, 3) });
  write({ kind: 'segment_end', responseId: 'a', segmentId: 2 });

  expect(await stop).toEqual({ boundary: 'segment_end', audioStarted: true, droppedMs: 20 });
  await vi.waitFor(() => expect(received).toEqual([Buffer.alloc(640, 1), Buffer.alloc(640, 2)]));
  expect(outbound.played('a', 2)).toBeUndefined();
});

it('neúplný rámec se k odběrateli nedostane a spojení se uzavře', async () => {
  const { media, socket } = await simulator();
  const listener = vi.fn();
  media.onAudio(listener);
  socket.send(Buffer.alloc(639));
  const [code] = await once(socket, 'close');
  expect(code).toBe(1003);
  expect(listener).not.toHaveBeenCalled();
  expect(media.signal.aborted).toBe(true);
});
