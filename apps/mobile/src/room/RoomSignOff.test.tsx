import type { Room } from '@/room/history/roomSource';
import { expect, it, vi } from 'vitest';
import { byLabel, tap, textsOf } from '@/testSupport/renderNative';
import { openRoom as open, room, settle, setUpRoomScreen } from '@/testSupport/roomScreen';
import { sendButton as send, serveWriting as serve, type, typed, writeAndSend, writes } from '@/testSupport/roomWriting';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

setUpRoomScreen();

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
