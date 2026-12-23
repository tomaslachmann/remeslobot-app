import { act } from 'react';
import { QueryClientProvider } from '@tanstack/react-query';
import type { TestInstance } from 'test-renderer';
import { expect, it, vi } from 'vitest';
import { createQueryClient } from '@/query/createQueryClient';
import type { Recorded } from '@/testSupport/fakeServer';
import { keyboardDidHide, keyboardDidShow } from '@/testSupport/nativeMock';
import { fakeServices } from '@/testSupport/fakeServices';
import { byType, renderNative, tap, textsOf, visibleToReaderOf } from '@/testSupport/renderNative';
import { company, history, later, layOut, openRoom, room, roomId, setUpRoomScreen, settle } from '@/testSupport/roomScreen';
import { provideServices } from '@/testSupport/servicesMock';
import type { Room } from './history/roomSource';
import { RoomScreen } from './RoomScreen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

setUpRoomScreen();

const LABEL = 'Mluvím jen já';
const NOTE = 'Se zákazníkem a jeho kontaktními osobami tady mluvíš jen ty. Bára jim jen řekne, že se ozveš, a odpověď ti připraví ke schválení.';
const OFFLINE = 'Nepodařilo se spojit se serverem. Zkus to znovu.';
const MODE_PATH = `/companies/${company}/rooms/${roomId}/reply-mode`;

type Reply = { status: number; body?: unknown } | 'network';

/** Server místnosti s režimem: přepnutí odpoví `change`; bez něj nebo s `null` režim uloží a vrátí místnost, hlavička ho pak nese. */
function serveMode(start: Room['reply_mode'] = 'normal', change?: (request: Recorded) => Reply | null | Promise<Reply | null>) {
  let mode = start;
  const { server, services } = fakeServices(async (request) => {
    if (request.path.endsWith('/messages')) return { status: 200, body: { messages: history } };
    if (request.path !== MODE_PATH) return { status: 200, body: { ...room, reply_mode: mode } };
    const reply = change ? await change(request) : null;
    if (reply !== null) return reply;
    mode = (request.body as { reply_mode: Room['reply_mode'] }).reply_mode;

    return { status: 200, body: { ...room, reply_mode: mode } };
  });
  provideServices(services);
  const changes = () => server.requests.filter((request) => request.method === 'PUT' && request.path === MODE_PATH);

  return { changes, keys: () => changes().map((request) => request.headers.get('Idempotency-Key')), reads: () => server.requests.filter((request) => request.method === 'GET' && request.path === `/companies/${company}/rooms/${roomId}`) };
}

const modeSwitch = (screen: TestInstance) => visibleToReaderOf(screen).find((node) => node.props.accessibilityRole === 'switch' && node.props.accessibilityLabel === LABEL);
const stateOf = (screen: TestInstance) => modeSwitch(screen)?.props.accessibilityState;

it('vypnutý režim je vidět jako vypnutý přepínač; ťuknutí ho na serveru zapne a místnost řekne, co to znamená', async () => {
  const server = serveMode('normal');
  const screen = await openRoom();

  expect(stateOf(screen)).toEqual({ checked: false, disabled: false });
  expect(modeSwitch(screen)?.props.accessibilityHint).toBe('Po zapnutí Bára zákazníkovi a jeho kontaktním osobám jen řekne, že se ozveš, a odpověď ti připraví ke schválení.');
  expect(textsOf(screen)).not.toContain(NOTE);

  await tap(modeSwitch(screen));
  await settle();

  expect(server.changes().map((request) => request.body)).toEqual([{ reply_mode: 'silent' }]);
  expect(server.keys()[0]).toBeTruthy();
  expect(stateOf(screen)).toEqual({ checked: true, disabled: false });
  expect(textsOf(screen)).toContain(NOTE);
});

it('zapnutý režim je vidět hned po otevření a ťuknutí ho vypne', async () => {
  const server = serveMode('silent');
  const screen = await openRoom();

  expect(stateOf(screen)).toEqual({ checked: true, disabled: false });
  expect(modeSwitch(screen)?.props.accessibilityHint).toBe('Po vypnutí Bára zákazníkovi a jeho kontaktním osobám zase odpovídá.');
  expect(textsOf(screen)).toContain(NOTE);

  await tap(modeSwitch(screen));
  await settle();

  expect(server.changes().map((request) => request.body)).toEqual([{ reply_mode: 'normal' }]);
  expect(stateOf(screen)).toEqual({ checked: false, disabled: false });
  expect(textsOf(screen)).not.toContain(NOTE);
});

it('během přepínání je přepínač neaktivní, čtečka řekne proč, druhé ťuknutí nic nepošle a stav se změní až s odpovědí', async () => {
  const answer = later<Reply | null>();
  const server = serveMode('normal', () => answer.promise);
  const screen = await openRoom();

  await tap(modeSwitch(screen));
  await tap(modeSwitch(screen));

  expect(stateOf(screen)).toEqual({ checked: false, disabled: true });
  expect(modeSwitch(screen)?.props.accessibilityHint).toBe('Přepínám, chvilku počkej.');
  expect(server.changes()).toHaveLength(1);

  answer.release({ status: 200, body: { ...room, reply_mode: 'silent' } });
  await settle();

  expect(stateOf(screen)).toEqual({ checked: true, disabled: false });
});

it('bez spojení režim zůstane, místnost řekne proč a další ťuknutí zkusí totéž se stejným klíčem', async () => {
  let online = false;
  const server = serveMode('normal', () => (online ? null : 'network'));
  const screen = await openRoom();

  await tap(modeSwitch(screen));
  await settle();

  expect(stateOf(screen)).toEqual({ checked: false, disabled: false });
  expect(textsOf(screen)).toContain(OFFLINE);
  expect(textsOf(screen)).not.toContain(NOTE);

  online = true;
  await tap(modeSwitch(screen));
  await settle();

  expect(server.changes().map((request) => request.body)).toEqual([{ reply_mode: 'silent' }, { reply_mode: 'silent' }]);
  expect(server.keys()[1]).toBe(server.keys()[0]);
  expect(stateOf(screen)).toEqual({ checked: true, disabled: false });
  expect(textsOf(screen)).not.toContain(OFFLINE);
});

it('odmítnutí serveru ukáže jeho větu, režim zůstane a další ťuknutí je nová akce s novým klíčem', async () => {
  const refused = 'Tahle místnost nemá člověka, režim tu nastavit nejde.';
  let refuse = true;
  const server = serveMode('normal', () => (refuse ? { status: 422, body: { code: 'room_without_person', message: refused } } : null));
  const screen = await openRoom();

  await tap(modeSwitch(screen));
  await settle();

  expect(textsOf(screen)).toContain(refused);
  expect(stateOf(screen)).toEqual({ checked: false, disabled: false });

  refuse = false;
  await tap(modeSwitch(screen));
  await settle();

  expect(server.keys()[1]).not.toBe(server.keys()[0]);
  expect(textsOf(screen)).not.toContain(refused);
  expect(stateOf(screen)).toEqual({ checked: true, disabled: false });
});

it('po přepnutí se místnost načte znovu a platí, co má server', async () => {
  const server = serveMode('normal');
  const screen = await openRoom();
  const before = server.reads().length;

  await tap(modeSwitch(screen));
  await settle();

  expect(server.reads().length).toBeGreaterThan(before);
  expect(stateOf(screen)).toEqual({ checked: true, disabled: false });
});

it('místnost bez člověka režim nemá a přepínač neukáže', async () => {
  serveMode(null);
  const screen = await openRoom();

  expect(modeSwitch(screen)).toBeUndefined();
  expect(textsOf(screen)).not.toContain(LABEL);
});

/** Místnost otevřená z trasy s `write` nebo bez něj. */
async function openFromRoute(writing: boolean) {
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <RoomScreen companyId={company} roomId={roomId} jobId={null} writing={writing} />
    </QueryClientProvider>,
  );
  await settle();
  await layOut(screen);

  return screen;
}

it.each([
  ['po „Napíšu sám“ z karty má pole pro zprávu hned kurzor', true],
  ['běžně otevřená místnost klávesnici sama nevytáhne', false],
])('%s', async (_case, writing) => {
  serveMode('normal');
  const screen = await openFromRoute(writing);

  expect(byType(screen, 'TextInput').map((input) => input.props.autoFocus)).toEqual([writing]);
});

it('po dobu psaní s klávesnicí se věta pod zapnutým přepínačem schová a přepínač zůstane; po zavření klávesnice je zpět', async () => {
  serveMode('silent');
  const screen = await openRoom();
  expect(textsOf(screen)).toContain(NOTE);

  await act(async () => keyboardDidShow());

  expect(textsOf(screen)).not.toContain(NOTE);
  expect(stateOf(screen)).toEqual({ checked: true, disabled: false });

  await act(async () => keyboardDidHide());

  expect(textsOf(screen)).toContain(NOTE);
});
