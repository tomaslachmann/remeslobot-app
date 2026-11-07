import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { ENTRIES_PATH, entry, open, page, requests, said, SEEN_PATH } from '../testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem, setAppState } from '../testSupport/nativeMock';
import { byType, textsOf, unmountAll } from '../testSupport/renderNative';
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
const CARD = 'Pátek 30. října';
const SENTENCE = 'Zítra jsi do dvou u Svobody.';
const opening = entry(1, 'tradesman', 'Co mám zítra?');
const card = { ...entry(2, 'assistant', null, TURN), kind: 'block', block: blockSamples.day } as ConversationEntry;
const sentence = entry(3, 'assistant', SENTENCE, TURN);

const elapse = async (ms: number, steps = 10) => {
  for (let step = 0; step < steps; step++) await act(async () => vi.advanceTimersByTimeAsync(ms / steps));
};

/** Otevře rozhovor se zprávou řemeslníka; server má navíc záznamy z `stored()`, jak přibývají. */
async function conversation(stored: () => readonly ConversationEntry[]) {
  const { screen, socket, server } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: stored().filter((row) => row.seq > Number(request.query.after_seq)) } }
      : { status: 200, body: page([opening], { changes: null }) },
  );
  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
  const added = async (seq: number) => {
    await act(async () => socket.emit({ type: 'entry_added', seq }));
    await elapse(50);
  };
  const event = async (type: 'text_delta' | 'done' | 'error', fields: object = {}, turn = TURN) => {
    await act(async () => socket.emit({ type: 'turn_event', turn_id: turn, event: { type, ...fields } as never }));
    await elapse(50);
  };

  return { screen, socket, server, added, event };
}

it('karta čeká pod rozepsanou větou, až ji Bára dořekne, a rozepsaná věta se nerestartuje', async () => {
  let stored: ConversationEntry[] = [];
  const { screen, added, event } = await conversation(() => stored);
  await event('text_delta', { text: 'Zítra jsi do ' });
  const line = () => byType(screen, 'View').find((node) => node.props.accessibilityLabel?.startsWith('Bára: '));
  const before = line();

  stored = [card];
  await added(2);
  expect(textsOf(screen)).not.toContain(CARD);
  expect(line()).toBe(before);

  await event('text_delta', { text: 'dvou u Svobody.' });
  await event('done', { stop_reason: 'end_turn' });
  stored = [card, sentence];
  await added(3);
  expect(line()).toBe(before);
  expect(said(screen)).toEqual([SENTENCE]);
  expect(textsOf(screen)).not.toContain(CARD);

  await elapse(10_000, 40);
  const texts = textsOf(screen);
  expect(texts).toContain(CARD);
  expect(texts.lastIndexOf('Svobody.')).toBeLessThan(texts.indexOf(CARD));
  expect(nativeSystem.announcements).toEqual([SENTENCE]);
});

it('tah jen s kartou: po volání nástroje čeká, na konci tahu se ukáže a čtečka se to dozví', async () => {
  let stored: ConversationEntry[] = [];
  const { screen, added, event } = await conversation(() => stored);
  await event('done', { stop_reason: 'tool_call' });
  stored = [card];
  await added(2);
  expect(textsOf(screen)).not.toContain(CARD);
  expect(nativeSystem.announcements).toEqual([]);

  await event('done', { stop_reason: 'end_turn' });

  expect(textsOf(screen)).toContain(CARD);
  expect(nativeSystem.announcements).toEqual(['Tady máš ten den v kalendáři.']);
});

it('chyba tahu kartu nezahodí', async () => {
  const { screen, added, event } = await conversation(() => [card]);
  await added(2);
  expect(textsOf(screen)).not.toContain(CARD);

  await event('error', { category: 'provider', message: 'x' });

  expect(textsOf(screen)).toContain(CARD);
});

it('spojení spadne během tahu a záznamy se dočtou: karta se po tichu ukáže, věta přijde nad ni', async () => {
  let stored: ConversationEntry[] = [];
  const { screen, socket, added, event } = await conversation(() => stored);
  await event('text_delta', { text: 'Zítra jsi ' });
  await act(async () => socket.dropped());
  stored = [card];
  await act(async () => socket.opened());
  await elapse(50);
  expect(textsOf(screen)).not.toContain(CARD);

  await elapse(DRAFT_SILENCE_MS + 1_000);
  expect(textsOf(screen)).toContain(CARD);

  stored = [card, sentence];
  await added(3);
  expect(textsOf(screen)).toContain(CARD);
  await elapse(10_000, 40);
  const texts = textsOf(screen);
  expect(texts.lastIndexOf('Svobody.')).toBeLessThan(texts.indexOf(CARD));
});

it('chyba ukáže kartu a opakovaný pokus s textem ji znovu neschová', async () => {
  const { screen, added, event } = await conversation(() => [card]);
  await added(2);
  await event('error', { category: 'provider', message: 'x' });
  expect(textsOf(screen)).toContain(CARD);

  await event('text_delta', { text: 'Zítra jsi ' });

  expect(textsOf(screen)).toContain(CARD);
});

it('useknutý text, konec tahu a pak celý záznam: ukázaná karta zůstane a čtečka řekne jen větu', async () => {
  let stored: ConversationEntry[] = [card];
  const { screen, added, event } = await conversation(() => stored);
  await added(2);
  await event('text_delta', { text: 'Zítra jsi ' });
  await event('done', { stop_reason: 'end_turn' });
  await elapse(10_000, 40);
  expect(textsOf(screen)).toContain(CARD);

  stored = [card, sentence];
  await added(3);
  expect(textsOf(screen)).toContain(CARD);

  await elapse(10_000, 40);
  expect(textsOf(screen)).toContain(CARD);
  expect(nativeSystem.announcements).toEqual([SENTENCE]);
});

it('konec tahu přišel před záznamem věty: čtečka kartu neohlásí, řekne jen větu', async () => {
  let stored: ConversationEntry[] = [card];
  const { screen, added, event } = await conversation(() => stored);
  await added(2);
  await event('text_delta', { text: SENTENCE });
  await event('done', { stop_reason: 'end_turn' });
  await elapse(10_000, 40);
  expect(textsOf(screen)).toContain(CARD);
  expect(nativeSystem.announcements).toEqual([]);

  stored = [card, sentence];
  await added(3);

  expect(nativeSystem.announcements).toEqual([SENTENCE]);
});

it('konec tahu přišel a záznam věty ne: po tichu čtečka ohlásí kartu', async () => {
  const { added, event } = await conversation(() => [card]);
  await added(2);
  await event('text_delta', { text: SENTENCE });
  await event('done', { stop_reason: 'end_turn' });
  await elapse(10_000, 40);
  expect(nativeSystem.announcements).toEqual([]);

  await elapse(DRAFT_SILENCE_MS + 1_000, 60);

  expect(nativeSystem.announcements).toEqual(['Tady máš ten den v kalendáři.']);
});

it('když novější karta dostane větu, čtečka starší kartu znovu neohlásí', async () => {
  const OTHER = 'turn-2';
  const week = { ...entry(3, 'assistant', null, OTHER), kind: 'block', block: blockSamples.week } as ConversationEntry;
  let stored: ConversationEntry[] = [card];
  const { added, event } = await conversation(() => stored);
  await added(2);
  await event('done', { stop_reason: 'end_turn' });
  stored = [card, week];
  await added(3);
  await event('done', { stop_reason: 'end_turn' }, OTHER);
  stored = [card, week, entry(4, 'assistant', SENTENCE, OTHER)];
  await added(4);

  expect(nativeSystem.announcements).toEqual(['Tady máš ten den v kalendáři.', 'Tady máš ten týden v kalendáři.', SENTENCE]);
});

it('dvě karty bez věty ukázané najednou: čtečka ohlásí novější a starší už ani po její větě', async () => {
  const OTHER = 'turn-2';
  const week = { ...entry(3, 'assistant', null, OTHER), kind: 'block', block: blockSamples.week } as ConversationEntry;
  let stored: ConversationEntry[] = [card, week];
  const { added } = await conversation(() => stored);
  await added(3);
  await elapse(DRAFT_SILENCE_MS + 1_000);
  expect(nativeSystem.announcements).toEqual(['Tady máš ten týden v kalendáři.']);

  stored = [card, week, entry(4, 'assistant', SENTENCE, OTHER)];
  await added(4);
  await elapse(10_000, 40);

  expect(nativeSystem.announcements).toEqual(['Tady máš ten týden v kalendáři.', SENTENCE]);
});

const visible = (screen: Awaited<ReturnType<typeof conversation>>['screen'], ...seqs: number[]) =>
  act(async () => byType(screen, 'FlatList')[0]?.props.onViewableItemsChanged({ viewableItems: seqs.map((seq) => ({ item: { seq } })) }));

it('věta, pod kterou karta ještě čeká, se nehlásí jako viděná; po ukázání až s kartou na obrazovce', async () => {
  const long = entry(3, 'assistant', Array.from({ length: 40 }, (_, word) => `slovo${word}`).join(' '), TURN);
  let stored: ConversationEntry[] = [card];
  const { screen, server, added } = await conversation(() => stored);
  await added(2);
  stored = [card, long];
  await added(3);
  expect(textsOf(screen)).not.toContain(CARD);

  await visible(screen, 1, 3);
  await elapse(SEEN_AFTER_MS * 2);
  expect(textsOf(screen)).not.toContain(CARD);
  const seenSeqs = () => requests(server, 'PUT', SEEN_PATH).map((request) => request.body);
  expect(seenSeqs()).toEqual([{ seq: 1 }]);

  await elapse(30_000, 120);
  expect(textsOf(screen)).toContain(CARD);
  expect(seenSeqs()).toEqual([{ seq: 1 }]);

  await visible(screen, 3);
  await elapse(SEEN_AFTER_MS * 2);
  expect(seenSeqs()).toEqual([{ seq: 1 }]);

  await visible(screen, 3, 2);
  await elapse(SEEN_AFTER_MS * 2);
  expect(seenSeqs()).toEqual([{ seq: 1 }, { seq: 3 }]);
});

it('karta vyšší než obrazovka: kdo vidí jen ji, větu nad ní už minul a nahlásí se i ta', async () => {
  const { screen, server, added } = await conversation(() => [card, sentence]);
  await added(3);
  await elapse(10_000, 40);
  expect(textsOf(screen)).toContain(CARD);

  await visible(screen, 2);
  await elapse(SEEN_AFTER_MS * 2);

  expect(requests(server, 'PUT', SEEN_PATH).map((request) => request.body)).toEqual([{ seq: 3 }]);
});

/** Karta bez věty čeká nad zprávou řemeslníka, která je na obrazovce; karta sama je nad okrajem. */
async function heldAboveMessage() {
  const conversationOpen = await conversation(() => [card, entry(3, 'tradesman', 'A dál?')]);
  await conversationOpen.added(3);
  await visible(conversationOpen.screen, 3);
  await elapse(SEEN_AFTER_MS * 2);
  const seenSeqs = () => requests(conversationOpen.server, 'PUT', SEEN_PATH).map((request) => request.body);
  expect(textsOf(conversationOpen.screen)).not.toContain(CARD);
  expect(seenSeqs()).toEqual([{ seq: 1 }]);

  return { ...conversationOpen, seenSeqs };
}

it('po ukázání karty nad okrajem se zpráva na obrazovce nahlásí bez dalšího posunu', async () => {
  const { screen, event, seenSeqs } = await heldAboveMessage();

  await event('done', { stop_reason: 'end_turn' });
  await elapse(SEEN_AFTER_MS * 2);

  expect(textsOf(screen)).toContain(CARD);
  expect(seenSeqs()).toEqual([{ seq: 1 }, { seq: 3 }]);
});

it('kdo aplikaci opustil, nic dalšího nenahlásí ani po ukázání karty, ani ze seznamu; po návratu ano', async () => {
  const { screen, event, seenSeqs } = await heldAboveMessage();

  await act(async () => setAppState('background'));
  await event('done', { stop_reason: 'end_turn' });
  await elapse(SEEN_AFTER_MS * 2);
  expect(textsOf(screen)).toContain(CARD);
  expect(seenSeqs()).toEqual([{ seq: 1 }]);

  await visible(screen, 3);
  await elapse(SEEN_AFTER_MS * 2);
  expect(seenSeqs()).toEqual([{ seq: 1 }]);

  await act(async () => setAppState('active'));
  await elapse(SEEN_AFTER_MS * 2);
  expect(seenSeqs()).toEqual([{ seq: 1 }, { seq: 3 }]);
});

it('stream mlčí a věta nepřijde vůbec: karta nezmizí navždy', async () => {
  const { screen, added } = await conversation(() => [card]);
  await added(2);
  expect(textsOf(screen)).not.toContain(CARD);

  await elapse(DRAFT_SILENCE_MS + 1_000);

  expect(textsOf(screen)).toContain(CARD);
});

it('rozepsaná věta, kterou spadlé spojení usekne, kartu navždy nedrží', async () => {
  const { screen, socket, added, event } = await conversation(() => [card]);
  await added(2);
  await event('text_delta', { text: 'Zítra jsi ' });
  await act(async () => socket.dropped());

  await elapse(DRAFT_SILENCE_MS + 10_000, 60);

  expect(textsOf(screen)).toContain(CARD);
  expect(nativeSystem.announcements).toEqual(['Tady máš ten den v kalendáři.']);
});
