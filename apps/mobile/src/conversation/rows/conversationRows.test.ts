import { expect, it, vi } from 'vitest';
import { blockSamples } from '../blocks/stories/blockSamples';
import type { ConversationDay, ConversationEntry } from '../conversationSource';
import { conversationRows } from './conversationRows';

vi.mock('react-native', async () => (await import('../../testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('../../testSupport/nativeMock')).svgMock);
vi.mock('../../ui/icon/Icon', async () => (await import('../../testSupport/nativeMock')).iconMock);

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
});

const page = (entries: ConversationEntry[], overrides: Partial<ConversationDay> = {}): ConversationDay => ({
  date: '2026-11-06',
  entries,
  previous_day: null,
  changes: { seen_seq: null, seen_on: null, things: 0, waiting: 0, sentence: 'Od včera se nic nezměnilo.' },
  ...overrides,
});

const blockEntry = (seq: number, turn: string | null) => ({ ...entry(seq, 'assistant', null, turn), kind: 'block', block: blockSamples.day });

it('blok je řádek pohledu „block“ s dneškem firmy; záznam bez textu i bloku se přeskočí', () => {
  const rows = conversationRows([page([entry(1, 'assistant', 'Zítra máš dva termíny.'), blockEntry(2, null), entry(3, 'assistant', null)], { date: '2026-11-06' })], null, 3);

  expect(rows.map((row) => row.view)).toEqual(['assistant', 'assistant', 'block']);
  expect(rows[2]).toMatchObject({ key: 'entry-2', block: blockSamples.day, today: '2026-11-06', arriving: false, seq: 2 });
});

it('blok v tahu nemění klíč rozepsané věty téhož tahu ani jejího hotového záznamu', () => {
  const streaming = conversationRows([page([blockEntry(1, 'turn-1')])], { turnId: 'turn-1', text: 'Zítra', afterSeq: 0, closed: false }, 0);
  const stored = conversationRows([page([blockEntry(1, 'turn-1'), entry(2, 'assistant', 'Zítra máš dva termíny.', 'turn-1')])], null, 0);

  expect(streaming.map((row) => row.key)).toEqual(['changes-2026-11-06', 'entry-1', 'turn-1:0']);
  expect(stored.map((row) => row.key)).toEqual(['changes-2026-11-06', 'entry-1', 'turn-1:0']);
});
