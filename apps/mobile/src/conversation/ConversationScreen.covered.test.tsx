import { act } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ENTRIES_PATH, entry, MESSAGES_PATH, open, page, PROPOSALS_PATH, requests, SEEN_PATH, settle, typeAndSend } from '@/testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem, setScreenFocused } from '@/testSupport/nativeMock';
import { buttonNamed, byType, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import type { ConversationEntry } from './conversationSource';
import { SEEN_AFTER_MS } from './seen/useReportSeen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  vi.useRealTimers();
  await unmountAll();
});

const elapse = async (ms: number, steps = 10) => {
  for (let step = 0; step < steps; step++) await act(async () => vi.advanceTimersByTimeAsync(ms / steps));
};
const fakeTimers = () => vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
const cover = () => act(async () => setScreenFocused(false));
const uncover = () => act(async () => setScreenFocused(true));

const seenOpen = () => open((request) => (request.path === SEEN_PATH ? { status: 200, body: {} } : { status: 200, body: page([entry(5, 'assistant', 'Věta.')]) }));
type Opened = Awaited<ReturnType<typeof seenOpen>>;
const seenSeqs = ({ server }: Opened) => requests(server, 'PUT', SEEN_PATH).map(({ body }) => body);
const viewable = ({ screen }: Opened, seqs: readonly number[]) =>
  act(async () => byType(screen, 'FlatList')[0]?.props.onViewableItemsChanged({ viewableItems: seqs.map((seq) => ({ item: { seq } })) }));

it('překrytí místností zruší čekající hlášení a po návratu se viděné nahlásí i bez posunu seznamu', async () => {
  const opened = await seenOpen();
  fakeTimers();
  await viewable(opened, [5]);
  await cover();
  await elapse(SEEN_AFTER_MS * 2);
  expect(seenSeqs(opened)).toEqual([]);

  await uncover();
  await elapse(SEEN_AFTER_MS);

  expect(seenSeqs(opened)).toEqual([{ seq: 5 }]);
});

it('co seznam pod místností hlásí jako viditelné, se do návratu nenahlásí', async () => {
  const opened = await seenOpen();
  fakeTimers();
  await cover();
  await viewable(opened, [5]);
  await elapse(SEEN_AFTER_MS * 2);
  expect(seenSeqs(opened)).toEqual([]);

  await uncover();
  await elapse(SEEN_AFTER_MS);

  expect(seenSeqs(opened)).toEqual([{ seq: 5 }]);
});

const opening = entry(1, 'tradesman', 'Co mám zítra?');
const SENTENCE = 'Zítra jsi do dvou u Svobody.';

it('věta Báry, která přišla pod místností, zazní až po návratu a jednou', async () => {
  let stored: ConversationEntry[] = [];
  const { socket } = await open((request) =>
    request.path === ENTRIES_PATH ? { status: 200, body: { entries: stored.filter(({ seq }) => seq > Number(request.query.after_seq)) } } : { status: 200, body: page([opening], { changes: null }) },
  );
  await cover();

  stored = [entry(2, 'assistant', SENTENCE)];
  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();
  expect(nativeSystem.announcements).toEqual([]);

  await uncover();
  await settle();
  await cover();
  await uncover();
  await settle();

  expect(nativeSystem.announcements).toEqual([SENTENCE]);
  expect(nativeSystem.queuedAnnouncements).toEqual([SENTENCE]);

  stored = [...stored, entry(3, 'assistant', 'Další věta.')];
  await act(async () => socket.emit({ type: 'entry_added', seq: 3 }));
  await settle();

  expect(nativeSystem.announcements).toEqual([SENTENCE, 'Další věta.']);
  expect(nativeSystem.queuedAnnouncements).toEqual([SENTENCE]);
});

const question = {
  id: 'p-1',
  type: 'question',
  status: 'pending',
  free_text_field: null,
  requires_signature: false,
  created_at: '2026-11-06T09:00:00Z',
  room_id: 'r-1',
  turn_id: null,
  appointments: [],
  payload: { kind: 'text', text: 'Dám mu devět, nebo čtyři?', options: ['V devět.', 'Ve čtyři.'] },
  answer_options: [{ option: 'V devět.' }, { option: 'Ve čtyři.' }],
};

type Reply = { status: number; body?: unknown };

const empty = { status: 200, body: page([opening], { changes: null }) };

/** Rozhovor s výpisem `shown()`; odpověď na zápis drží test, dokud ji nepustí přes `finish`. */
async function withAnswer(shown: () => unknown[]) {
  let finish: (reply: Reply) => void = () => undefined;
  const opened = await open(
    (request) => (request.method === 'POST' && request.path.startsWith(PROPOSALS_PATH) ? new Promise<Reply>((resolve) => (finish = resolve)) : empty),
    () => ({ status: 200, body: { proposals: shown() } }),
  );

  const reply = async (answer: Reply) => {
    await act(async () => finish(answer));
    await settle();
  };

  return { ...opened, finish: reply };
}

it('výsledek odpovědi, která doběhla pod místností, řekne čtečka až po návratu', async () => {
  const { screen, finish } = await withAnswer(() => [question]);
  await tap(buttonNamed(screen, 'V devět.'));
  await settle();
  await cover();

  await finish({ status: 200, body: { proposal_id: 'p-1', status: 'answered' } });
  expect(nativeSystem.queuedAnnouncements).not.toContain('Tvoje odpověď: V devět.');

  await uncover();
  await settle();

  expect(nativeSystem.queuedAnnouncements.filter((text) => text === 'Tvoje odpověď: V devět.')).toHaveLength(1);
});

it('neúspěch odpovědi pod místností čtečka řekne až po návratu a proužek zůstane na kartě', async () => {
  const { screen, finish } = await withAnswer(() => [question]);
  await tap(buttonNamed(screen, 'V devět.'));
  await settle();
  await cover();

  await finish({ status: 422, body: { code: 'invalid', message: 'Tohle nešlo.' } });
  expect(nativeSystem.announcements).not.toContain('Tohle nešlo.');

  await uncover();
  await settle();

  expect(textsOf(screen)).toContain('Tohle nešlo.');
  expect(nativeSystem.announcements.filter((text) => text === 'Tohle nešlo.')).toHaveLength(1);

  await cover();
  expect(textsOf(screen)).toContain('Tohle nešlo.');
  await uncover();
  await settle();

  expect(nativeSystem.announcements.filter((text) => text === 'Tohle nešlo.')).toHaveLength(1);
});

it('karta, která přišla i zmizela pod místností, po návratu nic neříká', async () => {
  let shown: unknown[] = [];
  const { socket, client } = await withAnswer(() => shown);
  await cover();

  shown = [question];
  await act(async () => socket.emit({ type: 'proposal_raised' }));
  await settle();
  shown = [];
  await act(async () => client.invalidateQueries());
  await settle();
  await uncover();
  await settle();

  expect([...nativeSystem.announcements, ...nativeSystem.queuedAnnouncements]).not.toContain('Už vyřízeno.');
});

it('výsledek i věta z překrytí: čtečka po návratu řekne výsledek a věta jde za něj do fronty', async () => {
  let stored: ConversationEntry[] = [];
  let finish: (reply: Reply) => void = () => undefined;
  const { screen, socket } = await open(
    (request) =>
      request.method === 'POST' && request.path.startsWith(PROPOSALS_PATH)
        ? new Promise<Reply>((resolve) => (finish = resolve))
        : request.path === ENTRIES_PATH
          ? { status: 200, body: { entries: stored.filter(({ seq }) => seq > Number(request.query.after_seq)) } }
          : empty,
    () => ({ status: 200, body: { proposals: [question] } }),
  );
  await tap(buttonNamed(screen, 'V devět.'));
  await settle();
  await cover();
  await act(async () => finish({ status: 200, body: { proposal_id: 'p-1', status: 'answered' } }));
  stored = [entry(2, 'assistant', SENTENCE)];
  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();

  await uncover();
  await settle();

  expect(nativeSystem.queuedAnnouncements.filter((text) => text === 'Tvoje odpověď: V devět.' || text === SENTENCE)).toEqual(['Tvoje odpověď: V devět.', SENTENCE]);
});

describe('proužek rozhovoru', () => {
  const failing = { status: 422, body: { code: 'invalid', message: 'Zpráva neprošla.' } };
  const heard = () => nativeSystem.announcements.filter((text) => text === 'Zpráva neprošla.');
  const sending = (write: () => Reply | Promise<Reply>) => open((request) => (request.path.startsWith(MESSAGES_PATH) ? write() : empty));

  it('chyba, která už byla vidět, pod místností zůstane a po návratu se neohlásí znovu', async () => {
    const { screen } = await sending(() => failing);
    await typeAndSend(screen, 'Ahoj');
    expect(heard()).toHaveLength(1);

    await cover();
    expect(textsOf(screen)).toContain('Zpráva neprošla.');
    await uncover();
    await settle();
    await cover();
    await uncover();
    await settle();

    expect(textsOf(screen)).toContain('Zpráva neprošla.');
    expect(heard()).toHaveLength(1);
  });

  it('chyba vzniklá pod místností počká na návrat, ohlásí se jednou a další cyklus to nezmění', async () => {
    let finish: (reply: Reply) => void = () => undefined;
    const { screen } = await sending(() => new Promise<Reply>((resolve) => (finish = resolve)));
    await typeAndSend(screen, 'Ahoj');
    await cover();

    await act(async () => finish(failing));
    await settle();
    expect(textsOf(screen)).not.toContain('Zpráva neprošla.');
    expect(heard()).toHaveLength(0);

    await uncover();
    await settle();
    expect(textsOf(screen)).toContain('Zpráva neprošla.');
    expect(heard()).toHaveLength(1);

    await cover();
    await uncover();
    await settle();

    expect(heard()).toHaveLength(1);
  });
});
