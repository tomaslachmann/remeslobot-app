import type { NetworkState } from 'expo-network';
import { beforeEach, expect, it, vi } from 'vitest';
import { nativeSystem, resetNativeSystem, setAppState } from '@/testSupport/nativeMock';
import { networkConnectivity } from './networkConnectivity';

const network = vi.hoisted(() => ({
  listener: null as ((state: NetworkState) => void) | null,
  removed: 0,
  read: (): Promise<NetworkState> => Promise.resolve({ isInternetReachable: true }),
}));

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('expo-network', () => ({
  addNetworkStateListener: (listener: (state: NetworkState) => void) => {
    network.listener = listener;

    return { remove: () => network.removed++ };
  },
  getNetworkStateAsync: () => network.read(),
}));

beforeEach(() => {
  resetNativeSystem();
  network.listener = null;
  network.removed = 0;
  network.read = () => Promise.resolve({ isInternetReachable: true });
});

const flush = () => new Promise((resolve) => setTimeout(resolve));

it('po přihlášení řekne, jestli je telefon online', async () => {
  network.read = () => Promise.resolve({ isInternetReachable: false });
  const heard: boolean[] = [];
  networkConnectivity.subscribe((online) => heard.push(online));
  await flush();

  expect(heard).toEqual([false]);
});

it('hlásí ztrátu i návrat signálu', async () => {
  const heard: boolean[] = [];
  networkConnectivity.subscribe((online) => heard.push(online));
  await flush();
  network.listener?.({ isConnected: false, isInternetReachable: false });
  network.listener?.({ isConnected: true, isInternetReachable: true });

  expect(heard).toEqual([true, false, true]);
});

it('neznámý typ sítě, která funguje, není bez signálu', async () => {
  const heard: boolean[] = [];
  networkConnectivity.subscribe((online) => heard.push(online));
  network.listener?.({ isConnected: false, isInternetReachable: true });
  network.listener?.({});

  expect(heard).toEqual([true, true]);
});

it('pozdní první čtení nepřepíše novější událost', async () => {
  let finishRead: (state: NetworkState) => void = () => undefined;
  network.read = () => new Promise((resolve) => (finishRead = resolve));
  const heard: boolean[] = [];
  networkConnectivity.subscribe((online) => heard.push(online));
  network.listener?.({ isInternetReachable: false });
  finishRead({ isInternetReachable: true });
  await flush();

  expect(heard).toEqual([false]);
});

it('nepovedené čtení nic neohlásí a nespadne', async () => {
  network.read = () => Promise.reject(new Error('nativní modul selhal'));
  const heard: boolean[] = [];
  networkConnectivity.subscribe((online) => heard.push(online));
  await flush();

  expect(heard).toEqual([]);
});

it('po odhlášení mlčí a nativní posluchač skončí', async () => {
  let finishRead: (state: NetworkState) => void = () => undefined;
  network.read = () => new Promise((resolve) => (finishRead = resolve));
  const heard: boolean[] = [];
  const unsubscribe = networkConnectivity.subscribe((online) => heard.push(online));
  unsubscribe();
  finishRead({ isInternetReachable: false });
  await flush();

  expect(heard).toEqual([]);
  expect(network.removed).toBe(1);
  expect(nativeSystem.appStateListeners).toEqual([]);
});

it('po návratu do aplikace přečte stav znovu', async () => {
  const heard: boolean[] = [];
  networkConnectivity.subscribe((online) => heard.push(online));
  await flush();
  network.read = () => Promise.resolve({ isInternetReachable: false });
  setAppState('background');
  await flush();
  setAppState('active');
  await flush();

  expect(heard).toEqual([true, false]);
});

it('starší čtení po návratu nepřepíše novější událost', async () => {
  const heard: boolean[] = [];
  networkConnectivity.subscribe((online) => heard.push(online));
  await flush();
  let finishRead: (state: NetworkState) => void = () => undefined;
  network.read = () => new Promise((resolve) => (finishRead = resolve));
  setAppState('active');
  network.listener?.({ isInternetReachable: false });
  finishRead({ isInternetReachable: true });
  await flush();

  expect(heard).toEqual([true, false]);
});

it('ze dvou čtení po sobě platí to novější', async () => {
  const heard: boolean[] = [];
  networkConnectivity.subscribe((online) => heard.push(online));
  await flush();
  const finishes: ((state: NetworkState) => void)[] = [];
  network.read = () => new Promise((resolve) => finishes.push(resolve));
  setAppState('active');
  setAppState('active');
  finishes[1]?.({ isInternetReachable: false });
  finishes[0]?.({ isInternetReachable: true });
  await flush();

  expect(heard).toEqual([true, false]);
});
