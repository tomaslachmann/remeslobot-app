import { once } from 'node:events';
import { createServer } from 'node:http';
import { connect as openSocket } from 'node:net';
import type { Duplex } from 'node:stream';
import { setTimeout as delay } from 'node:timers/promises';
import { afterEach, expect, it, vi } from 'vitest';
import { WebSocket, type ClientOptions } from 'ws';
import type { SpeechItem } from '../synthesis/phone/response.ts';
import type { Outbound } from './outbound.ts';
import { callResponse } from './response.ts';
import { attachCallMedia, type CallMedia } from './socket.ts';

const cleanups: (() => void)[] = [];
afterEach(() => {
  cleanups.splice(0).forEach((close) => close());
  vi.useRealTimers();
  vi.restoreAllMocks();
});

const frame = (value: number) => Buffer.alloc(640, value);
const voice = { voice: 'Hlas', language: 'cs-CZ', model: 'test' };

/** Syntetická nahrávka: tón s danou výškou, v každém rámci jiný obsah. */
function recording(frames: number, hz: number) {
  const pcm = Buffer.alloc(frames * 640);
  for (let i = 0; i < pcm.length / 2; i++) pcm.writeInt16LE(Math.round(8_000 * Math.sin((2 * Math.PI * hz * i) / 16_000)), i * 2);
  return pcm;
}

function writer(outbound: Outbound, id: string) {
  const { write } = outbound.writer(id);
  return (segmentId: number, ...frames: (Buffer | 'end')[]) => {
    for (const value of frames) {
      const item: SpeechItem = value === 'end' ? { kind: 'segment_end', responseId: id, segmentId } : { kind: 'audio', responseId: id, segmentId, pcm: value };
      write(item);
    }
  };
}

async function startServer(heartbeatMs?: number) {
  const server = createServer();
  const upgraded: Duplex[] = [];
  server.on('upgrade', (_, socket) => upgraded.push(socket));
  const reserve = attachCallMedia(server, heartbeatMs);
  server.listen(0, '127.0.0.1');
  await once(server, 'listening');
  cleanups.push(() => server.close());
  const address = server.address();
  if (!address || typeof address === 'string') throw new Error('Chybí port.');
  const { port } = address;
  const open = (path: string, options?: ClientOptions) => {
    const ws = new WebSocket(`ws://127.0.0.1:${port}${path}`, options);
    cleanups.push(() => ws.terminate());
    return ws;
  };
  /** Simulátor operátora přehrává nahrávku po 20 ms a zachytí zvuk i textové povely zpět. */
  const call = async (setup: (media: CallMedia) => void | Promise<void> = () => {}, options?: ClientOptions) => {
    const received: (Buffer | string)[] = [];
    let media!: CallMedia;
    const path = reserve((value) => {
      media = value;
      return setup(value);
    });
    const socket = open(path, options);
    socket.on('message', (data, binary) => received.push(binary ? data as Buffer : data.toString()));
    await once(socket, 'open');
    const replay = async (pcm: Buffer) => {
      socket.send('{"event":"websocket:connected"}');
      for (let offset = 0; offset < pcm.length; offset += 640) {
        socket.send(pcm.subarray(offset, offset + 640));
        await delay(20);
      }
    };
    return { path, media, received, socket, replay, wire: upgraded.at(-1)! };
  };
  return { port, reserve, open, call };
}

async function refused(ws: WebSocket) {
  const [error] = await once(ws, 'error');
  expect(error.message).toContain('403');
}

it('jen jeden hovor s platnou cestou, zvuk dostávají jen přihlášení odběratelé', async () => {
  const { open, call } = await startServer();
  const connect = vi.fn();
  const { path, media, replay, socket } = await call(connect);
  for (const route of ['/media/', '/media/neplatny', path]) await refused(open(route));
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
  expect(listen.mock.calls).toEqual([[frame(3)], [frame(3)]]);
});

it('nepoužitá cesta po 60 vteřinách propadne', async () => {
  const { reserve, open } = await startServer();
  const connect = vi.fn();
  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
  const expired = reserve(connect);
  vi.advanceTimersByTime(1);
  const valid = reserve(connect);
  vi.advanceTimersByTime(59_999);
  vi.useRealTimers();

  await refused(open(expired));
  expect(connect).not.toHaveBeenCalled();
  await once(open(valid), 'open');
  expect(connect).toHaveBeenCalledTimes(1);
});

it('klient bez tokenu, který spojení hned shodí, službu neohrozí', async () => {
  const output = vi.spyOn(console, 'log').mockImplementation(() => {});
  const crash = vi.fn();
  process.on('uncaughtException', crash);
  cleanups.push(() => process.off('uncaughtException', crash));
  const { port, call } = await startServer();
  for (let i = 0; i < 200; i++) {
    const socket = openSocket(port, '127.0.0.1');
    socket.on('error', () => {});
    await once(socket, 'connect');
    socket.write('GET /media/tajna HTTP/1.1\r\nHost: x\r\nConnection: Upgrade\r\nUpgrade: websocket\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n\r\n');
    // Různá zpoždění, aby RST zastihl server před zápisem odpovědi i při něm.
    if (i % 2) await new Promise(setImmediate);
    socket.resetAndDestroy();
  }
  await delay(50);
  expect(crash).not.toHaveBeenCalled();
  const { socket } = await call();
  expect(socket.readyState).toBe(WebSocket.OPEN);
  expect(output.mock.calls.join('\n')).not.toContain('tajna');
});

it('dva souběžné hovory si nevymění zvuk ani přerušení', async () => {
  const { call } = await startServer();
  const heard: Record<'a' | 'b', Buffer[]> = { a: [], b: [] };
  const a = await call(({ onAudio }) => { onAudio((pcm) => { heard.a.push(pcm); }); });
  const b = await call(({ onAudio }) => { onAudio((pcm) => { heard.b.push(pcm); }); });
  const sent = { a: recording(10, 220), b: recording(10, 440) };
  writer(a.media.outbound, 'x')(1, frame(1), 'end');
  writer(b.media.outbound, 'x')(1, frame(2), 'end');
  await Promise.all([a.replay(sent.a), b.replay(sent.b)]);
  await vi.waitFor(() => expect([heard.a.length, heard.b.length]).toEqual([10, 10]));
  expect(Buffer.concat(heard.a)).toEqual(sent.a);
  expect(Buffer.concat(heard.b)).toEqual(sent.b);

  a.media.outbound.clear();
  await vi.waitFor(() => expect(a.received).toEqual([frame(1), '{"action":"clear"}']));
  expect(b.received).toEqual([frame(2)]);
  a.socket.close();
  await vi.waitFor(() => expect(a.media.signal.aborted).toBe(true));
  expect(b.media.signal.aborted).toBe(false);
});

it.each([
  ['odběratel', async ({ onAudio }: CallMedia) => { onAudio(() => { throw new Error('tajné'); }); }],
  ['asynchronní odběratel', async ({ onAudio }: CallMedia) => { onAudio(async () => { throw new Error('tajné'); }); }],
  ['odběratel odeslaného zvuku', ({ onSent, outbound }: CallMedia) => {
    onSent(() => { throw new Error('tajné'); });
    outbound.writer('a').write({ kind: 'audio', responseId: 'a', segmentId: 1, pcm: frame(1) });
  }],
  ['připojení', () => { throw new Error('tajné'); }],
  ['asynchronní připojení', async () => { throw new Error('tajné'); }],
])('selže-li %s, skončí jen jeho hovor', async (_, setup) => {
  const output = vi.spyOn(console, 'log').mockImplementation(() => {});
  const { call } = await startServer();
  const other = await call();
  const failing = await call(setup);
  const closed = once(failing.socket, 'close');
  failing.socket.send(frame(1));
  const [code] = await closed;
  expect(code).toBe(1011);
  expect(failing.media.signal.aborted).toBe(true);
  expect(other.media.signal.aborted).toBe(false);
  expect(other.socket.readyState).toBe(WebSocket.OPEN);
  expect(output.mock.calls).toEqual([[expect.stringContaining('"event":"call_media_failed"')]]);
  expect(output.mock.calls.join()).not.toContain('tajné');
});

it('skočení do řeči po celé větě vyprázdní frontu i pro pozdní rámce', async () => {
  const { media: { outbound }, received, socket } = await (await startServer()).call();
  const response = callResponse(outbound, 'a', async function* ({ text }) {
    yield Buffer.alloc(text === 'První.' ? 960 : 960 * 50, 1);
  }, { speech: vi.fn() }, voice);
  await response.write('První.');
  await response.write('Druhá.');
  await response.end();
  await vi.waitFor(() => expect(received.length).toBeGreaterThan(1));
  outbound.clear();
  writer(outbound, 'a')(3, frame(3));
  await vi.waitFor(() => expect(received.at(-1)).toBe('{"action":"clear"}'));
  const count = received.length;
  await delay(60);
  expect(received).toHaveLength(count);
  expect(outbound.played('a', 1)).toBe('response');
  expect(outbound.played('a', 2)).toBeUndefined();
  expect(socket.readyState).toBe(WebSocket.OPEN);
});

it('zavěšení volajícího zruší rozběhnutou syntézu', async () => {
  const { media, socket } = await (await startServer()).call();
  const synthesis = vi.fn<(signal: AbortSignal) => void>();
  const response = callResponse(media.outbound, 'a', async function* ({ signal }) {
    synthesis(signal);
    yield Buffer.alloc(960);
    await once(signal, 'abort');
  }, { speech: vi.fn() }, voice);
  void response.write('Věta.');
  await vi.waitFor(() => expect(synthesis).toHaveBeenCalled());

  socket.close();
  await vi.waitFor(() => expect(synthesis.mock.lastCall![0].aborted).toBe(true));
});

it('oprava přes WebSocket dohraje otevřený úsek a další větu zahodí bez clear', async () => {
  const { media: { outbound }, received, socket } = await (await startServer()).call();
  const write = writer(outbound, 'a');
  write(1, frame(1));
  await once(socket, 'message');
  const stop = outbound.stopAtSegmentEnd('a');
  write(1, frame(2), 'end');
  write(2, frame(3), 'end');

  expect(await stop).toEqual({ boundary: 'segment_end', audioStarted: true, droppedMs: 0 });
  await vi.waitFor(() => expect(received).toEqual([frame(1), frame(2)]));
  expect(outbound.played('a', 2)).toBeUndefined();
});

it('neúplný rámec se k odběrateli nedostane a spojení se uzavře', async () => {
  const { media, socket } = await (await startServer()).call();
  const listener = vi.fn();
  media.onAudio(listener);
  socket.send(Buffer.alloc(639));
  const [code] = await once(socket, 'close');
  expect(code).toBe(1003);
  expect(listener).not.toHaveBeenCalled();
  expect(media.signal.aborted).toBe(true);
});

it('stojící linka nehlásí dohrání a po půl vteřině zvuku hovor ukončí', async () => {
  const output = vi.spyOn(console, 'log').mockImplementation(() => {});
  const { media, received, wire } = await (await startServer()).call();
  const write = writer(media.outbound, 'a');
  wire.cork();
  write(1, frame(1), 'end');
  await delay(100);
  expect(media.outbound.played('a', 1)).toBeUndefined();
  wire.uncork();
  await vi.waitFor(() => expect(media.outbound.played('a', 1)).toBe('response'));
  expect(received).toEqual([frame(1)]);

  wire.cork();
  write(2, ...Array.from({ length: 100 }, () => frame(2)), 'end');
  await vi.waitFor(() => expect(media.signal.aborted).toBe(true), { timeout: 1_500 });
  expect(media.outbound.played('a', 2)).toBeUndefined();
  expect(output.mock.calls.join()).toContain('"event":"call_media_stalled"');
});

it('hovor, který neodpovídá na ping, skončí, živý zůstane', async () => {
  const { call } = await startServer(200);
  const alive = await call();
  const dead = await call(undefined, { autoPong: false });
  await vi.waitFor(() => expect(dead.media.signal.aborted).toBe(true), { timeout: 2_000 });
  await delay(300);
  expect(alive.media.signal.aborted).toBe(false);
});

it('ukončení hovoru zruší syntézu a odběratele hned, i když linka zavření nepotvrdí', async () => {
  const { media, socket } = await (await startServer()).call();
  const synthesis = vi.fn<(signal: AbortSignal) => void>();
  const response = callResponse(media.outbound, 'a', async function* ({ signal }) {
    synthesis(signal);
    yield Buffer.alloc(960);
    await once(signal, 'abort');
  }, { speech: vi.fn() }, voice);
  void response.write('Věta.');
  await vi.waitFor(() => expect(synthesis).toHaveBeenCalled());
  const listener = vi.fn();
  media.onAudio(listener);
  socket.pause();
  socket.send(frame(1));

  media.close();
  expect(synthesis.mock.lastCall![0].aborted).toBe(true);
  expect(media.signal.aborted).toBe(true);
  await delay(50);
  expect(listener).not.toHaveBeenCalled();
});
