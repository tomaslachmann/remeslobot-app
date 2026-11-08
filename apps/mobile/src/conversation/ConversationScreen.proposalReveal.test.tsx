import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { ENTRIES_PATH, entry, open, page, requests, SEEN_PATH } from '../testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem, setReduceMotion } from '../testSupport/nativeMock';
import { buttonNamed, byType, tap, textsOf, unmountAll } from '../testSupport/renderNative';
import { blockSamples } from './blocks/stories/blockSamples';
import type { ConversationEntry } from './conversationSource';
import { SEEN_AFTER_MS } from './seen/useReportSeen';
import { DRAFT_SILENCE_MS } from './useConversation';

vi.mock('react-native', async () => (await import('../testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('../testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('../testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('../testSupport/nativeMock')).routerMock);
vi.mock('../ui/icon/Icon', async () => (await import('../testSupport/nativeMock')).iconMock);
vi.mock('../services/ServicesContext', async () => (await import('../testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  vi.useRealTimers();
  await unmountAll();
});

const TURN = 'turn-1';
const SENTENCE = 'Zákazník napsal kvůli pátku.';
const ARRIVED = 'Mám na tebe otázku.';
const appointment = {
  id: 'p-term',
  type: 'question',
  status: 'pending',
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-06T09:00:00Z',
  room_id: null,
  turn_id: TURN,
  appointments: [],
  payload: { kind: 'appointment_request', appointment_id: 'a-1', version: 3 },
  answer_options: [{ option: 'confirm' }, { option: 'propose' }, { option: 'decline' }],
};
const opening = entry(1, 'tradesman', 'Co pátek?');
const reference = (seq: number, turn: string | null): ConversationEntry => ({ ...entry(seq, 'assistant', null, turn), kind: 'proposal_ref', proposal_id: appointment.id });
const sentence = entry(3, 'assistant', SENTENCE, TURN);

const elapse = async (ms: number, steps = 10) => {
  for (let step = 0; step < steps; step++) await act(async () => vi.advanceTimersByTimeAsync(ms / steps));
};

/** Rozhovor se zprávou řemeslníka; server má navíc záznamy `stored()` a návrhy `shown()`, jak přibývají. */
async function conversation(stored: () => readonly ConversationEntry[], shown: () => unknown[], first: readonly ConversationEntry[] = [opening]) {
  const { screen, socket, server } = await open(
    (request) =>
      request.path === ENTRIES_PATH
        ? { status: 200, body: { entries: stored().filter((row) => row.seq > Number(request.query.after_seq)) } }
        : { status: 200, body: page([...first], { changes: null }) },
    () => ({ status: 200, body: { proposals: shown() } }),
  );
  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
  const added = async (seq: number) => {
    await act(async () => socket.emit({ type: 'entry_added', seq }));
    await elapse(50);
  };
  const event = async (type: 'text_delta' | 'done' | 'error', fields: object = {}) => {
    await act(async () => socket.emit({ type: 'turn_event', turn_id: TURN, event: { type, ...fields } as never }));
    await elapse(50);
  };
  const raised = async () => {
    await act(async () => socket.emit({ type: 'proposal_raised' }));
    await elapse(50);
  };

  return { screen, server, socket, added, event, raised };
}

const cardOf = (screen: TestInstance) => buttonNamed(screen, 'Potvrdit');

it('karta návrhu čeká, až Bára dořekne větu svého tahu; čtečka ji ohlásí až po větě', async () => {
  let stored: ConversationEntry[] = [];
  let shown: unknown[] = [];
  const { screen, added, event } = await conversation(
    () => stored,
    () => shown,
  );
  await event('text_delta', { text: 'Zákazník napsal ' });

  shown = [appointment];
  stored = [reference(2, TURN)];
  await added(2);
  expect(cardOf(screen)).toBeUndefined();
  expect(nativeSystem.announcements).toEqual([]);

  await event('text_delta', { text: 'kvůli pátku.' });
  await event('done', { stop_reason: 'end_turn' });
  stored = [reference(2, TURN), sentence];
  await added(3);
  expect(cardOf(screen)).toBeUndefined();
  expect(nativeSystem.announcements).toEqual([SENTENCE]);

  await elapse(10_000, 40);
  const texts = textsOf(screen);
  expect(cardOf(screen)).toBeDefined();
  expect(texts.lastIndexOf('pátku.')).toBeLessThan(texts.indexOf('Žádost o termín'));
  expect(nativeSystem.announcements).toEqual([SENTENCE, ARRIVED]);
  expect(nativeSystem.queuedAnnouncements).toEqual([ARRIVED]);
});

it.each([
  ['běžné tempo', false],
  ['Omezit pohyb', true],
])('záznam věty přijde až po konci tahu (%s): karta se nezdrží, čtečka řekne větu a pak otázku za ní', async (_tempo, reduced) => {
  setReduceMotion(reduced);
  let stored: ConversationEntry[] = [];
  let shown: unknown[] = [];
  const { screen, added, event } = await conversation(
    () => stored,
    () => shown,
  );
  await event('text_delta', { text: SENTENCE });
  shown = [appointment];
  stored = [reference(2, TURN)];
  await added(2);
  await event('done', { stop_reason: 'end_turn' });
  await elapse(10_000, 40);

  expect(cardOf(screen)).toBeDefined();
  expect(nativeSystem.announcements).toEqual([]);

  stored = [reference(2, TURN), sentence];
  await added(3);

  expect(nativeSystem.announcements).toEqual([SENTENCE, ARRIVED]);
  expect(nativeSystem.queuedAnnouncements).toEqual([ARRIVED]);
});

it('záznam věty nepřijde: po tichu čtečka otázku přece ohlásí', async () => {
  let stored: ConversationEntry[] = [];
  let shown: unknown[] = [];
  const { screen, added, event } = await conversation(
    () => stored,
    () => shown,
  );
  await event('text_delta', { text: SENTENCE });
  shown = [appointment];
  stored = [reference(2, TURN)];
  await added(2);
  await event('done', { stop_reason: 'end_turn' });
  await elapse(10_000, 40);
  expect(cardOf(screen)).toBeDefined();
  expect(nativeSystem.announcements).toEqual([]);

  await elapse(DRAFT_SILENCE_MS + 100, 40);

  expect(nativeSystem.announcements).toEqual([ARRIVED]);
});

it.each([
  ['záznam věty přijde', true],
  ['záznam věty nepřijde a tah zmlkne', false],
])('karta vyřízená během čekání na ohlášení: čtečka se na ni už neptá (%s)', async (_case, recorded) => {
  let stored: ConversationEntry[] = [];
  let shown: unknown[] = [];
  const { screen, added, event } = await conversation(
    () => stored,
    () => shown,
  );
  await event('text_delta', { text: SENTENCE });
  shown = [appointment];
  stored = [reference(2, TURN)];
  await added(2);
  await event('done', { stop_reason: 'end_turn' });
  await elapse(10_000, 40);
  expect(nativeSystem.announcements).toEqual([]);

  shown = [];
  await tap(cardOf(screen));
  await elapse(50);
  expect(nativeSystem.announcements).toEqual(['Tvoje odpověď: Potvrdit']);

  if (recorded) {
    stored = [reference(2, TURN), sentence];
    await added(3);
  } else await elapse(DRAFT_SILENCE_MS + 100, 40);

  expect(nativeSystem.announcements).not.toContain(ARRIVED);
  expect(textsOf(screen)).toContain('Tvoje odpověď: Potvrdit');
});

it('blok a návrhy v jednom tahu bez věty: ohlášení se řadí za sebou a nepřeruší se', async () => {
  const other = { ...appointment, id: 'p-other', created_at: '2026-11-06T10:00:00Z' };
  const card = { ...entry(4, 'assistant', null, TURN), kind: 'block', block: blockSamples.day } as ConversationEntry;
  const otherReference = { ...entry(3, 'assistant', null, TURN), kind: 'proposal_ref', proposal_id: other.id } as ConversationEntry;
  let stored: ConversationEntry[] = [];
  let shown: unknown[] = [];
  const { added, event } = await conversation(
    () => stored,
    () => shown,
  );
  shown = [appointment, other];
  stored = [reference(2, TURN), otherReference, card];
  await added(4);
  expect(nativeSystem.announcements).toEqual([]);

  await event('done', { stop_reason: 'end_turn' });

  expect(nativeSystem.queuedAnnouncements).toEqual(['Tady máš ten den v kalendáři.', ARRIVED, ARRIVED]);
});

it('tah bez věty: karta návrhu počká na konec tahu a pak ji čtečka ohlásí', async () => {
  let stored: ConversationEntry[] = [];
  let shown: unknown[] = [];
  const { screen, added, event } = await conversation(
    () => stored,
    () => shown,
  );
  await event('done', { stop_reason: 'tool_call' });

  shown = [appointment];
  stored = [reference(2, TURN)];
  await added(2);
  expect(cardOf(screen)).toBeUndefined();
  expect(nativeSystem.announcements).toEqual([]);

  await event('done', { stop_reason: 'end_turn' });

  expect(cardOf(screen)).toBeDefined();
  expect(nativeSystem.announcements).toEqual([ARRIVED]);
});

it('stream mlčí a věta nepřijde: po tichu se karta návrhu ukáže', async () => {
  let shown: unknown[] = [];
  const { screen, added } = await conversation(
    () => [reference(2, TURN)],
    () => shown,
  );
  shown = [appointment];
  await added(2);
  expect(cardOf(screen)).toBeUndefined();

  await elapse(DRAFT_SILENCE_MS + 100, 40);

  expect(cardOf(screen)).toBeDefined();
});

it('držený návrh, který ze seznamu zmizí, se neukáže a nic neohlásí', async () => {
  let stored: ConversationEntry[] = [];
  let shown: unknown[] = [];
  const { screen, added, event } = await conversation(
    () => stored,
    () => shown,
  );
  shown = [appointment];
  stored = [reference(2, TURN)];
  await added(2);
  expect(cardOf(screen)).toBeUndefined();

  shown = [];
  stored = [reference(2, TURN), entry(3, 'tradesman', 'A co dál?')];
  await added(3);
  await event('done', { stop_reason: 'end_turn' });

  expect(cardOf(screen)).toBeUndefined();
  expect(textsOf(screen)).not.toContain('Už vyřízeno.');
  expect(nativeSystem.announcements).toEqual([]);
});

it('návrh bez tahu nečeká', async () => {
  let stored: ConversationEntry[] = [];
  let shown: unknown[] = [];
  const { screen, added } = await conversation(
    () => stored,
    () => shown,
  );

  shown = [{ ...appointment, turn_id: null }];
  stored = [reference(2, null)];
  await added(2);
  expect(cardOf(screen)).toBeDefined();
});

it('návrh z tahu, který rozhovor nezná (zákazník, Hlídač), nečeká: věta k němu nepřijde', async () => {
  let shown: unknown[] = [];
  const { screen, raised } = await conversation(
    () => [],
    () => shown,
  );

  shown = [appointment];
  await raised();

  expect(cardOf(screen)).toBeDefined();
  expect(nativeSystem.announcements).toEqual([ARRIVED]);
});

it('karta tahu bez záznamu v rozhovoru čeká pod rozepsanou větou svého tahu, dokud ji Bára nedořekne (#651)', async () => {
  let stored: ConversationEntry[] = [];
  let shown: unknown[] = [];
  const { screen, added, event, raised } = await conversation(
    () => stored,
    () => shown,
  );
  await event('text_delta', { text: 'Zákazník napsal ' });

  shown = [appointment];
  await raised();
  expect(cardOf(screen)).toBeUndefined();
  expect(nativeSystem.announcements).toEqual([]);

  await event('text_delta', { text: 'kvůli pátku.' });
  await event('done', { stop_reason: 'end_turn' });
  stored = [sentence];
  await added(3);
  expect(cardOf(screen)).toBeUndefined();

  await elapse(10_000, 40);
  const texts = textsOf(screen);
  expect(cardOf(screen)).toBeDefined();
  expect(texts.lastIndexOf('pátku.')).toBeLessThan(texts.indexOf('Žádost o termín'));
  expect(nativeSystem.announcements).toEqual([SENTENCE, ARRIVED]);
});

it('tah začne voláním nástroje bez textu: karta bez záznamu čeká na větu a stojí pod ní (#651)', async () => {
  let stored: ConversationEntry[] = [];
  let shown: unknown[] = [];
  const { screen, added, event, raised } = await conversation(
    () => stored,
    () => shown,
  );
  await event('done', { stop_reason: 'tool_call' });

  shown = [appointment];
  await raised();
  await elapse(10_000, 40);
  expect(cardOf(screen)).toBeUndefined();
  expect(nativeSystem.announcements).toEqual([]);

  await event('text_delta', { text: SENTENCE });
  await event('done', { stop_reason: 'end_turn' });
  stored = [sentence];
  await added(3);
  expect(cardOf(screen)).toBeUndefined();

  await elapse(10_000, 40);
  const texts = textsOf(screen);
  expect(cardOf(screen)).toBeDefined();
  expect(texts.lastIndexOf('pátku.')).toBeLessThan(texts.indexOf('Žádost o termín'));
  expect(nativeSystem.announcements).toEqual([SENTENCE, ARRIVED]);
});

it.each([
  ['záznam věty přijde', false],
  ['tah dál streamuje', true],
])('karta držená pod rozepsanou větou se po obnovení spojení neukáže ani neohlásí dřív než věta (%s)', async (_case, streams) => {
  let stored: ConversationEntry[] = [];
  let shown: unknown[] = [];
  const { screen, socket, added, event, raised } = await conversation(
    () => stored,
    () => shown,
  );
  await event('text_delta', { text: 'Zákazník napsal ' });
  shown = [appointment];
  await raised();
  expect(cardOf(screen)).toBeUndefined();

  await act(async () => socket.opened());
  await elapse(50);
  expect(cardOf(screen)).toBeUndefined();
  expect(nativeSystem.announcements).toEqual([]);

  if (streams) {
    await event('text_delta', { text: SENTENCE });
    expect(cardOf(screen)).toBeUndefined();
    await event('done', { stop_reason: 'end_turn' });
  }
  stored = [sentence];
  await added(3);
  expect(nativeSystem.announcements).toEqual([SENTENCE]);

  await elapse(10_000, 40);
  const texts = textsOf(screen);
  expect(cardOf(screen)).toBeDefined();
  expect(texts.lastIndexOf('pátku.')).toBeLessThan(texts.indexOf('Žádost o termín'));
  expect(nativeSystem.announcements).toEqual([SENTENCE, ARRIVED]);
});

it('návrh z otevření rozhovoru na větu nečeká a čtečka ho neohlásí', async () => {
  const { screen } = await conversation(
    () => [],
    () => [appointment],
    [opening, reference(2, TURN)],
  );

  expect(cardOf(screen)).toBeDefined();
  expect(nativeSystem.announcements).toEqual([]);
});

it('co se jednou ukázalo, znovu nezmizí: pozdější záznam v tahu kartu neschová ani znovu neohlásí', async () => {
  let stored: ConversationEntry[] = [];
  const { screen, added, event } = await conversation(
    () => stored,
    () => [appointment],
  );
  expect(cardOf(screen)).toBeDefined();

  await event('text_delta', { text: 'Zákazník' });
  stored = [reference(2, TURN)];
  await added(2);

  expect(cardOf(screen)).toBeDefined();
  expect(nativeSystem.announcements).toEqual([]);
});

const visible = (screen: TestInstance, ...seqs: number[]) =>
  act(async () => byType(screen, 'FlatList')[0]?.props.onViewableItemsChanged({ viewableItems: seqs.map((seq) => ({ item: { seq } })) }));

it('věta, pod kterou karta návrhu ještě čeká, se nehlásí jako viděná', async () => {
  const long = entry(3, 'assistant', Array.from({ length: 40 }, (_, word) => `slovo${word}`).join(' '), TURN);
  let stored: ConversationEntry[] = [reference(2, TURN)];
  let shown: unknown[] = [];
  const { screen, server, added } = await conversation(
    () => stored,
    () => shown,
  );
  shown = [appointment];
  await added(2);
  stored = [reference(2, TURN), long];
  await added(3);
  expect(cardOf(screen)).toBeUndefined();

  await visible(screen, 1, 3);
  await elapse(SEEN_AFTER_MS * 2);

  expect(requests(server, 'PUT', SEEN_PATH).map((request) => request.body)).toEqual([{ seq: 1 }]);
});
