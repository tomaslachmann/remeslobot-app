import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { settle } from '@/testSupport/conversationScreen';
import { clear, draft, noteOf, open, save, sign, signed, type SignReply } from '@/testSupport/handoverScreen';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { handoverTexts as texts } from '../handoverTexts';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(() => unmountAll());

const gesture = (screen: TestInstance) => byType(screen, 'StackScreen').at(-1)?.props.options.gestureEnabled;
const back = (screen: TestInstance) => tap(buttonNamed(screen, texts.backToJob.label));
const asked = (screen: TestInstance) => textsOf(screen).includes(texts.unsaved.title);
const writeNote = (screen: TestInstance, note: string) => act(async () => noteOf(screen)?.props.onChangeText(note));

it('gesto zpět je vypnuté, dokud protokol není podepsaný: tah doprava by obrazovku zavřel i s podpisem', async () => {
  const { screen } = await open();
  expect(gesture(screen)).toBe(false);

  await sign(screen);
  await tap(save(screen));
  await settle();

  expect(gesture(screen)).toBe(true);
});

it('podepsaný protokol i protokol, který se nenačetl, jde gestem zpět zavřít', async () => {
  expect(gesture((await open(undefined, signed)).screen)).toBe(true);
  expect(gesture((await open(undefined, draft, () => 'network')).screen)).toBe(true);
});

it('bez podpisu a výhrady vede pilulka zpět rovnou na zakázku', async () => {
  const { screen } = await open();
  await writeNote(screen, '  ');

  await back(screen);

  expect(asked(screen)).toBe(false);
  expect(nativeSystem.navigations.map(({ method }) => method)).toEqual(['dismissTo']);
});

it.each([
  ['podpisem', (screen: TestInstance) => sign(screen), (screen: TestInstance) => byType(screen, 'Path').length === 1],
  ['výhradou', (screen: TestInstance) => writeNote(screen, 'Škrábanec.'), (screen: TestInstance) => noteOf(screen)?.props.value === 'Škrábanec.'],
])('s neuloženým %s se odchod zeptá: „Zůstat“ nic neztratí a zeptá se i příště, „Odejít“ odejde jednou', async (_what, change, kept) => {
  const { screen } = await open();
  await change(screen);

  await back(screen);
  expect(asked(screen)).toBe(true);
  expect(nativeSystem.navigations).toEqual([]);

  await tap(buttonNamed(screen, texts.unsaved.stay));
  expect(asked(screen)).toBe(false);
  expect(kept(screen)).toBe(true);

  await back(screen);
  expect(asked(screen)).toBe(true);
  await tap(buttonNamed(screen, texts.unsaved.leave));

  expect(asked(screen)).toBe(false);
  expect(nativeSystem.navigations.map(({ method }) => method)).toEqual(['dismissTo']);
});

it('smazaný podpis už odchod nedrží', async () => {
  const { screen } = await open();
  await sign(screen);
  await tap(clear(screen));

  await back(screen);

  expect(asked(screen)).toBe(false);
  expect(nativeSystem.navigations).toHaveLength(1);
});

it('uloží-li se podpis, zatímco otázka svítí, otázka zmizí a obrazovka řekne, že je uloženo', async () => {
  let release: (reply: SignReply) => void = () => undefined;
  const { screen } = await open(() => new Promise<SignReply>((resolve) => (release = resolve)));
  await sign(screen);
  await tap(save(screen));
  await back(screen);
  expect(asked(screen)).toBe(true);

  release('signed');
  await settle();

  expect(asked(screen)).toBe(false);
  expect(textsOf(screen)).toContain(texts.justSigned);
});

it('z rozhovoru se s neuloženým podpisem odchod taky zeptá; po „Zůstat“ pilulka dál funguje a „Odejít“ vede zpět do rozhovoru', async () => {
  const { screen } = await open(undefined, draft, undefined, 'conversation');
  const toConversation = () => tap(buttonNamed(screen, 'Zpět do rozhovoru'));
  await sign(screen);

  await toConversation();
  await tap(buttonNamed(screen, texts.unsaved.stay));
  await toConversation();
  expect(nativeSystem.navigations).toEqual([]);
  await tap(buttonNamed(screen, texts.unsaved.leave));

  expect(nativeSystem.navigations).toEqual([{ method: 'back' }]);
});
