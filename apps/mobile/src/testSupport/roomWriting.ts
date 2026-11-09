import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import type { Room, RoomMessage } from '@/room/history/roomSource';
import type { Recorded } from './fakeServer';
import { fakeServices } from './fakeServices';
import { buttonNamed, byType, tap } from './renderNative';
import { company, history as shownHistory, layOut, message, room, roomId, settle } from './roomScreen';
import { provideServices } from './servicesMock';

/** Harness psaní do místnosti (#184) nad falešným serverem; `vi.mock` si nastaví testy samy. */

export type Reply = { status: number; body?: unknown } | 'network';
type Answer = (request: Recorded) => Reply | Promise<Reply>;

const base = `/companies/${company}/rooms/${roomId}`;
export const undoPath = (id: string) => `${base}/messages/${id}/undo`;
export const keyOf = (request: Recorded | undefined) => request?.headers.get('Idempotency-Key');

/** Odeslaná zpráva z odpovědi 201: čeká minutu na vrácení. */
export function queued(text: string, channel = 'sms'): RoomMessage {
  return { ...message('tradesman', channel, text, [4, 16, 0]), status: 'queued', undo_until: new Date(Date.now() + 60_000).toISOString() };
}

export const undoneOf = (shown: RoomMessage) => ({ status: 200, body: { ...shown, status: 'undone', undo_until: null } });

/** Historie s jedinou zprávou `shown`. */
export const listOf = (...shown: RoomMessage[]) => () => ({ status: 200, body: { messages: shown } });

type Options = { write?: Answer; undo?: Answer; list?: Answer; shownRoom?: Room | (() => Room); retryInterruptedWrites?: boolean };

/** Server místnosti se zápisem: `write` je POST zprávy, `undo` vrácení, `list` historie, `shownRoom` hlavička. */
export function serveWriting({ write = (request) => ({ status: 201, body: queued((request.body as { text: string }).text) }), undo = () => ({ status: 404 }), list = () => ({ status: 200, body: { messages: shownHistory } }), shownRoom = room, retryInterruptedWrites = false }: Options = {}) {
  const { server, services } = fakeServices((request) => {
    if (request.path.endsWith('/undo')) return undo(request);
    if (request.path === `${base}/messages`) return request.method === 'POST' ? write(request) : list(request);

    return { status: 200, body: typeof shownRoom === 'function' ? shownRoom() : shownRoom };
  }, { retryInterruptedWrites });
  provideServices(services);

  return server;
}

type Server = ReturnType<typeof serveWriting>;
export const writes = (server: Server) => server.requests.filter((request) => request.method === 'POST' && request.path === `${base}/messages`);
export const undos = (server: Server) => server.requests.filter((request) => request.path.endsWith('/undo'));

export const field = (screen: TestInstance) => byType(screen, 'TextInput')[0];
export const typed = (screen: TestInstance) => field(screen)?.props.value;
export const sendButton = (screen: TestInstance) => buttonNamed(screen, 'Odeslat');
export const undoButton = (screen: TestInstance) => buttonNamed(screen, 'Vrátit');

export async function type(screen: TestInstance, text: string) {
  await act(async () => field(screen)?.props.onChangeText(text));
}

/** Napíše text a odešle ho, počká na odpověď a překreslení. */
export async function writeAndSend(screen: TestInstance, text: string) {
  await type(screen, text);
  await tap(sendButton(screen));
  await settle();
  await layOut(screen);
}
