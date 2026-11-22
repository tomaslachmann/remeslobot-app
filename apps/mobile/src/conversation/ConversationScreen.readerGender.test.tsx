import type { components } from '@remeslobot/contracts';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { open, page, settle } from '@/testSupport/conversationScreen';
import { me } from '@/testSupport/fakeServer';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { genderedQuestion } from '@/testSupport/genderedQuestion';
import { textsOf, unmountAll } from '@/testSupport/renderNative';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);
vi.mock('@/conversation/proposals/kinds/question/contents/text/textContent', async () => (await import('@/testSupport/genderedQuestion')).genderedTextMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

type Gender = components['schemas']['AccountGender'];

/** Rozhovor s otázkou, jejíž obsah mluví v rodě čtenáře; čte ho přihlášený uživatel, jehož účet má rod `gender`. */
async function readBy(gender: Gender | null) {
  const opened = await open(
    (request) => (request.path === '/me' ? { status: 200, body: { ...me, gender } } : { status: 200, body: page([], { changes: null }) }),
    () => ({ status: 200, body: { proposals: [genderedQuestion] } }),
  );
  await opened.services.session.signedIn('t-1');
  await settle();

  return opened.screen;
}

it.each([
  ['řemeslnici', 'female', 'Tohle jsi už nabídla někomu jinému.'],
  ['řemeslníkovi', 'male', 'Tohle jsi už nabídl někomu jinému.'],
  ['účtu bez rodu', null, 'Tohle jsi už nabídl někomu jinému.'],
] as const)('karta v rozhovoru mluví v rodě účtu, který ji čte: %s (#992)', async (_, gender, sentence) => {
  const screen = await readBy(gender);

  expect(textsOf(screen)).toContain(sentence);
});
