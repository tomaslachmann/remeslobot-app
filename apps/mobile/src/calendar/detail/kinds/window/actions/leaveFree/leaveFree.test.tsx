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
async function open(data: WindowData | (() => WindowData), write: () => Reply | Promise<Reply> = () => ({ status: 200, body: { busy_time_id: 'b-1' } })) {
  const { server, services } = fakeServices((request: Recorded) => (request.method === 'POST' ? write() : { status: 200, body: typeof data === 'function' ? data() : data }));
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

it('zapíše celé okno jako obsazené s idempotenčním klíčem; detail zůstane otevřený s větou místo tlačítka, čtečka ji řekne jednou; dvojí ťuknutí zapíše jednou', async () => {
  const done = 'Zapsáno jako obsazené.';
  let taken = false;
  let arrive = () => {};
  const { screen, writes } = await open(
    () => ({ ...free, available: !taken, offered_to_customers: !taken }),
    () =>
      new Promise((resolve) => {
        arrive = () => {
          taken = true;
          resolve({ status: 200, body: { busy_time_id: 'b-1' } });
        };
      }),
  );
  expect(textsOf(screen)).toContain('Nebo řekni Báře, co s ním.');
  const button = buttonNamed(screen, LEAVE);

  await tap(button);
  await tap(button);
  await settle();
  await act(async () => arrive());
  await settle();

  expect(writes().map((request) => [request.path, request.body])).toEqual([[`/companies/${COMPANY}/calendar/window/busy-time`, window]]);
  expect(writes()[0]?.headers.get('Idempotency-Key')).toBeTruthy();
  expect(nativeSystem.navigations).toEqual([]);
  expect(labelledOf(screen).map((node) => node.props.accessibilityLabel)).not.toContain(LEAVE);
  // Detail se po zápisu přečetl znovu: „volno“ u zapsaného času nezůstane a bez tlačítka platí původní věta dole.
  expect(textsOf(screen)).toEqual(expect.arrayContaining([done, 'už není celé volné', 'Řekni Báře, co s tímhle časem.']));
  expect(nativeSystem.queuedAnnouncements).toEqual([done]);
  expect(nativeSystem.announcements.filter((message) => message === done)).toEqual([done]);
});

it('po zápisu tlačítko zmizí a věta platí, i když nové čtení ještě říká, že je okno volné', async () => {
  const { screen } = await open(free);

  await tap(buttonNamed(screen, LEAVE));
  await settle();

  expect(textsOf(screen)).toContain('Zapsáno jako obsazené.');
  expect(labelledOf(screen).map((node) => node.props.accessibilityLabel)).not.toContain(LEAVE);
});

it('u okna, které už není celé volné, ani u okna, o kterém to kalendář neví, se tlačítko nenabízí', async () => {
  const taken = await open({ ...free, available: false });
  expect(labelledOf(taken.screen).map((node) => node.props.accessibilityLabel)).not.toContain(LEAVE);

  await unmountAll();
  const unknown = await open({ ...free, available: null });
  expect(labelledOf(unknown.screen).map((node) => node.props.accessibilityLabel)).not.toContain(LEAVE);
});

it('okno, které se mezitím zaplnilo, server odmítne: detail se přečte znovu, řekne to a tlačítko zmizí', async () => {
  const message = 'Tenhle čas už není celý volný. Nic se nezapsalo.';
  let taken = false;
  const { screen, writes } = await open(
    () => ({ ...free, available: !taken }),
    () => {
      taken = true;

      return { status: 422, body: { code: 'window_not_free', message } };
    },
  );

  await tap(buttonNamed(screen, LEAVE));
  await settle();

  expect(writes()).toHaveLength(1);
  expect(textsOf(screen)).toEqual(expect.arrayContaining(['už není celé volné', message]));
  expect(nativeSystem.announcements).toContain(message);
  expect(labelledOf(screen).map((node) => node.props.accessibilityLabel)).not.toContain(LEAVE);
  expect(nativeSystem.navigations).toEqual([]);
});

it('ztracená odpověď po zápisu: detail se přečte znovu a řekne, že čas už volný není, ne „zkus to znovu“', async () => {
  let taken = false;
  const { screen } = await open(
    () => ({ ...free, available: !taken }),
    () => {
      taken = true;

      return 'network';
    },
  );

  await tap(buttonNamed(screen, LEAVE));
  await settle();

  expect(textsOf(screen)).toContain('Tenhle čas už není celý volný.');
  expect(textsOf(screen)).not.toContain(networkFailure.message);
  expect(labelledOf(screen).map((node) => node.props.accessibilityLabel)).not.toContain(LEAVE);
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
  expect(keys).toHaveLength(2);
  expect(keys[1]).toBe(keys[0]);
  expect(textsOf(screen)).toContain('Zapsáno jako obsazené.');
  expect(textsOf(screen)).not.toContain(networkFailure.message);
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
