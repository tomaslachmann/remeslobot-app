import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { ENTRIES_PATH, entry, open, page } from '@/testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem, setAppState } from '@/testSupport/nativeMock';
import { buttonNamed, textsOf, unmountAll } from '@/testSupport/renderNative';
import { blockSamples } from './blocks/stories/blockSamples';
import type { ConversationEntry } from './conversationSource';
import { DRAFT_SILENCE_MS } from './useConversation';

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
const reference: ConversationEntry = { ...entry(2, 'assistant', null, TURN), kind: 'proposal_ref', proposal_id: appointment.id };
const dayBlock = { ...entry(2, 'assistant', null, TURN), kind: 'block', block: blockSamples.day } as ConversationEntry;
const sentence = entry(3, 'assistant', SENTENCE, TURN);
const BLOCK_ARRIVED = 'Tady máš ten den v kalendáři.';

const elapse = async (ms: number, steps = 10) => {
  for (let step = 0; step < steps; step++) await act(async () => vi.advanceTimersByTimeAsync(ms / steps));
};

/** Rozhovor nad falešným serverem. Jako v aplikaci se spojení nejdřív poprvé otevře; `connected: false`: první pokus teprve poběží. */
async function conversation(connected = true) {
  const server = { stored: [] as ConversationEntry[], shown: [] as unknown[] };
  const { screen, socket } = await open(
    (request) =>
      request.path === ENTRIES_PATH
        ? { status: 200, body: { entries: server.stored.filter((row) => row.seq > Number(request.query.after_seq)) } }
        : { status: 200, body: page([opening], { changes: null }) },
    () => ({ status: 200, body: { proposals: server.shown } }),
  );
  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
  if (connected) await act(async () => socket.opened());
  await elapse(50);
  const event = async (type: 'text_delta' | 'done' | 'error', fields: object = {}, turn = TURN) => {
    await act(async () => socket.emit({ type: 'turn_event', turn_id: turn, event: { type, ...fields } as never }));
    await elapse(50);
  };
  const reconnect = async () => {
    await act(async () => socket.dropped());
    await elapse(50);
    await act(async () => socket.opened());
    await elapse(50);
  };
  const raised = async () => {
    await act(async () => socket.emit({ type: 'proposal_raised' }));
    await elapse(50);
  };
  const added = async (seq: number) => {
    await act(async () => socket.emit({ type: 'entry_added', seq }));
    await elapse(50);
  };
  const sentenceArrives = async (before: readonly ConversationEntry[]) => {
    server.stored = [...before, sentence];
    await added(3);
  };

  return { screen, server, socket, event, reconnect, raised, added, sentenceArrives };
}

const hasProposal = (screen: TestInstance) => buttonNamed(screen, 'Potvrdit') !== undefined;
const hasBlock = (screen: TestInstance) => textsOf(screen).includes('Pátek 30. října');
const speak = () => elapse(10_000, 40);
const END = { stop_reason: 'end_turn' };

type Setup = Awaited<ReturnType<typeof conversation>>;

const variants: readonly [string, (setup: Setup) => Promise<void>, (screen: TestInstance) => boolean, readonly ConversationEntry[], readonly string[]][] = [
  [
    'návrh se záznamem',
    async ({ server, added }) => {
      server.shown = [appointment];
      server.stored = [reference];
      await added(2);
    },
    hasProposal,
    [reference],
    [SENTENCE, ARRIVED],
  ],
  [
    'návrh bez záznamu',
    async ({ server, raised }) => {
      server.shown = [appointment];
      await raised();
    },
    hasProposal,
    [],
    [SENTENCE, ARRIVED],
  ],
  [
    'blok',
    async ({ server, added }) => {
      server.stored = [dayBlock];
      await added(2);
    },
    hasBlock,
    [dayBlock],
    [SENTENCE],
  ],
];

it.each(variants)('výpadek a konec tahu před záznamem věty: %s se neukáže ani neohlásí dřív než věta', async (_name, cardArrives, visible, before, heard) => {
  const setup = await conversation();
  const { screen, event, reconnect, sentenceArrives } = setup;
  await event('text_delta', { text: 'Zákazník napsal ' });
  await cardArrives(setup);
  expect(visible(screen)).toBe(false);

  await reconnect();
  await event('done', END);
  await speak();
  expect(visible(screen)).toBe(false);
  expect(nativeSystem.announcements).toEqual([]);

  await sentenceArrives(before);
  expect(visible(screen)).toBe(false);
  expect(nativeSystem.announcements).toEqual([SENTENCE]);

  await speak();
  expect(visible(screen)).toBe(true);
  expect(nativeSystem.announcements).toEqual(heard);
});

it.each([
  ['po výpadku', true],
  ['po nepovedených pokusech o první spojení', false],
])('tah běžel bez spojení a stream ukáže jen jeho konec (%s): karta čeká na větu', async (_case, connected) => {
  const { screen, server, event, reconnect, added, sentenceArrives } = await conversation(connected);
  await reconnect();
  server.shown = [appointment];
  server.stored = [reference];
  await added(2);
  await event('done', END);
  await speak();
  expect(hasProposal(screen)).toBe(false);
  expect(nativeSystem.announcements).toEqual([]);

  await sentenceArrives([reference]);
  await speak();

  expect(hasProposal(screen)).toBe(true);
  expect(nativeSystem.announcements).toEqual([SENTENCE, ARRIVED]);
});

it('konec tahu přišel těsně před výpadkem a ten smazal rozepsanou větu: karta čeká na záznam', async () => {
  const { screen, server, event, reconnect, raised, sentenceArrives } = await conversation();
  await event('text_delta', { text: Array.from({ length: 40 }, (_, word) => `slovo${word}`).join(' ') });
  server.shown = [appointment];
  await raised();
  await event('done', END);
  expect(hasProposal(screen)).toBe(false);

  await reconnect();
  await speak();
  expect(hasProposal(screen)).toBe(false);
  expect(nativeSystem.announcements).toEqual([]);

  await sentenceArrives([]);
  await speak();

  expect(hasProposal(screen)).toBe(true);
  expect(nativeSystem.announcements).toEqual([SENTENCE, ARRIVED]);
});

it('tah bez věty po výpadku kartu navždy nedrží: po tichu se ukáže a ohlásí', async () => {
  const { screen, server, event, reconnect, added } = await conversation();
  await event('done', { stop_reason: 'tool_call' });
  server.stored = [dayBlock];
  await added(2);
  expect(hasBlock(screen)).toBe(false);

  await reconnect();
  await event('done', END);
  await speak();
  expect(hasBlock(screen)).toBe(false);

  await elapse(DRAFT_SILENCE_MS + 1_000, 40);

  expect(hasBlock(screen)).toBe(true);
  expect(nativeSystem.announcements).toEqual([BLOCK_ARRIVED]);
});

it('chyba tahu po výpadku kartu pustí hned: věta nepřijde', async () => {
  const { screen, server, event, reconnect, added } = await conversation();
  await event('text_delta', { text: 'Zákazník' });
  server.stored = [dayBlock];
  await added(2);
  await reconnect();
  expect(hasBlock(screen)).toBe(false);

  await event('error', { category: 'provider', message: 'x' });

  expect(hasBlock(screen)).toBe(true);
});

it('tah po výpadku, který voláním nástroje ukázal, že žije: konec bez textu kartu pustí hned', async () => {
  const { screen, server, event, reconnect, added } = await conversation();
  await reconnect();
  await event('done', { stop_reason: 'tool_call' });
  server.stored = [dayBlock];
  await added(2);
  expect(hasBlock(screen)).toBe(false);

  await event('done', END);

  expect(hasBlock(screen)).toBe(true);
  expect(nativeSystem.announcements).toEqual([BLOCK_ARRIVED]);
});

it('výpadek a tah dál píše: zlomek věty kartu nepustí, ta čeká na záznam celé věty', async () => {
  const { screen, server, event, reconnect, raised, sentenceArrives } = await conversation();
  await event('text_delta', { text: 'Zákazník napsal kvůli ' });
  server.shown = [appointment];
  await raised();
  await reconnect();
  await event('text_delta', { text: 'pátku.' });
  await event('done', END);
  await speak();

  expect(hasProposal(screen)).toBe(false);
  expect(nativeSystem.announcements).toEqual([]);

  await sentenceArrives([]);
  await speak();

  expect(hasProposal(screen)).toBe(true);
  expect(nativeSystem.announcements).toEqual([SENTENCE, ARRIVED]);
});

it('opakovaný výpadek: tah, který po prvním ukázal, že žije, po druhém kartu před větou nepustí', async () => {
  const { screen, server, event, reconnect, added, sentenceArrives } = await conversation();
  await reconnect();
  await event('done', { stop_reason: 'tool_call' });
  server.stored = [dayBlock];
  await added(2);
  expect(hasBlock(screen)).toBe(false);

  await reconnect();
  await event('done', END);
  await speak();
  expect(hasBlock(screen)).toBe(false);
  expect(nativeSystem.announcements).toEqual([]);

  await sentenceArrives([dayBlock]);
  await speak();

  expect(hasBlock(screen)).toBe(true);
  expect(nativeSystem.announcements).toEqual([SENTENCE]);
});

it('návrat z pozadí je výpadek: konec tahu kartu před větou nepustí', async () => {
  const { screen, server, socket, event, raised, sentenceArrives } = await conversation();
  await event('text_delta', { text: 'Zákazník napsal ' });
  server.shown = [appointment];
  await raised();
  await act(async () => setAppState('background'));
  await act(async () => setAppState('active'));
  await act(async () => socket.opened());
  await elapse(50);
  await event('done', END);
  await speak();
  expect(hasProposal(screen)).toBe(false);
  expect(nativeSystem.announcements).toEqual([]);

  await sentenceArrives([]);
  await speak();

  expect(hasProposal(screen)).toBe(true);
  expect(nativeSystem.announcements).toEqual([SENTENCE, ARRIVED]);
});

it('bez výpadku se karta chová jako dřív: po doběhnutí věty se ukáže, i když záznam ještě nepřišel', async () => {
  const { screen, server, event, raised, sentenceArrives } = await conversation();
  await event('text_delta', { text: SENTENCE });
  server.shown = [appointment];
  await raised();
  expect(hasProposal(screen)).toBe(false);

  await event('done', END);
  await speak();
  expect(hasProposal(screen)).toBe(true);
  expect(nativeSystem.announcements).toEqual([]);

  await sentenceArrives([]);
  expect(nativeSystem.announcements).toEqual([SENTENCE, ARRIVED]);
});

it('bez výpadku tah bez věty kartu pustí koncem tahu, první otevření spojení výpadek není', async () => {
  const { screen, server, event, added } = await conversation();
  server.stored = [dayBlock];
  await added(2);
  expect(hasBlock(screen)).toBe(false);

  await event('done', END);

  expect(hasBlock(screen)).toBe(true);
  expect(nativeSystem.announcements).toEqual([BLOCK_ARRIVED]);
});
