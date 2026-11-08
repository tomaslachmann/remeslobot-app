import { act } from 'react';
import { beforeEach, expect, it, vi } from 'vitest';
import RootLayout from '@/app/_layout';
import { Session } from '@/session/Session';
import { fakeServer, me, memoryStore } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { byType, renderNative } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { BiometricLock, type BiometricKind, type Biometrics } from './BiometricLock';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);
vi.mock('@/connectivity/offlineBar/OfflineBar', () => ({ OfflineBar: () => null }));
vi.mock('@/query/AppQueryProvider', () => ({ AppQueryProvider: ({ children }: { children: unknown }) => children }));

const faceId: Biometrics = { availableKind: async () => 'faceId', authenticate: async () => 'success' };
const signedInToken = { 'session.token': 't-1' };

const settle = () => act(async () => new Promise<void>((resolve) => setTimeout(resolve, 0)));

function provide(stored: Record<string, string>, biometrics: Biometrics) {
  const server = fakeServer(() => ({ status: 200, body: me }));
  const store = memoryStore(stored);
  const session = new Session(store, server.api);
  const { services } = fakeServices(() => ({ status: 200, body: me }));
  provideServices({ ...services, session, api: server.api, biometricLock: new BiometricLock(store, biometrics, session) });
}

async function launched() {
  const screen = await renderNative(<RootLayout />);
  await settle();

  return screen;
}

type Rendered = Awaited<ReturnType<typeof launched>>;

const openRoutes = (screen: Rendered) =>
  byType(screen, 'StackProtected')
    .filter((guarded) => guarded.props.guard === true)
    .flatMap((guarded) => byType(guarded, 'StackScreen').map((route) => route.props.name as string));

beforeEach(() => {
  resetNativeSystem();
  vi.stubGlobal('__DEV__', true);
});

it('se zapnutou biometrikou je dostupné jen odemknutí, ani Storybook bránu neobejde', async () => {
  provide({ ...signedInToken, 'biometric.unlock': 'enabled' }, faceId);

  expect(openRoutes(await launched())).toEqual(['biometric-unlock']);
  expect(nativeSystem.splashHides).toBeGreaterThan(0);
});

it('po přihlášení bez volby je dostupná jen nabídka', async () => {
  provide(signedInToken, faceId);

  expect(openRoutes(await launched())).toEqual(['biometric-offer']);
});

it('po odmítnutí nabídky je dostupná běžná aplikace', async () => {
  provide({ ...signedInToken, 'biometric.unlock': 'declined' }, faceId);

  expect(openRoutes(await launched())).toEqual(['(app)', 'storybook']);
});

it('bez přihlášení je dostupné přihlášení', async () => {
  provide({}, faceId);

  expect(openRoutes(await launched())).toEqual(['(auth)', 'storybook']);
});

it('dokud se biometrika zjišťuje, splash screen zůstane a aplikace se neotevře', async () => {
  let finish: (kind: BiometricKind) => void = () => undefined;
  provide({ ...signedInToken, 'biometric.unlock': 'enabled' }, { ...faceId, availableKind: () => new Promise((resolve) => (finish = resolve)) });

  const screen = await launched();
  expect(openRoutes(screen)).toEqual(['(auth)', 'storybook']);
  expect(nativeSystem.splashHides).toBe(0);

  await act(async () => finish('faceId'));
  await settle();
  expect(openRoutes(screen)).toEqual(['biometric-unlock']);
  expect(nativeSystem.splashHides).toBeGreaterThan(0);
});
