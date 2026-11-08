import { onlineManager } from '@tanstack/react-query';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { me } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, renderNative, tap, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { UnreachableScreen } from './UnreachableScreen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router/react-navigation', async () => (await import('@/testSupport/nativeMock')).navigationMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  await unmountAll();
  onlineManager.setOnline(true);
});

type Reply = { status: number; body?: unknown } | 'network';

const RETRY = 'Zkusit znovu';
const settle = () => act(async () => new Promise((resolve) => setTimeout(resolve, 0)));
const setOnline = async (online: boolean) => {
  await act(async () => onlineManager.setOnline(online));
  await settle();
};

/** Obrazovka u přihlášeného, jehož `/me` poprvé spadlo; další odpovědi dá `reply`. */
async function opened(reply: () => Reply | Promise<Reply>) {
  let first = true;
  const { server, services } = fakeServices(() => {
    if (!first) return reply();
    first = false;

    return 'network';
  });
  provideServices(services);
  await services.session.signedIn('t-1');
  server.requests.length = 0;
  const screen = await renderNative(<UnreachableScreen />);

  return { server, screen, session: services.session };
}

it('po připojení se sama zkusí znovu a přihlášený jde dál', async () => {
  const { server, session } = await opened(() => ({ status: 200, body: me }));
  await setOnline(false);
  expect(server.requests).toHaveLength(0);

  await setOnline(true);

  expect(server.requests.map(({ path }) => path)).toEqual(['/me']);
  expect(session.getState()).toEqual({ status: 'signedIn', me });
});

it('bez návratu signálu nic nezkouší', async () => {
  const { server } = await opened(() => 'network');

  await setOnline(false);
  await settle();

  expect(server.requests).toHaveLength(0);
});

it('během pokusu po připojení je „Zkusit znovu“ neaktivní a po neúspěchu zase jde', async () => {
  let release: (reply: Reply) => void = () => undefined;
  const { screen, server } = await opened(() => new Promise((resolve) => (release = resolve)));
  await setOnline(false);
  await setOnline(true);

  expect(buttonNamed(screen, RETRY)?.props.accessibilityState).toEqual({ disabled: true, busy: true });

  await act(async () => release('network'));
  await settle();

  expect(buttonNamed(screen, RETRY)?.props.accessibilityState).toEqual({ disabled: false, busy: false });
  expect(server.requests).toHaveLength(1);
});

it('signál, který se vrátí během ručního pokusu, spustí další: ten rozběhlý mohl selhat ještě bez signálu', async () => {
  const waiting: ((reply: Reply) => void)[] = [];
  const { screen, server, session } = await opened(() => new Promise((resolve) => waiting.push(resolve)));
  await setOnline(false);
  await tap(buttonNamed(screen, RETRY));
  await settle();
  expect(server.requests).toHaveLength(1);

  await setOnline(true);
  expect(server.requests).toHaveLength(1);

  await act(async () => waiting.shift()?.('network'));
  await settle();
  expect(server.requests).toHaveLength(2);

  await act(async () => waiting.shift()?.({ status: 200, body: me }));
  await settle();

  expect(session.getState()).toEqual({ status: 'signedIn', me });
  expect(server.requests).toHaveLength(2);
});
