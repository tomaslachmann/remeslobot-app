import type { TestInstance } from 'test-renderer';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import answerVectors from '../../../../packages/contracts/signatures/proposal-answer.json';
import { open, page, PROPOSALS_PATH, requests, settle } from '@/testSupport/conversationScreen';
import { resetNativeSystem, setAppState, setScreenFocused } from '@/testSupport/nativeMock';
import { buttonNamed, byType, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import type { DeviceSigner } from '@/signature/deviceSigner';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* Výzva k podpisu karty ze streamu (#1811): list s Face ID se otevře sám jen pro kartu se žádostí, jen na popředí a jednou pro žádost. */

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const [vector] = answerVectors.vectors;
if (vector === undefined) throw new Error('Vektor souhlasu chybí.');

const card = (request?: { requested_at: string }, id: string = vector.proposal_id) => ({
  id,
  type: 'approval',
  status: 'pending',
  payload: vector.payload,
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
  free_text_field: null,
  requires_signature: true,
  created_at: '2026-12-05T09:00:00Z',
  room_id: null,
  turn_id: null,
  appointments: [],
  ...(request ? { signature_request: { requested_by: 'user-1', said: 'Jo, pošli to', ...request } } : {}),
});

const FIRST = '2026-12-06T09:00:00.000000Z';
const SECOND = '2026-12-06T09:05:00.000000Z';
const ANSWER = `${PROPOSALS_PATH}/${vector.proposal_id}/answer`;
const SHEET = 'Podepíšeš přesně to, co tu vidíš. Telefon se zeptá na obličej nebo kód.';
const WAITING = 'Čeká na tvůj podpis.';

const signer: DeviceSigner = { supported: true, publicKey: async () => 'klic', sign: async () => 'podpis' };

/** Rozhovor, jehož výpis karet vrací `shown()`. */
async function conversation(shown: () => unknown[]) {
  const opened = await open(
    () => ({ status: 200, body: page([], { changes: null }) }),
    () => ({ status: 200, body: { proposals: shown() } }),
  );
  opened.signing.current = signer;

  return opened;
}

const sheetOpen = (screen: TestInstance) => textsOf(screen).includes(SHEET);
const request = async (socket: { emit: (message: never) => void }, proposalId: string = vector.proposal_id) => {
  await act(async () => socket.emit({ type: 'signature_requested', proposal_id: proposalId } as never));
  await settle();
};

it('žádost ze streamu otevře list pro kartu se žádostí a nic neodešle; karta čeká s větou o podpisu', async () => {
  let shown: unknown[] = [card()];
  const { screen, server, socket } = await conversation(() => shown);
  expect(sheetOpen(screen)).toBe(false);
  expect(textsOf(screen)).not.toContain(WAITING);

  shown = [card({ requested_at: FIRST })];
  await request(socket);

  expect(sheetOpen(screen)).toBe(true);
  expect(textsOf(screen)).toContain(WAITING);
  expect(requests(server, 'POST', ANSWER)).toEqual([]);
});

it('po podpisu odejde podepsaná odpověď jako po ťuknutí', async () => {
  const { screen, server, socket } = await conversation(() => [card({ requested_at: FIRST })]);
  await request(socket);

  await tap(buttonNamed(screen, 'Podepsat a schválit'));
  await settle();

  expect(requests(server, 'POST', ANSWER)).toHaveLength(1);
  expect(sheetOpen(screen)).toBe(false);
});

it('zavřený list se pro tutéž žádost sám neotevře znovu; karta čeká a jde schválit ťuknutím, nová žádost list otevře', async () => {
  let shown: unknown[] = [card({ requested_at: FIRST })];
  const { screen, server, socket } = await conversation(() => shown);
  await request(socket);
  await tap(buttonNamed(screen, 'Zavřít'));
  await settle();
  expect(sheetOpen(screen)).toBe(false);

  await request(socket);
  await act(async () => socket.emit({ type: 'proposal_raised' }));
  await settle();
  expect(sheetOpen(screen)).toBe(false);
  expect(textsOf(screen)).toContain(WAITING);

  await tap(byType(screen, 'Pressable').find((node) => node.props.accessibilityLabel === 'Schválit') ?? buttonNamed(screen, 'Schválit'));
  await settle();
  expect(sheetOpen(screen)).toBe(true);
  await tap(buttonNamed(screen, 'Zavřít'));
  await settle();

  shown = [card({ requested_at: SECOND })];
  await request(socket);
  expect(sheetOpen(screen)).toBe(true);
  expect(requests(server, 'POST', ANSWER)).toEqual([]);
});

it('s aplikací v pozadí se list neotevře ani po návratu; karta čeká s větou o podpisu', async () => {
  const { screen, socket } = await conversation(() => [card({ requested_at: FIRST })]);

  act(() => setAppState('background'));
  await request(socket);
  act(() => setAppState('active'));
  await settle();

  expect(sheetOpen(screen)).toBe(false);
  expect(textsOf(screen)).toContain(WAITING);
});

it('s rozhovorem překrytým místností se list neotevře ani po návratu do rozhovoru', async () => {
  const { screen, socket } = await conversation(() => [card({ requested_at: FIRST })]);

  act(() => setScreenFocused(false));
  await request(socket);
  act(() => setScreenFocused(true));
  await settle();

  expect(sheetOpen(screen)).toBe(false);
});

it('kartu bez žádosti ve výpisu list neotevře', async () => {
  const { screen, socket } = await conversation(() => [card()]);

  await request(socket);

  expect(sheetOpen(screen)).toBe(false);
  expect(textsOf(screen)).not.toContain(WAITING);
});

it('telefon, který podepisovat neumí, list nedostane', async () => {
  const { screen, socket, signing } = await conversation(() => [card({ requested_at: FIRST })]);
  signing.current = { ...signer, supported: false };

  await request(socket);

  expect(sheetOpen(screen)).toBe(false);
});

it('dva podpisy po sobě: dotaz na obličej přepne aplikaci na inactive a po podpisu první karty se otevře list druhé', async () => {
  const { screen, server, socket } = await conversation(() => [card({ requested_at: FIRST }), card({ requested_at: FIRST }, 'karta-2')]);
  await request(socket);
  await request(socket, 'karta-2');
  expect(sheetOpen(screen)).toBe(true);

  act(() => setAppState('inactive' as never));
  await tap(buttonNamed(screen, 'Podepsat a schválit'));
  await settle();
  expect(requests(server, 'POST', ANSWER)).toHaveLength(1);
  act(() => setAppState('active'));
  await settle();

  expect(sheetOpen(screen)).toBe(true);
  expect(requests(server, 'POST', `${PROPOSALS_PATH}/karta-2/answer`)).toEqual([]);
});
