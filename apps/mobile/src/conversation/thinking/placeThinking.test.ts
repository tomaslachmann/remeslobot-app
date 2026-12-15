import { expect, it, vi } from 'vitest';
import { blockSamples } from '@/conversation/blocks/stories/blockSamples';
import type { ConversationDay, ConversationEntry } from '@/conversation/conversationSource';
import { conversationRows } from '@/conversation/rows/conversationRows';
import { placeThinking } from './placeThinking';
import { noThinking, type ThinkingRound, type ThinkingState } from './thinkingRound';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

const TURN = 'turn-1';
const LIVE = { text: 'Mrknu do kalendáře.', durationMs: 2_000, startedAt: 0 };

const entry = (seq: number, author: ConversationEntry['author'], text: string | null, turn: string | null = null): ConversationEntry => ({
  id: `entry-${seq}`,
  kind: 'text',
  author,
  seq,
  date: '2026-11-06',
  created_at: '2026-11-06T09:00:00Z',
  text,
  block: null,
  proposal_id: null,
  step_id: null,
  turn_id: turn,
  thinking: null,
});

const question = entry(1, 'tradesman', 'Co mám zítra?');
const answer = entry(2, 'assistant', 'Zítra máš volno.', TURN);
const card: ConversationEntry = { ...entry(2, 'assistant', null, TURN), kind: 'block', block: blockSamples.day };

const day = (...entries: ConversationEntry[]): ConversationDay => ({ date: '2026-11-06', entries, previous_day: null, changes: null, superseded_proposals: [], decided_proposals: [], absence: null });

const round = (overrides: Partial<ThinkingRound> = {}): ThinkingRound => ({
  turnId: TURN,
  sentenceSeq: 1,
  startedAt: 0,
  appearsAt: 0,
  appeared: true,
  heardAt: 0,
  thoughtAt: 0,
  answerAt: null,
  text: LIVE.text,
  words: [],
  ...overrides,
});

const placed = (pages: ConversationDay[], state: ThinkingState) => placeThinking(conversationRows(pages, null, 2), pages, state);
const views = (pages: ConversationDay[], state: ThinkingState) => placed(pages, state).map((row) => row.view);
const finished = (thought = LIVE): ThinkingState => ({ ...noThinking, finished: new Map([[TURN, thought]]) });

it('bez přemýšlení řádky zůstanou, jak jsou', () => {
  expect(views([day(question, answer)], noThinking)).toEqual(['tradesman', 'assistant']);
});

it('doběhlé přemýšlení stojí nad odpovědí a klíč nese tah', () => {
  const rows = placed([day(question, answer)], finished());

  expect(rows.map((row) => row.view)).toEqual(['tradesman', 'thinkingTrace', 'assistant']);
  expect(rows[1]).toMatchObject({ key: `thinking-${TURN}`, thought: LIVE, fresh: true, turnId: TURN });
});

it('uložené přemýšlení má přednost před živým se stejným klíčem a jen jednou', () => {
  const stored = { ...answer, thinking: { text: 'Uloženo.', duration_ms: 3_000 } };
  const rows = placed([day(question, stored)], finished());

  expect(rows.filter((row) => row.view === 'thinkingTrace')).toHaveLength(1);
  expect(rows[1]).toMatchObject({ key: `thinking-${TURN}`, thought: { text: 'Uloženo.', durationMs: 3_000 } });
});

it('po novém načtení dne se uložené ukáže bez plynulého příchodu', () => {
  const stored = { ...answer, thinking: { text: 'Uloženo.', duration_ms: 3_000 } };

  expect(placed([day(question, stored)], noThinking)[1]).toMatchObject({ view: 'thinkingTrace', fresh: false });
});

it('přemýšlení kratší než 0,4 s se v historii neukazuje', () => {
  const quick = { ...answer, thinking: { text: 'Rychle.', duration_ms: 399 } };

  expect(views([day(question, quick)], noThinking)).toEqual(['tradesman', 'assistant']);
});

it('blok má sbalený řádek u sebe a tah bez ničeho ho nemá kde ukázat', () => {
  expect(views([day(question, card)], finished())).toEqual(['tradesman', 'thinkingTrace', 'block']);
  expect(views([day(question)], finished())).toEqual(['tradesman']);
});

it('před objevením koule není řádek, po něm je koule na konci rozhovoru', () => {
  const waiting = round({ turnId: null, appeared: false, thoughtAt: null, text: '' });

  expect(views([day(question)], { ...noThinking, round: waiting })).toEqual(['tradesman']);
  expect(views([day(question)], { ...noThinking, round: { ...waiting, appeared: true } })).toEqual(['tradesman', 'thinkingStage']);
});

it('odpověď přehrávaného tahu počká, koule stojí nad první věcí tahu a sbalený řádek ještě není', () => {
  const live = { ...noThinking, round: round(), finished: new Map([[TURN, LIVE]]) };

  expect(views([day(question, answer)], live)).toEqual(['tradesman', 'thinkingStage']);
  expect(views([day(question, card)], live)).toEqual(['tradesman', 'thinkingStage', 'block']);
});
