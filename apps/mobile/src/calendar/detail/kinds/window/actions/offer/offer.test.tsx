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

const OFFER = 'Nabídni zákazníkovi';
const HANDED_OVER = 'Předáno Báře. Komu a co napíše, s tebou dořeší v rozhovoru.';
const SENTENCE = 'Nabídni zákazníkovi volný čas: úterý 3. listopadu, od 11:00 do 17:00';
const window = { starts_at: '2026-11-03T11:00:00+01:00', ends_at: '2026-11-03T17:00:00+01:00' };
const free: WindowData = { ...window, available: true, offered_to_customers: true, proposals: [] };

type Reply = { status: number; body?: unknown } | 'network';

/** Otevře detail okna; `write` odpovídá na zprávu Báře. */
async function open(data: WindowData, write: () => Reply | Promise<Reply> = () => ({ status: 200, body: {} }), params: { starts_at: string; ends_at: string } = window) {
  const { server, services } = fakeServices((request: Recorded) => (request.method === 'PUT' ? write() : { status: 200, body: data }));
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <CalendarDetailScreen companyId={COMPANY} kind="window" params={params} />
    </QueryClientProvider>,
  );
  await settle();
  const writes = () => server.requests.filter((request) => request.method !== 'GET');
  const names = () => labelledOf(screen).map((node) => node.props.accessibilityLabel);

  return { screen, writes, names };
}

it('pošle Báře větu řemeslníka s dnem a časem okna jako zprávu rozhovoru; detail zůstane otevřený s větou místo tlačítka, čtečka ji řekne jednou; dvojí ťuknutí pošle jednu zprávu', async () => {
  let arrive = () => {};
  const { screen, writes, names } = await open(free, () => new Promise((resolve) => (arrive = () => resolve({ status: 200, body: {} }))));
  expect(names().filter((name) => name === OFFER || name === 'Nech mi volno')).toEqual([OFFER, 'Nech mi volno']);
  const button = buttonNamed(screen, OFFER);
  expect(button?.props.accessibilityHint).toBe('Pošle Báře tvou prosbu, ať tenhle čas nabídne zákazníkovi');

  await tap(button);
  await tap(button);
  await settle();
  expect(buttonNamed(screen, OFFER)?.props.accessibilityState).toMatchObject({ busy: true, disabled: true });
  await act(async () => arrive());
  await settle();

  expect(writes().map((request) => [request.method, request.body])).toEqual([['PUT', { text: SENTENCE }]]);
  expect(writes()[0]?.path).toMatch(new RegExp(`^/companies/${COMPANY}/conversation/messages/uuid-\\d+$`));
  expect(nativeSystem.navigations).toEqual([]);
  expect(names()).not.toContain(OFFER);
  expect(textsOf(screen)).toContain(HANDED_OVER);
  expect(nativeSystem.queuedAnnouncements).toEqual([HANDED_OVER]);
  expect(nativeSystem.announcements.filter((message) => message === HANDED_OVER)).toEqual([HANDED_OVER]);
});

it('okno přes víc dní řekne ve větě i den konce', async () => {
  const days = { starts_at: '2026-11-03T11:00:00+01:00', ends_at: '2026-11-05T15:00:00+01:00' };
  const { screen, writes } = await open({ ...free, ...days }, undefined, days);

  await tap(buttonNamed(screen, OFFER));
  await settle();

  expect(writes().map((request) => request.body)).toEqual([{ text: 'Nabídni zákazníkovi volný čas: úterý 3. listopadu, od 11:00 do čtvrtka 5. listopadu 15:00' }]);
});

it('u okna, které už není celé volné, ani u okna, o kterém to kalendář neví, se tlačítko nenabízí', async () => {
  const taken = await open({ ...free, available: false });
  expect(taken.names()).not.toContain(OFFER);

  await unmountAll();
  const unknown = await open({ ...free, available: null });
  expect(unknown.names()).not.toContain(OFFER);
});

it('odmítnutí řekne větou serveru (i čtečce), detail nechá otevřený a tlačítko zůstane', async () => {
  const message = 'Zpráva je moc dlouhá.';
  const { screen, names } = await open(free, () => ({ status: 422, body: { code: 'invalid', message } }));

  await tap(buttonNamed(screen, OFFER));
  await settle();

  expect(textsOf(screen)).toContain(message);
  expect(textsOf(screen)).not.toContain(HANDED_OVER);
  expect(nativeSystem.announcements).toContain(message);
  expect(nativeSystem.navigations).toEqual([]);
  expect(names()).toContain(OFFER);
});

it('výpadek sítě řekne větou a další ťuknutí pošle zprávu se stejným ID, takže na serveru vznikne jedna', async () => {
  let fail = true;
  const { screen, writes } = await open(free, () => (fail ? 'network' : { status: 200, body: {} }));

  await tap(buttonNamed(screen, OFFER));
  await settle();
  expect(textsOf(screen)).toContain(networkFailure.message);

  fail = false;
  await tap(buttonNamed(screen, OFFER));
  await settle();

  const paths = writes().map((request) => request.path);
  expect(paths.length).toBeGreaterThanOrEqual(2);
  expect(new Set(paths).size).toBe(1);
  expect(textsOf(screen)).toContain(HANDED_OVER);
  expect(textsOf(screen)).not.toContain(networkFailure.message);
});

it('bez signálu je tlačítko neaktivní, čtečka řekne proč a nic se neodešle', async () => {
  const { screen, writes } = await open(free);
  await act(async () => onlineManager.setOnline(false));
  const button = buttonNamed(screen, OFFER);

  expect(button?.props.disabled).toBe(true);
  expect(button?.props.accessibilityHint).toBe(offlineMessage);
  await tap(button);
  await settle();
  expect(writes()).toEqual([]);
});
