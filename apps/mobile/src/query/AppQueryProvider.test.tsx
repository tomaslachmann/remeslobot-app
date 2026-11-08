import { onlineManager, useMutation, useQuery } from '@tanstack/react-query';
import { act, type ReactNode } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { Connectivity } from '@/connectivity/networkConnectivity';
import { useOnline } from '@/connectivity/useOnline';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { renderNative, rerenderNative, unmountAll } from '@/testSupport/renderNative';
import { AppQueryProvider } from './AppQueryProvider';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('expo-network', () => ({}));

const network = { listener: (_online: boolean) => undefined as void };
const connectivity: Connectivity = {
  subscribe: (onChange) => {
    network.listener = onChange;

    return () => undefined;
  },
};
/** Zápis výsledku dotazu do Reactu chodí přes časovač (`notifyManager`), jeden `act` nestačí. */
const settle = () => act(async () => void (await new Promise((resolve) => setTimeout(resolve, 0))));
const setOnline = async (online: boolean) => {
  await act(async () => network.listener(online));
  await settle();
};
const render = async (children: ReactNode) => {
  await renderNative(wrap(children));
  await settle();
};
const rerender = async (children: ReactNode) => {
  await rerenderNative(wrap(children));
  await settle();
};

const wrap = (children: ReactNode) => <AppQueryProvider connectivity={connectivity}>{children}</AppQueryProvider>;

/** Dotaz, jak ho používají obrazovky; `query` je jeho poslední stav. */
function queryProbe(read: () => Promise<string>) {
  const probe = { read: vi.fn(read), query: null as unknown as ReturnType<typeof useQuery<string>> };
  const Probe = () => {
    probe.query = useQuery({ queryKey: ['day'], queryFn: probe.read });

    return null;
  };

  return { probe, Probe };
}

beforeEach(resetNativeSystem);
afterEach(unmountAll);

it('po ztrátě signálu zůstanou vidět poslední data, i když obnova selže', async () => {
  let reply: () => Promise<string> = async () => 'dnešek';
  const { probe, Probe } = queryProbe(() => reply());
  await render(<Probe />);
  await setOnline(false);
  reply = () => Promise.reject(new Error('bez signálu'));
  await act(async () => void (await probe.query.refetch()));
  await settle();

  expect(probe.query.data).toBe('dnešek');
});

it('po připojení se data načtou znovu', async () => {
  let reply = 'ráno';
  const { probe, Probe } = queryProbe(async () => reply);
  await render(<Probe />);
  await setOnline(false);
  reply = 'odpoledne';
  await setOnline(true);

  expect(probe.read).toHaveBeenCalledTimes(2);
  expect(probe.query.data).toBe('odpoledne');
});

it('první načtení bez signálu skončí chybou, nezůstane viset na načítání', async () => {
  const { probe, Probe } = queryProbe(() => Promise.reject(new Error('bez signálu')));
  await render(null);
  await setOnline(false);
  await rerender(<Probe />);

  expect(probe.read).toHaveBeenCalledTimes(1);
  expect(probe.query.isError).toBe(true);
  expect(probe.query.isPending).toBe(false);
  expect(probe.query.fetchStatus).toBe('idle');
});

it('načtení, které bez signálu selhalo, se po připojení zkusí samo', async () => {
  let reply: () => Promise<string> = () => Promise.reject(new Error('bez signálu'));
  const { probe, Probe } = queryProbe(() => reply());
  await render(null);
  await setOnline(false);
  await rerender(<Probe />);
  reply = async () => 'dnešek';
  await setOnline(true);

  expect(probe.query.isError).toBe(false);
  expect(probe.query.data).toBe('dnešek');
});

it('zápis bez signálu rovnou selže a po připojení se sám neodešle', async () => {
  const write = vi.fn(() => Promise.reject(new Error('bez signálu')));
  const probe = { mutation: null as unknown as ReturnType<typeof useMutation<never, Error, void>> };
  const Probe = () => {
    probe.mutation = useMutation<never, Error, void>({ mutationFn: write });

    return null;
  };
  await render(<Probe />);
  await setOnline(false);
  await act(async () => void (await probe.mutation.mutateAsync().catch(() => undefined)));
  await settle();

  expect(write).toHaveBeenCalledTimes(1);
  expect(probe.mutation.isError).toBe(true);
  expect(probe.mutation.isPaused).toBe(false);

  await setOnline(true);

  expect(write).toHaveBeenCalledTimes(1);
});

it('useOnline sleduje stav připojení', async () => {
  const seen: boolean[] = [];
  const Probe = () => {
    seen.push(useOnline());

    return null;
  };
  await render(<Probe />);
  await setOnline(false);
  await setOnline(true);

  expect(seen).toEqual([true, false, true]);
});

it('po odpojení se globální stav vrátí na online', async () => {
  await render(null);
  await setOnline(false);
  await unmountAll();

  expect(onlineManager.isOnline()).toBe(true);
});
