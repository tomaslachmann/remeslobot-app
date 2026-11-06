import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { conversationSocket, FIRST_RETRY_MS, LONGEST_RETRY_MS, type SocketLike } from './conversationSocket';

const fakeSocket = (): SocketLike & { closes: number } => {
  const socket = {
    onopen: null,
    onmessage: null,
    onclose: null,
    closes: 0,
    close: () => {
      socket.closes++;
    },
  } as SocketLike & { closes: number };

  return socket;
};

const harness = (token: string | null = 'secret') => {
  const sockets: ReturnType<typeof fakeSocket>[] = [];
  const opened: { url: string; headers: { Authorization: string } }[] = [];
  const listener = { onMessage: vi.fn(), onOpen: vi.fn(), onClose: vi.fn() };
  const open = conversationSocket({
    url: 'ws://gateway',
    token: () => token,
    open: (url, headers) => {
      opened.push({ url, headers });
      const socket = fakeSocket();
      sockets.push(socket);

      return socket;
    },
  });

  return { sockets, opened, listener, close: open('firma/1', listener) };
};

beforeEach(() => {
  vi.useFakeTimers();
});
afterEach(() => {
  vi.useRealTimers();
});

it('token jde v hlavičce a ne v adrese', () => {
  const { opened } = harness();

  expect(opened).toEqual([{ url: 'ws://gateway/conversation/firma%2F1', headers: { Authorization: 'Bearer secret' } }]);
});

it('bez tokenu se nepřipojí', () => {
  expect(harness(null).opened).toEqual([]);
});

it('předá zprávu a přeskočí poškozená data', () => {
  const { sockets, listener } = harness();

  sockets[0]?.onmessage?.({ data: '{"type":"entry_added","seq":3}' });
  sockets[0]?.onmessage?.({ data: 'není json' });
  sockets[0]?.onmessage?.({ data: '42' });
  sockets[0]?.onmessage?.({ data: new ArrayBuffer(1) });

  expect(listener.onMessage.mock.calls).toEqual([[{ type: 'entry_added', seq: 3 }]]);
});

it('po pádu se obnoví s rostoucím čekáním a otevření čekání vrátí na začátek', () => {
  const { sockets, opened, listener } = harness();

  sockets[0]?.onclose?.();
  vi.advanceTimersByTime(FIRST_RETRY_MS - 1);
  expect(opened).toHaveLength(1);
  vi.advanceTimersByTime(1);
  expect(opened).toHaveLength(2);

  sockets[1]?.onclose?.();
  vi.advanceTimersByTime(FIRST_RETRY_MS);
  expect(opened).toHaveLength(2);
  vi.advanceTimersByTime(FIRST_RETRY_MS);
  expect(opened).toHaveLength(3);

  sockets[2]?.onopen?.();
  expect(listener.onOpen).toHaveBeenCalledTimes(1);
  sockets[2]?.onclose?.();
  vi.advanceTimersByTime(FIRST_RETRY_MS);
  expect(opened).toHaveLength(4);
});

it('čekání nepřekročí strop', () => {
  const { sockets, opened } = harness();

  for (let round = 0; round < 10; round++) {
    sockets.at(-1)?.onclose?.();
    vi.advanceTimersByTime(LONGEST_RETRY_MS);
    expect(opened).toHaveLength(round + 2);
  }
});

it('zavření zruší čekající pokus a spojení se neobnoví', () => {
  const { sockets, opened, close } = harness();

  sockets[0]?.onclose?.();
  close();
  vi.advanceTimersByTime(LONGEST_RETRY_MS);
  expect(opened).toHaveLength(1);
  expect(sockets[0]?.closes).toBe(1);

  sockets[0]?.onclose?.();
  vi.advanceTimersByTime(LONGEST_RETRY_MS);
  expect(opened).toHaveLength(1);
});

it('když gateway spojení odmítne, dokola se nepřipojuje', () => {
  const { sockets, opened } = harness();

  sockets[0]?.onclose?.({ code: 1008 });
  vi.advanceTimersByTime(LONGEST_RETRY_MS);

  expect(opened).toHaveLength(1);
});

it('pád i odmítnutí spojení ohlásí, vlastní zavření ne', () => {
  const { sockets, listener, close } = harness();

  sockets[0]?.onclose?.();
  expect(listener.onClose).toHaveBeenCalledTimes(1);
  vi.advanceTimersByTime(FIRST_RETRY_MS);
  sockets[1]?.onclose?.({ code: 1008 });
  expect(listener.onClose).toHaveBeenCalledTimes(2);

  close();
  sockets[1]?.onclose?.();
  expect(listener.onClose).toHaveBeenCalledTimes(2);
});
