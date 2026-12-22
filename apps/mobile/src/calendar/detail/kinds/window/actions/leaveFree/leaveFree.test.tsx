import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { offlineMessage } from '@/connectivity/offlineTexts';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, labelledOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { CalendarDetailScreen } from '../../../../CalendarDetailScreen';
import type { WindowData } from '../../windowContent';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(resetNativeSystem);
afterEach(async () => {
  await unmountAll();
  onlineManager.setOnline(true);
});

const LEAVE = 'Nech mi volno';
const window = { starts_at: '2026-11-03T11:00:00+01:00', ends_at: '2026-11-03T17:00:00+01:00' };
const free: WindowData = { ...window, available: true, offered_to_customers: true, proposals: [] };

type Reply = { status: number; body?: unknown } | 'network';

/** Otevře detail okna; `write` odpovídá na zápis obsazeného času. */
async function open(data: WindowData, write: () => Reply = () => ({ status: 200, body: { busy_time_id: 'b-1' } })) {
  const { server, services } = fakeServices((request: Recorded) => (request.method === 'POST' ? write() : { status: 200, body: data }));
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <CalendarDetailScreen companyId={COMPANY} kind="window" params={window} />
    </QueryClientProvider>,
  );
  await settle();
  const writes = () => server.requests.filter((request) => request.method === 'POST');

  return { screen, writes };
}

it('zapíše celé okno jako obsazené s idempotenčním klíčem, ohlásí to čtečce a detail zavře; dvojí ťuknutí zapíše jednou', async () => {
  const { screen, writes } = await open(free);
  const button = buttonNamed(screen, LEAVE);

  await tap(button);
  await tap(button);
  await settle();

  expect(writes().map((request) => [request.path, request.body])).toEqual([[`/companies/${COMPANY}/calendar/window/busy-time`, window]]);
  expect(writes()[0]?.headers.get('Idempotency-Key')).toBeTruthy();
  expect(nativeSystem.announcements).toContain('Zapsáno jako obsazené.');
  expect(nativeSystem.navigations).toEqual([{ method: 'back' }]);
});

it('u okna, které už není celé volné, se tlačítko nenabízí; když to kalendář neví, nabízí', async () => {
  const taken = await open({ ...free, available: false });
  expect(labelledOf(taken.screen).map((node) => node.props.accessibilityLabel)).not.toContain(LEAVE);

  await unmountAll();
  const unknown = await open({ ...free, available: null });
  expect(buttonNamed(unknown.screen, LEAVE)).toBeDefined();
});

it('odmítnutí řekne větou serveru (i čtečce) a detail nechá otevřený', async () => {
  const message = 'Obsazený čas už skončil, zapisuje se jen to, co ještě nenastalo.';
  const { screen } = await open(free, () => ({ status: 422, body: { code: 'busy_time_in_past', message } }));

  await tap(buttonNamed(screen, LEAVE));
  await settle();

  expect(textsOf(screen)).toContain(message);
  expect(nativeSystem.announcements).toContain(message);
  expect(nativeSystem.navigations).toEqual([]);
});

it('výpadek sítě řekne větou a další ťuknutí pošle tentýž klíč', async () => {
  let fail = true;
  const { screen, writes } = await open(free, () => (fail ? 'network' : { status: 200, body: { busy_time_id: 'b-1' } }));

  await tap(buttonNamed(screen, LEAVE));
  await settle();
  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(nativeSystem.navigations).toEqual([]);

  fail = false;
  await tap(buttonNamed(screen, LEAVE));
  await settle();

  const keys = writes().map((request) => request.headers.get('Idempotency-Key'));
  expect(keys.at(-1)).toBe(keys[0]);
  expect(nativeSystem.navigations).toEqual([{ method: 'back' }]);
});

it('bez signálu je tlačítko neaktivní, čtečka řekne proč a nic se neodešle', async () => {
  const { screen, writes } = await open(free);
  await act(async () => onlineManager.setOnline(false));
  const button = buttonNamed(screen, LEAVE);

  expect(button?.props.disabled).toBe(true);
  expect(button?.props.accessibilityHint).toBe(offlineMessage);
  await tap(button);
  await settle();
  expect(writes()).toEqual([]);
});
