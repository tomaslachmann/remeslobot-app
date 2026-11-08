import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { expect, it, vi } from 'vitest';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { listGeometry, nativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, tap, textsOf } from '@/testSupport/renderNative';
import { company, heardMessages, later, layOut, message, openRoom as open, radio, room, roomId, settle, setUpRoomScreen, history as shownHistory } from '@/testSupport/roomScreen';
import { provideServices } from '@/testSupport/servicesMock';
import type { Room, RoomMessage } from './history/roomSource';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

setUpRoomScreen();

type Reply = { status: number; body?: unknown } | 'network';
type Answer = (request: Recorded) => Reply | Promise<Reply>;

const base = `/companies/${company}/rooms/${roomId}`;
const undoPath = (id: string) => `${base}/messages/${id}/undo`;
const keyOf = (request: Recorded) => request.headers.get('Idempotency-Key');

/** Odeslaná zpráva z odpovědi 201: čeká minutu na vrácení. */
function queued(text: string, channel = 'sms'): RoomMessage {
  return { ...message('tradesman', channel, text, [4, 16, 0]), status: 'queued', undo_until: new Date(Date.now() + 60_000).toISOString() };
}

/** Server místnosti se zápisem: `write` je POST zprávy, `undo` vrácení, `list` historie. */
function serve({ write = (request) => ({ status: 201, body: queued(String((request.body as { text: string }).text)) }), undo = () => ({ status: 404 }), list = () => ({ status: 200, body: { messages: shownHistory } }), shownRoom = room }: { write?: Answer; undo?: Answer; list?: Answer; shownRoom?: Room } = {}) {
  const { server, services } = fakeServices((request) => {
    if (request.path.endsWith('/undo')) return undo(request);
    if (request.path === `${base}/messages`) return request.method === 'POST' ? write(request) : list(request);

    return { status: 200, body: shownRoom };
  });
  provideServices(services);

  return server;
}

type Server = ReturnType<typeof serve>;
const writes = (server: Server) => server.requests.filter((request) => request.method === 'POST' && request.path === `${base}/messages`);
const undos = (server: Server) => server.requests.filter((request) => request.path.endsWith('/undo'));

const field = (screen: TestInstance) => byType(screen, 'TextInput')[0];
const typed = (screen: TestInstance) => field(screen)?.props.value;
const send = (screen: TestInstance) => buttonNamed(screen, 'Odeslat');
const undoButton = (screen: TestInstance) => buttonNamed(screen, 'Vrátit');

async function type(screen: TestInstance, text: string) {
  await act(async () => field(screen)?.props.onChangeText(text));
}

/** Napíše text a odešle ho, počká na odpověď a překreslení. */
async function writeAndSend(screen: TestInstance, text: string) {
  await type(screen, text);
  await tap(send(screen));
  await settle();
  await layOut(screen);
}

it('odešle text beze změny (i s mezerami) kanálem místnosti a pole se vyprázdní', async () => {
  const server = serve();
  const screen = await open();

  await writeAndSend(screen, '  Budu tam v 8,\nzvoním dvakrát. ');

  expect(writes(server).map((request) => request.body)).toEqual([{ text: '  Budu tam v 8,\nzvoním dvakrát. ', channel: 'sms' }]);
  expect(typed(screen)).toBe('');
  expect(heardMessages(screen).at(-1)).toContain('Čeká na odeslání');
  expect(textsOf(screen)).toContain('Odejde přesně takhle, pod tvým jménem, přes SMS. Minutu to půjde vrátit.');
});

it('prázdný text ani samé mezery odeslat nejde, tlačítko je vypnuté', async () => {
  const server = serve();
  const screen = await open();

  expect(send(screen)?.props.accessibilityState).toEqual({ disabled: true });
  await type(screen, '   \n ');
  expect(send(screen)?.props.disabled).toBe(true);
  await tap(send(screen));
  await settle();

  expect(writes(server)).toHaveLength(0);
});

it('dvojí klepnutí pošle zprávu jednou a během odesílání je tlačítko i pole vypnuté', async () => {
  const reply = later<Reply>();
  const server = serve({ write: () => reply.promise });
  const screen = await open();
  await type(screen, 'Budu tam v 8.');
  const button = send(screen);

  await act(async () => {
    button?.props.onPress();
    button?.props.onPress();
  });
  await settle();

  expect(writes(server)).toHaveLength(1);
  expect(send(screen)?.props.accessibilityState).toEqual({ disabled: true });
  expect(field(screen)?.props.editable).toBe(false);

  reply.release({ status: 201, body: queued('Budu tam v 8.') });
  await settle();
  expect(typed(screen)).toBe('');
  expect(field(screen)?.props.editable).toBe(true);
});

it('bez spojení text zůstane, uživatel chybu vidí a opakování nese stejný klíč', async () => {
  const replies: Reply[] = ['network', { status: 201, body: queued('Budu tam v 8.') }];
  const server = serve({ write: () => replies.shift() ?? 'network' });
  const screen = await open();

  await writeAndSend(screen, 'Budu tam v 8.');

  expect(typed(screen)).toBe('Budu tam v 8.');
  expect(textsOf(screen)).toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');
  expect(nativeSystem.announcements).toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');

  await tap(send(screen));
  await settle();

  const [first, second] = writes(server);
  expect(second).toBeDefined();
  expect(keyOf(second as Recorded)).toBe(keyOf(first as Recorded));
  expect(typed(screen)).toBe('');
  expect(textsOf(screen)).not.toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');
});

it('opakování po výpadku, které server už provedl, zprávu v historii nezdvojí', async () => {
  const answer = queued('Budu tam v 8.');
  const replies: Reply[] = ['network', { status: 201, body: answer }, { status: 201, body: answer }];
  serve({ write: () => replies.shift() ?? 'network' });
  const screen = await open();

  await writeAndSend(screen, 'Budu tam v 8.');
  await tap(send(screen));
  await settle();
  await type(screen, 'Budu tam v 8.');
  await tap(send(screen));
  await settle();

  expect(heardMessages(screen).filter((heard) => heard.includes('Budu tam v 8.'))).toHaveLength(1);
});

it('změna textu po výpadku je nová akce s novým klíčem', async () => {
  const replies: Reply[] = ['network', { status: 201, body: queued('Budu tam v 9.') }];
  const server = serve({ write: () => replies.shift() ?? 'network' });
  const screen = await open();

  await writeAndSend(screen, 'Budu tam v 8.');
  await writeAndSend(screen, 'Budu tam v 9.');

  const [first, second] = writes(server);
  expect(keyOf(second as Recorded)).not.toBe(keyOf(first as Recorded));
});

it('odmítnutí serveru ukáže jeho text, text zůstane a další pokus má nový klíč', async () => {
  const replies: Reply[] = [{ status: 422, body: { code: 'unreachable_channel', message: 'Kanálem sms teď zprávu zákazníkovi doručit nejde.' } }, { status: 201, body: queued('Budu tam v 8.') }];
  const server = serve({ write: () => replies.shift() ?? 'network' });
  const screen = await open();

  await writeAndSend(screen, 'Budu tam v 8.');

  expect(textsOf(screen)).toContain('Kanálem sms teď zprávu zákazníkovi doručit nejde.');
  expect(typed(screen)).toBe('Budu tam v 8.');

  await tap(send(screen));
  await settle();
  const [first, second] = writes(server);
  expect(keyOf(second as Recorded)).not.toBe(keyOf(first as Recorded));
});

it('výchozí je kanál, kudy zákazník psal naposledy, a volba jde do požadavku; jiné kanály než z API nenabídne', async () => {
  const server = serve({ shownRoom: { ...room, channels: ['sms', 'email', 'carrier-pigeon'], reply_channel: 'sms' } });
  const screen = await open();

  await tap(buttonNamed(screen, 'Kanál: SMS'));
  expect(radio(screen, 'SMS')?.props.accessibilityState).toEqual({ checked: true, disabled: false });
  expect(radio(screen, 'výloha')).toBeUndefined();
  expect(textsOf(screen)).not.toContain('carrier-pigeon');
  await tap(radio(screen, 'e-mail'));
  expect(radio(screen, 'e-mail')).toBeUndefined();
  expect(textsOf(screen)).toContain('Odejde přesně takhle, pod tvým jménem, e-mailem. Minutu to půjde vrátit.');

  await writeAndSend(screen, 'Pošlu nabídku.');

  expect(writes(server).map((request) => request.body)).toEqual([{ text: 'Pošlu nabídku.', channel: 'email' }]);
});

it('bez výchozího kanálu nic nepředvybere a odeslat jde až po volbě', async () => {
  const server = serve({ shownRoom: { ...room, channels: ['sms', 'email'], reply_channel: null } });
  const screen = await open();

  await type(screen, 'Dobrý den.');
  expect(send(screen)?.props.disabled).toBe(true);
  expect(textsOf(screen)).toContain('Vyber, kudy to má odejít.');
  await tap(send(screen));
  expect(writes(server)).toHaveLength(0);

  await tap(buttonNamed(screen, 'Vyber kanál'));
  await tap(radio(screen, 'SMS'));
  await tap(send(screen));
  await settle();

  expect(writes(server).map((request) => request.body)).toEqual([{ text: 'Dobrý den.', channel: 'sms' }]);
});

it('jediný kanál je jen popisek, přepínat není co', async () => {
  serve();
  const screen = await open();

  expect(textsOf(screen)).toContain('SMS');
  expect(buttonNamed(screen, 'Kanál: SMS')).toBeUndefined();
});

it.each([
  { person: room.person, line: 'Horákové teď nemám jak napsat, nemám na to kontakt.' },
  { person: null, line: 'Sem teď nemám jak napsat, nemám na to kontakt.' },
])('bez kanálu neodešle a řekne proč: $line', async ({ person, line }) => {
  serve({ shownRoom: { ...room, person, channels: [], reply_channel: null } });
  const screen = await open();

  expect(textsOf(screen)).toContain(line);
  expect(field(screen)).toBeUndefined();
  expect(send(screen)).toBeUndefined();
});

const waiting = () => queued('Zítra se ozvu.');

it('Vrátit je u čekající zprávy jen do undo_until ze serveru a po něm zmizí', async () => {
  vi.useFakeTimers({ toFake: ['Date', 'setInterval', 'clearInterval'] });
  vi.setSystemTime(new Date(2026, 10, 4, 16, 0));
  const shown = waiting();
  serve({ list: () => ({ status: 200, body: { messages: [shown] } }) });
  const screen = await open();

  expect(undoButton(screen)).toBeDefined();
  await act(async () => vi.advanceTimersByTime(59_000));
  expect(undoButton(screen)).toBeDefined();
  await act(async () => vi.advanceTimersByTime(2_000));
  expect(undoButton(screen)).toBeUndefined();
  expect(heardMessages(screen).at(-1)).toContain('Čeká na odeslání');
});

it('zpráva bez undo_until (výloha, odeslaná) Vrátit nemá', async () => {
  serve({ list: () => ({ status: 200, body: { messages: [message('tradesman', 'storefront', 'Dobrý den.', [4, 15, 0])] } }) });
  const screen = await open();

  expect(undoButton(screen)).toBeUndefined();
});

it('po Vrátit zpráva z historie zmizí a text se vrátí do pole; dvojí klepnutí vrátí jednou', async () => {
  const shown = waiting();
  const reply = later<Reply>();
  const server = serve({ list: () => ({ status: 200, body: { messages: [shown] } }), undo: () => reply.promise });
  const screen = await open();
  const button = undoButton(screen);

  await act(async () => {
    button?.props.onPress();
    button?.props.onPress();
  });
  await settle();
  expect(undos(server).map((request) => request.path)).toEqual([undoPath(shown.id)]);
  expect(undoButton(screen)?.props.accessibilityState).toEqual({ disabled: true, busy: true });

  reply.release({ status: 200, body: { ...shown, status: 'undone', undo_until: null } });
  await settle();

  expect(heardMessages(screen)).toEqual([]);
  expect(typed(screen)).toBe('Zítra se ozvu.');
});

it('rozepsaný text se vrácením nepřepíše', async () => {
  const shown = waiting();
  serve({ list: () => ({ status: 200, body: { messages: [shown] } }), undo: () => ({ status: 200, body: { ...shown, status: 'undone', undo_until: null } }) });
  const screen = await open();

  await type(screen, 'A ještě něco.');
  await tap(undoButton(screen));
  await settle();

  expect(typed(screen)).toBe('Zítra se ozvu.\nA ještě něco.');
});

it('když server vrácení odmítne, protože je pozdě, uživatel to vidí a zpráva zůstane bez Vrátit', async () => {
  const shown = waiting();
  let dispatched = false;
  serve({
    list: () => ({ status: 200, body: { messages: [dispatched ? { ...shown, status: 'dispatching', undo_until: null } : shown] } }),
    undo: () => {
      dispatched = true;

      return { status: 422, body: { code: 'already_dispatched', message: 'Zpráva už odešla nebo se odesílá, vrátit ji nejde.' } };
    },
  });
  const screen = await open();

  await tap(undoButton(screen));
  await settle();

  expect(textsOf(screen)).toContain('Zpráva už odešla nebo se odesílá, vrátit ji nejde.');
  expect(nativeSystem.announcements).toContain('Zpráva už odešla nebo se odesílá, vrátit ji nejde.');
  expect(heardMessages(screen)).toHaveLength(1);
  expect(undoButton(screen)).toBeUndefined();
  expect(typed(screen)).toBe('');
});

it('výpadek při vrácení zprávu nechá, Vrátit zůstane a opakování nese stejný klíč', async () => {
  const shown = waiting();
  const replies: Reply[] = ['network', { status: 200, body: { ...shown, status: 'undone', undo_until: null } }];
  const server = serve({ list: () => ({ status: 200, body: { messages: [shown] } }), undo: () => replies.shift() ?? 'network' });
  const screen = await open();

  await tap(undoButton(screen));
  await settle();

  expect(textsOf(screen)).toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');
  expect(heardMessages(screen)).toHaveLength(1);

  await tap(undoButton(screen));
  await settle();

  const [first, second] = undos(server);
  expect(keyOf(second as Recorded)).toBe(keyOf(first as Recorded));
  expect(heardMessages(screen)).toEqual([]);
});

it('otevřená klávesnice nechá toho, kdo stál dole, u nejnovější zprávy', async () => {
  serve();
  const screen = await open();
  const before = nativeSystem.scrollsToEnd;

  await act(async () => byType(screen, 'FlatList')[0]?.props.onLayout({ nativeEvent: { layout: { x: 0, y: 0, width: listGeometry.width, height: listGeometry.viewport - 300 } } }));

  expect(nativeSystem.scrollsToEnd).toBe(before + 1);
});

it('pole, Odeslat a Vrátit mají popisky pro čtečku', async () => {
  const shown = waiting();
  serve({ list: () => ({ status: 200, body: { messages: [shown] } }) });
  const screen = await open();

  expect(field(screen)?.props.accessibilityLabel).toBe('Napiš zprávu…');
  expect(send(screen)?.props.accessibilityRole).toBe('button');
  expect(undoButton(screen)?.props.accessibilityRole).toBe('button');
});
