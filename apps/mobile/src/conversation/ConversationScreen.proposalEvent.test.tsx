import type { ConversationStreamMessage } from '@remeslobot/contracts';
import { environmentManager } from '@tanstack/react-query';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { ENTRIES_PATH, entry, open, page, PROPOSALS_PATH, requests, settle } from '../testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem } from '../testSupport/nativeMock';
import { buttonNamed, textsOf, unmountAll } from '../testSupport/renderNative';
import type { ConversationEntry } from './conversationSource';

vi.mock('react-native', async () => (await import('../testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('../testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('../testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('../testSupport/nativeMock')).routerMock);
vi.mock('../ui/icon/Icon', async () => (await import('../testSupport/nativeMock')).iconMock);
vi.mock('../services/ServicesContext', async () => (await import('../testSupport/servicesMock')).servicesContextMock);

// Čas obnovy po 30 s stojí, dokud ho test sám neposune: kartu nemůže přinést nic než to, co se testuje.
// Node nemá `window`, TanStack by ho bral za server a obnovu vůbec nespustil, telefon `window` má.
beforeEach(() => {
  resetNativeSystem();
  environmentManager.setIsServer(() => false);
  vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
});
afterEach(async () => {
  vi.useRealTimers();
  await unmountAll();
});

const appointment = {
  id: 'p-term',
  type: 'question',
  status: 'pending',
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-06T09:00:00Z',
  room_id: null,
  turn_id: 'turn-1',
  appointments: [],
  payload: { kind: 'appointment_request', appointment_id: 'a-1', version: 3 },
  answer_options: [{ option: 'confirm' }, { option: 'propose' }, { option: 'decline' }],
};
const opening = entry(1, 'tradesman', 'Co pátek?');
const reference: ConversationEntry = { ...entry(2, 'assistant', null, 'turn-1'), kind: 'proposal_ref', proposal_id: appointment.id };

/** Rozhovor nad serverem, který vrací návrhy `shown()`; `entries` odpovídá na dočtení. */
const conversation = (shown: () => unknown[], entries: () => Promise<{ status: number; body: unknown }> | { status: number; body: unknown } = () => ({ status: 200, body: { entries: [] } })) =>
  open(
    (request) => (request.path === ENTRIES_PATH ? entries() : { status: 200, body: page([opening], { changes: null }) }),
    () => ({ status: 200, body: { proposals: shown() } }),
  );

it('proposal_raised obnoví výpis návrhů: karta se ukáže hned a čtečka ji ohlásí', async () => {
  let shown: unknown[] = [];
  const { screen, socket } = await conversation(() => shown);
  expect(buttonNamed(screen, 'Potvrdit')).toBeUndefined();

  shown = [appointment];
  await act(async () => socket.emit({ type: 'proposal_raised' }));
  await settle();

  expect(buttonNamed(screen, 'Potvrdit')).toBeDefined();
  expect(nativeSystem.announcements).toContain('Mám na tebe otázku.');
});

it('otevření spojení obnoví výpis návrhů', async () => {
  let shown: unknown[] = [];
  const { screen, socket } = await conversation(() => shown);

  shown = [appointment];
  await act(async () => socket.opened());
  await settle();

  expect(buttonNamed(screen, 'Potvrdit')).toBeDefined();
});

it('po otevření spojení se výpis načte až po dočtení rozhovoru: karta tahu počká na větu', async () => {
  let release: () => void = () => undefined;
  let shown: unknown[] = [];
  const { screen, server, socket } = await conversation(
    () => shown,
    () => new Promise((resolve) => (release = () => resolve({ status: 200, body: { entries: [reference] } }))),
  );
  const lists = requests(server, 'GET', PROPOSALS_PATH).length;

  shown = [appointment];
  await act(async () => socket.opened());
  await settle();
  expect(requests(server, 'GET', PROPOSALS_PATH)).toHaveLength(lists);

  await act(async () => release());
  await settle();
  expect(requests(server, 'GET', PROPOSALS_PATH).length).toBeGreaterThan(lists);
  expect(buttonNamed(screen, 'Potvrdit')).toBeUndefined();
});

it('když dočtení po otevření spojení selže, výpis se přesto obnoví', async () => {
  let shown: unknown[] = [];
  const { screen, server, socket } = await conversation(
    () => shown,
    () => ({ status: 500, body: {} }),
  );
  const lists = requests(server, 'GET', PROPOSALS_PATH).length;

  shown = [appointment];
  await act(async () => socket.opened());
  await settle();

  expect(requests(server, 'GET', ENTRIES_PATH).length).toBeGreaterThan(0);
  expect(requests(server, 'GET', PROPOSALS_PATH).length).toBeGreaterThan(lists);
  expect(buttonNamed(screen, 'Potvrdit')).toBeDefined();
});

it('druh události, který aplikace nezná, nic nerozbije a výpis nenačítá', async () => {
  const { screen, server, socket } = await conversation(() => [appointment]);
  const lists = requests(server, 'GET', PROPOSALS_PATH).length;

  await act(async () => socket.emit({ type: 'something_new' } as unknown as ConversationStreamMessage));
  await settle();

  expect(requests(server, 'GET', PROPOSALS_PATH)).toHaveLength(lists);
  expect(textsOf(screen)).toContain('Co pátek?');
  expect(buttonNamed(screen, 'Potvrdit')).toBeDefined();
});

it('obnova po 30 s dál platí: stažení událost neohlásí, karta se přesto vyřídí', async () => {
  let shown: unknown[] = [appointment];
  const { screen } = await conversation(() => shown);
  expect(buttonNamed(screen, 'Potvrdit')).toBeDefined();

  shown = [];
  await act(async () => vi.advanceTimersByTime(29_000));
  await settle();
  expect(buttonNamed(screen, 'Potvrdit')).toBeDefined();

  await act(async () => vi.advanceTimersByTime(1_000));
  await settle();
  expect(buttonNamed(screen, 'Potvrdit')).toBeUndefined();
  expect(textsOf(screen)).toContain('Už vyřízeno.');
});
