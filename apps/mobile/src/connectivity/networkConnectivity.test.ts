import type { NetworkState } from 'expo-network';
import { beforeEach, expect, it, vi } from 'vitest';
import { networkConnectivity } from './networkConnectivity';

const network = vi.hoisted(() => ({
  listener: null as ((state: NetworkState) => void) | null,
  removed: 0,
  read: (): Promise<NetworkState> => Promise.resolve({ isInternetReachable: true }),
}));

vi.mock('expo-network', () => ({
  addNetworkStateListener: (listener: (state: NetworkState) => void) => {
    network.listener = listener;

    return { remove: () => network.removed++ };
  },
  getNetworkStateAsync: () => network.read(),
}));

beforeEach(() => {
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
});
