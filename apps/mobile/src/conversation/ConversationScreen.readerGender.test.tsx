import type { components } from '@remeslobot/contracts';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { open, page, settle } from '@/testSupport/conversationScreen';
import { me } from '@/testSupport/fakeServer';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, textsOf, unmountAll } from '@/testSupport/renderNative';
import { offerCollision } from './proposals/stories/proposalSamples';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

type Gender = components['schemas']['AccountGender'];

/** Rozhovor se srážkou s už nabídnutým časem; čte ho přihlášený uživatel, jehož účet má rod `gender`. */
async function readBy(gender: Gender) {
  const opened = await open(
    (request) => (request.path === '/me' ? { status: 200, body: { ...me, gender } } : { status: 200, body: page([], { changes: null }) }),
    () => ({ status: 200, body: { proposals: [offerCollision] } }),
  );
  await opened.services.session.signedIn('t-1');
  await settle();

  return opened.screen;
}

it('karta v rozhovoru mluví v rodě účtu, který ji čte: řemeslnici řekne „jsi už nabídla“ (#992)', async () => {
  const screen = await readBy('female');

  expect(textsOf(screen)).toContain('Zákazník chce čas, který jsi už nabídla někomu jinému. Navrhuju nechat platit tvoji nabídku a jemu nabídnout jiný.');
  expect(buttonNamed(screen, 'Rozhodnu sama.')).toBeDefined();
});
