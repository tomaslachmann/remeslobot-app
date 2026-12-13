import type { Room } from '@/room/history/roomSource';
import { onlineManager } from '@tanstack/react-query';
import { act } from 'react';
import { afterEach, expect, it, vi } from 'vitest';
import { byLabel, tap, textsOf } from '@/testSupport/renderNative';
import { openRoom as open, room, settle, setUpRoomScreen } from '@/testSupport/roomScreen';
import { keyOf, queued, sendButton as send, serveWriting as serve, type, typed, undoButton, undoneOf, writeAndSend, writes } from '@/testSupport/roomWriting';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

setUpRoomScreen();
afterEach(() => onlineManager.setOnline(true));

const signOff = 'Jan Hájek, Hájek podlahy';
const first = { ...room, sign_off: signOff };

it('první zpráva: podpis je vidět pod polem a čtečka ho řekne jako součást zprávy', async () => {
  serve({ shownRoom: first });
  const screen = await open();

  expect(textsOf(screen)).toContain(signOff);
  expect(byLabel(screen, `Podpis zprávy: ${signOff}`)).toBeDefined();
  expect(typed(screen)).toBe('');
});

it('odešle text, prázdný řádek a podpis; po obnovení místnosti podpis zmizí a druhá zpráva ho nemá', async () => {
  let current: Room = first;
  const server = serve({ shownRoom: () => current });
  const screen = await open();

  current = room;
  await writeAndSend(screen, 'Dobrý den, ozvu se zítra.');
  await writeAndSend(screen, 'Ještě jedna věc.');

  expect(writes(server).map((request) => request.body)).toEqual([
    { text: `Dobrý den, ozvu se zítra.\n\n${signOff}`, channel: 'sms' },
    { text: 'Ještě jedna věc.', channel: 'sms' },
  ]);
  expect(textsOf(screen)).not.toContain(signOff);
});

it('samotný podpis bez textu se neodešle', async () => {
  const server = serve({ shownRoom: first });
  const screen = await open();

  await type(screen, '  ');
  expect(send(screen)?.props.disabled).toBe(true);
  await tap(send(screen));
  await settle();

  expect(writes(server)).toHaveLength(0);
});

it('řemeslník, který se podepsal sám stejným řetězcem na konci, podpis podruhé nedostane', async () => {
  const server = serve({ shownRoom: first });
  const screen = await open();

  await type(screen, `Ozvu se zítra.\n${signOff}`);
  expect(textsOf(screen)).not.toContain(signOff);
  await tap(send(screen));
  await settle();

  expect(writes(server).map((request) => request.body)).toEqual([{ text: `Ozvu se zítra.\n${signOff}`, channel: 'sms' }]);
});

it('místnost bez podpisu: nic navíc, text odejde beze změny', async () => {
  const server = serve();
  const screen = await open();

  expect(byLabel(screen, `Podpis zprávy: ${signOff}`)).toBeUndefined();
  await writeAndSend(screen, 'Budu tam v 8.');

  expect(writes(server).map((request) => request.body)).toEqual([{ text: 'Budu tam v 8.', channel: 'sms' }]);
});

it('opakování po nejisté chybě pošle stejné tělo a klíč, i když místnost podpis mezitím přestala vracet', async () => {
  let current: Room = first;
  const replies: ('network' | { status: number; body: unknown })[] = ['network', { status: 201, body: queued(`Ozvu se.\n\n${signOff}`) }];
  const server = serve({ shownRoom: () => current, write: () => replies.shift() ?? 'network' });
  const screen = await open();

  await writeAndSend(screen, 'Ozvu se.');
  current = room;
  await act(async () => onlineManager.setOnline(false));
  await act(async () => onlineManager.setOnline(true));
  await settle();
  expect(textsOf(screen)).not.toContain(signOff);
  await tap(send(screen));
  await settle();

  const bodies = writes(server).map((request) => request.body);
  expect(bodies).toEqual([{ text: `Ozvu se.\n\n${signOff}`, channel: 'sms' }, { text: `Ozvu se.\n\n${signOff}`, channel: 'sms' }]);
  expect(keyOf(writes(server)[1])).toBe(keyOf(writes(server)[0]));
});

it('druhá zpráva hned po první podpis nedostane, ani když místnost podpis stále vrací (pomalé nebo selhané obnovení)', async () => {
  const server = serve({ shownRoom: first });
  const screen = await open();

  await writeAndSend(screen, 'První.');
  expect(textsOf(screen)).not.toContain(signOff);
  await writeAndSend(screen, 'Druhá.');

  expect(writes(server).map((request) => request.body)).toEqual([{ text: `První.\n\n${signOff}`, channel: 'sms' }, { text: 'Druhá.', channel: 'sms' }]);
});

const sentBody = `Ozvu se.\n\n${signOff}`;
const servingUndo = () => serve({ shownRoom: first, undo: () => undoneOf({ ...queued(sentBody), id: 'm1' }) });

it('vrácená zpráva do prázdného pole: text bez podpisu, podpis zase pod polem', async () => {
  servingUndo();
  const screen = await open();
  await writeAndSend(screen, 'Ozvu se.');
  expect(textsOf(screen)).not.toContain(signOff);

  await tap(undoButton(screen));
  await settle();

  expect(typed(screen)).toBe('Ozvu se.');
  expect(textsOf(screen)).toContain(signOff);
});

it('vrácená zpráva do rozepsaného pole: podpis neskončí uprostřed a odejde jednou na konci', async () => {
  const server = servingUndo();
  const screen = await open();
  await writeAndSend(screen, 'Ozvu se.');
  await type(screen, 'Rozepsáno.');

  await tap(undoButton(screen));
  await settle();
  expect(typed(screen)).toBe('Ozvu se.\nRozepsáno.');
  await tap(send(screen));
  await settle();

  expect(writes(server).at(-1)?.body).toEqual({ text: `Ozvu se.\nRozepsáno.\n\n${signOff}`, channel: 'sms' });
});
