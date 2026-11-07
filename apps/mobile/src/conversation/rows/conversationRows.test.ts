import { expect, it, vi } from 'vitest';
import { blockSamples } from '../blocks/stories/blockSamples';
import type { ConversationDay, ConversationEntry } from '../conversationSource';
import { heldBlocks, isSpeaking, seenLimit } from './blockReveal';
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

const views = (rows: ReturnType<typeof conversationRows>) => rows.map((row) => [row.view, row.seq]);

it('v pořadí ze serveru (zpráva, blok, věta) jde věta nad blok, klíč věty zůstává', () => {
  const rows = conversationRows([page([entry(1, 'tradesman', 'Co mám zítra?'), blockEntry(2, 'turn-1'), blockEntry(3, 'turn-1'), entry(4, 'assistant', 'Zítra máš dva termíny.', 'turn-1')], { changes: null })], null, 4);

  expect(views(rows)).toEqual([['tradesman', 1], ['assistant', 4], ['block', 2], ['block', 3]]);
});

it('blok nepřejde přes jiný tah: bez věty zůstává na svém místě', () => {
  const rows = conversationRows(
    [page([blockEntry(1, 'turn-1'), entry(2, 'tradesman', 'A dál?'), blockEntry(3, 'turn-2'), entry(4, 'assistant', 'Tady.', 'turn-2')], { changes: null })],
    null,
    4,
  );

  expect(views(rows)).toEqual([['block', 1], ['tradesman', 2], ['assistant', 4], ['block', 3]]);
});

it('rozepsaná věta a její hotový záznam mají stejný klíč, i když blok přijde uprostřed psaní', () => {
  const draft = { turnId: 'turn-1', text: 'Zítra', afterSeq: 0, closed: false };
  const streaming = conversationRows([page([blockEntry(1, 'turn-1')], { changes: null })], draft, 0);
  const stored = conversationRows([page([blockEntry(1, 'turn-1'), entry(2, 'assistant', 'Zítra máš dva termíny.', 'turn-1')], { changes: null })], null, 0);
  const sentenceKey = (rows: typeof streaming) => rows.find((row) => row.view === 'assistant')?.key;

  expect(sentenceKey(streaming)).toBeDefined();
  expect(sentenceKey(streaming)).toBe(sentenceKey(stored));
});

it('rozepsaná věta je nad blokem svého tahu, cizí blok zůstává nad ní', () => {
  const draft = { turnId: 'turn-2', text: 'Zítra', afterSeq: 0, closed: false };
  const rows = conversationRows([page([blockEntry(1, 'turn-1'), blockEntry(2, 'turn-2')], { changes: null })], draft, 0);

  expect(views(rows)).toEqual([['block', 1], ['assistant', undefined], ['block', 2]]);
});

it('blok druhu, který aplikace nezná, se přeskočí (novější server)', () => {
  const unknown = { ...entry(2, 'assistant', null, 'turn-1'), kind: 'block', block: { type: 'something_new', slots: {} } } as unknown as ConversationEntry;
  const rows = conversationRows([page([entry(1, 'assistant', 'Haló.'), unknown], { changes: null })], null, 2);

  expect(views(rows)).toEqual([['assistant', 1]]);
});

const nothingSaid = new Map<string, string>();
const noneEnded = new Set<string>();
const heldSeqs = (rows: ReturnType<typeof conversationRows>, said: ReadonlyMap<string, string> = nothingSaid, ended: ReadonlySet<string> = noneEnded) =>
  heldBlocks(rows, said, ended).map((row) => row.seq);

it('karta z otevření rozhovoru a blok mimo tah nečekají', () => {
  expect(heldSeqs(conversationRows([page([blockEntry(1, 'turn-1')])], null, 1))).toEqual([]);
  expect(heldSeqs(conversationRows([page([blockEntry(2, null)])], null, 1))).toEqual([]);
});

it('nová karta čeká, dokud Bára nedořekne větu svého tahu', () => {
  const rows = conversationRows([page([entry(1, 'tradesman', 'Co mám?'), blockEntry(2, 'turn-1'), entry(3, 'assistant', 'Zítra máš dva termíny.', 'turn-1')], { changes: null })], null, 1);
  const sentence = rows.find((row) => row.view === 'assistant');

  expect(sentence && isSpeaking(sentence, nothingSaid)).toBe(true);
  expect(heldSeqs(rows)).toEqual([2]);
  expect(heldSeqs(rows, new Map([[sentence?.key ?? '', 'Zítra máš dva termíny.']]))).toEqual([]);
});

it('karta tahu bez věty čeká na konec tahu, rozepsaná věta ji drží i po něm', () => {
  const noSentence = conversationRows([page([blockEntry(2, 'turn-1')], { changes: null })], null, 1);
  const writing = conversationRows([page([blockEntry(2, 'turn-1')], { changes: null })], { turnId: 'turn-1', text: 'Zítra', afterSeq: 1, closed: false }, 1);

  expect(heldSeqs(noSentence)).toEqual([2]);
  expect(heldSeqs(noSentence, nothingSaid, new Set(['turn-1']))).toEqual([]);
  expect(heldSeqs(writing, nothingSaid, new Set(['turn-1']))).toEqual([2]);
});

it('karta, která už prošla, se znovu nedrží, i když je věta zase rozepsaná', () => {
  const rows = conversationRows([page([blockEntry(2, 'turn-1')], { changes: null })], { turnId: 'turn-1', text: 'Zítra', afterSeq: 1, closed: false }, 1);

  expect(heldBlocks(rows, nothingSaid, noneEnded, new Set(['entry-2']))).toEqual([]);
});

it('hlásit se smí jen to, co je před nejstarší drženou kartou', () => {
  const rows = conversationRows([page([blockEntry(4, 'turn-1'), blockEntry(6, 'turn-2')], { changes: null })], null, 1);

  expect(seenLimit(heldBlocks(rows, nothingSaid, noneEnded))).toBe(3);
  expect(seenLimit([])).toBe(Number.POSITIVE_INFINITY);
});
