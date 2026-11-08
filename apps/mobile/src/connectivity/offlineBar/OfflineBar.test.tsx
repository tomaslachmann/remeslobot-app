import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { Connectivity } from '@/connectivity/networkConnectivity';
import { AppQueryProvider } from '@/query/AppQueryProvider';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { byType, renderNative, textsOf, unmountAll } from '@/testSupport/renderNative';
import { ScreenKeyboardAvoidingView } from '@/ui/screen/ScreenKeyboardAvoidingView';
import { OfflineBar } from './OfflineBar';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('expo-network', () => ({}));

const MESSAGE = 'Nejsi online. Ukazuju poslední stav.';

function fakeConnectivity() {
  let listener: (online: boolean) => void = () => undefined;
  const connectivity: Connectivity = {
    subscribe: (onChange) => {
      listener = onChange;

      return () => undefined;
    },
  };

  return { connectivity, setOnline: (online: boolean) => act(async () => listener(online)) };
}

async function renderBar() {
  const { connectivity, setOnline } = fakeConnectivity();
  const bar = await renderNative(
    <AppQueryProvider connectivity={connectivity}>
      <OfflineBar />
    </AppQueryProvider>,
  );

  return { bar, setOnline };
}

beforeEach(resetNativeSystem);
afterEach(unmountAll);

it('online lišta není', async () => {
  const { bar } = await renderBar();

  expect(textsOf(bar)).toEqual([]);
  expect(nativeSystem.announcements).toEqual([]);
});

it('bez signálu lišta řekne, že nejsi online, a čtečka to ohlásí jednou', async () => {
  const { bar, setOnline } = await renderBar();
  await setOnline(false);

  expect(textsOf(bar)).toEqual([MESSAGE]);
  expect(nativeSystem.announcements).toEqual([MESSAGE]);
});

it('po návratu signálu lišta zmizí', async () => {
  const { bar, setOnline } = await renderBar();
  await setOnline(false);
  await setOnline(true);

  expect(textsOf(bar)).toEqual([]);
});

it('lišta jen informuje, není na ní co zmáčknout', async () => {
  const { bar, setOnline } = await renderBar();
  await setOnline(false);

  expect(byType(bar, 'Pressable')).toEqual([]);
});

it('obrazovka pod lištou přičte k výpočtu klávesnice svůj odsun od horního okraje okna', async () => {
  nativeSystem.screenTop = 46;
  const screen = await renderNative(<ScreenKeyboardAvoidingView behavior="padding" />);

  expect(byType(screen, 'KeyboardAvoidingView')[0]?.props).toMatchObject({ behavior: 'padding', keyboardVerticalOffset: 46 });
});
