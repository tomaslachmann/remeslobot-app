import { expect, it, vi } from 'vitest';
import { blockSamples } from '@/conversation/blocks/stories/blockSamples';
import type { ConversationDay, ConversationEntry } from '@/conversation/conversationSource';
import type { OpenProposal } from '@/conversation/proposals/proposalModule';
import { heldCards, isSpeaking, seenLimit } from './cardReveal';
import { conversationRows, waitingCards } from './conversationRows';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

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

const page = (entries: ConversationEntry[], overrides: Partial<ConversationDay> = {}): ConversationDay => ({
  date: '2026-11-06',
  entries,
  previous_day: null,
  changes: { seen_seq: null, seen_on: null, things: 0, waiting: 0, sentence: 'Od včera se nic nezměnilo.' },
  superseded_proposals: [],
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
  heldCards(rows, said, ended).map((row) => row.seq);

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

  expect(heldCards(rows, nothingSaid, noneEnded, new Set(['entry-2']))).toEqual([]);
});

it('hlásit se smí jen to, co je před nejstarší drženou kartou', () => {
  const rows = conversationRows([page([blockEntry(4, 'turn-1'), blockEntry(6, 'turn-2')], { changes: null })], null, 1);

  expect(seenLimit(heldCards(rows, nothingSaid, noneEnded))).toBe(3);
  expect(seenLimit([])).toBe(Number.POSITIVE_INFINITY);
});

const proposalAt = (id: string, createdAt: string, turn: string | null = null): OpenProposal => ({
  id,
  status: 'pending',
  free_text_field: null,
  requires_signature: false,
  created_at: createdAt,
  room_id: null,
  turn_id: turn,
  appointments: [],
  type: 'notice',
  payload: { text: `Návrh ${id}` },
  answer_options: [{ acknowledged: true }],
});

// Záznamy mají čas s mikrosekundami, návrhy bez nich: tak to posílá server.
const said = (seq: number, author: ConversationEntry['author'], time: string, turn: string | null = null): ConversationEntry => ({
  ...entry(seq, author, `Zpráva ${seq}`, turn),
  created_at: `2026-11-06T${time}.123456Z`,
});

/** Pořadí na obrazovce: `changes`, `p:<id>`, číslo záznamu, `draft`. */
const order = (rows: ReturnType<typeof conversationRows>) =>
  rows.map((row) => {
    if (row.view === 'proposal') return `p:${row.proposal.id}`;
    if (row.seq !== undefined) return row.seq;

    return row.final ? 'changes' : 'draft';
  });

const noChanges = { changes: null };

it('zpráva po návrhu je pod ním', () => {
  const rows = conversationRows([page([said(1, 'tradesman', '09:00:00'), said(2, 'assistant', '09:00:05')], noChanges)], null, 2, [proposalAt('a', '2026-11-06T08:30:00Z')]);

  expect(order(rows)).toEqual(['p:a', 1, 2]);
});

it('návrh mezi dvěma zprávami je mezi nimi, novější než všechny je pod nimi', () => {
  const rows = conversationRows([page([said(1, 'tradesman', '09:00:00'), said(2, 'tradesman', '10:00:00')], noChanges)], null, 2, [
    proposalAt('later', '2026-11-06T11:00:00Z'),
    proposalAt('between', '2026-11-06T09:30:00Z'),
  ]);

  expect(order(rows)).toEqual([1, 'p:between', 2, 'p:later']);
});

it('čas se porovnává hodnotou, ne jako text: posun pásma návrh nepřesune', () => {
  const rows = conversationRows([page([said(1, 'tradesman', '09:00:00'), said(2, 'tradesman', '10:00:00')], noChanges)], null, 2, [proposalAt('a', '2026-11-06T10:30:00+01:00')]);

  expect(order(rows)).toEqual([1, 'p:a', 2]);
});

it('starý návrh je pod větou změn a nad první dnešní zprávou, ne ve starším dni; starší nad novějším', () => {
  const older = page([{ ...said(1, 'tradesman', '09:00:00'), date: '2026-11-05', created_at: '2026-11-05T09:00:00.123456Z' }], { date: '2026-11-05', changes: null });
  const today = page([said(2, 'tradesman', '09:00:00')]);
  const rows = conversationRows([today, older], null, 2, [proposalAt('newer', '2026-11-05T12:00:00Z'), proposalAt('oldest', '2026-11-01T12:00:00Z')]);

  expect(order(rows)).toEqual([1, 'changes', 'p:oldest', 'p:newer', 2]);
});

it('návrh drží místo: po další zprávě a po vyřízení stojí tam, kde stál', () => {
  const stored = [said(1, 'tradesman', '09:00:00'), said(2, 'tradesman', '10:00:00')];
  const open = proposalAt('a', '2026-11-06T09:30:00Z');
  const before = conversationRows([page(stored, noChanges)], null, 2, [open]);
  const after = conversationRows([page([...stored, said(3, 'tradesman', '11:00:00')], noChanges)], null, 2, [{ ...open, status: 'cancel_offered' }]);

  expect(order(before)).toEqual([1, 'p:a', 2]);
  expect(order(after)).toEqual([1, 'p:a', 2, 3]);
});

it('rozepsaná věta je úplně dole, i když návrh přišel až po začátku psaní', () => {
  const draft = { turnId: 'turn-1', text: 'Zítra', afterSeq: 1, closed: false };
  const rows = conversationRows([page([said(1, 'tradesman', '09:00:00')], noChanges)], draft, 1, [proposalAt('a', '2026-11-06T09:30:00Z')], () => true);

  expect(order(rows)).toEqual([1, 'p:a', 'draft']);
});

it('rozhovor bez záznamů návrh ukáže: pod větou změn, a bez stránek taky', () => {
  const open = [proposalAt('a', '2026-11-06T09:30:00Z')];

  expect(order(conversationRows([page([])], null, 0, open))).toEqual(['changes', 'p:a']);
  expect(order(conversationRows([], null, 0, open))).toEqual(['p:a']);
});

it('návrh bez čitelného času je vidět a nová zpráva je pod ním', () => {
  const rows = conversationRows([page([said(1, 'tradesman', '09:00:00')])], null, 1, [proposalAt('a', '')]);

  expect(order(rows)).toEqual(['changes', 'p:a', 1]);
});

it('návrh se záznamem stojí na místě záznamu, jeho čas ho nepřesune', () => {
  const reference = { ...said(2, 'assistant', '09:00:00'), text: null, kind: 'proposal_ref', proposal_id: 'a' };
  const rows = conversationRows([page([said(1, 'tradesman', '08:00:00'), reference, said(3, 'tradesman', '10:00:00')], noChanges)], null, 3, [proposalAt('a', '2026-11-06T11:00:00Z')]);

  expect(order(rows)).toEqual([1, 'p:a', 3]);
});

it('záznam ani tah ze starší stránky místo nedává: karta po načtení historie zůstane na začátku dneška', () => {
  const reference = { ...said(1, 'assistant', '09:00:00', 'turn-old'), date: '2026-11-05', created_at: '2026-11-05T09:00:00.123456Z', text: null, kind: 'proposal_ref', proposal_id: 'a' };
  const older = page([reference, { ...said(2, 'tradesman', '10:00:00'), date: '2026-11-05', created_at: '2026-11-05T10:00:00.123456Z' }], { date: '2026-11-05', changes: null });
  const today = page([said(3, 'tradesman', '09:00:00')]);
  const open = [proposalAt('a', '2026-11-05T09:00:00Z', 'turn-old')];

  expect(order(conversationRows([today], null, 3, open))).toEqual(['changes', 'p:a', 3]);
  expect(order(conversationRows([today, older], null, 3, open))).toEqual([2, 'changes', 'p:a', 3]);
});

it('návrh bez záznamu se nevejde mezi větu a kartu jejího tahu a odpověď uložená po něm je pod ním', () => {
  const stored = [said(1, 'tradesman', '09:00:00'), { ...blockEntry(2, 'turn-1'), created_at: '2026-11-06T09:00:02.123456Z' }, said(3, 'assistant', '09:00:08', 'turn-1')];
  const rows = conversationRows([page(stored, noChanges)], null, 3, [proposalAt('during', '2026-11-06T09:00:05Z'), proposalAt('after', '2026-11-06T09:00:10Z')]);

  expect(order(rows)).toEqual([1, 'p:during', 3, 2, 'p:after']);
});

const heldKeys = (rows: ReturnType<typeof conversationRows>, spoken: ReadonlyMap<string, string> = nothingSaid) => heldCards(rows, spoken, noneEnded).map(({ key }) => key);

it('návrh bez záznamu z tahu dneška stojí pod větou svého tahu a za jeho kartami, ne podle času (#651)', () => {
  const stored = [
    said(1, 'tradesman', '09:00:00'),
    { ...blockEntry(2, 'turn-1'), created_at: '2026-11-06T09:00:02.123456Z' },
    said(3, 'assistant', '09:00:08', 'turn-1'),
    said(4, 'tradesman', '09:00:20'),
  ];
  const rows = conversationRows([page(stored, noChanges)], null, 4, [proposalAt('a', '2026-11-06T09:00:05Z', 'turn-1')]);

  expect(order(rows)).toEqual([1, 3, 2, 'p:a', 4]);
});

it('karta tahu bez záznamu stojí pod rozepsanou větou a čeká, než ji Bára dořekne; pak stojí pod uloženou větou (#651)', () => {
  const draft = { turnId: 'turn-1', text: 'Zákazník napsal', afterSeq: 1, closed: false };
  const open = [proposalAt('a', '2026-11-06T09:30:00Z', 'turn-1')];
  const writing = conversationRows([page([said(1, 'tradesman', '09:00:00')], noChanges)], draft, 1, open, () => true);
  const stored = conversationRows([page([said(1, 'tradesman', '09:00:00'), said(2, 'assistant', '09:31:00', 'turn-1')], noChanges)], null, 1, open, () => true);
  const sentence = stored.find((row) => row.view === 'assistant');

  expect(order(writing)).toEqual([1, 'draft', 'p:a']);
  expect(heldKeys(writing)).toEqual(['proposal-a']);
  expect(order(stored)).toEqual([1, 2, 'p:a']);
  expect(heldKeys(stored)).toEqual(['proposal-a']);
  expect(heldKeys(stored, new Map([[sentence?.key ?? '', 'Zpráva 2']]))).toEqual([]);
});

it('karta z tahu, který rozhovor nezná (zákazník, Hlídač), stojí podle času a nečeká', () => {
  const rows = conversationRows([page([said(1, 'tradesman', '09:00:00'), said(2, 'tradesman', '10:00:00')], noChanges)], null, 2, [proposalAt('a', '2026-11-06T09:30:00Z', 'turn-customer')], () => true);

  expect(order(rows)).toEqual([1, 'p:a', 2]);
  expect(heldKeys(rows)).toEqual([]);
});

it('karta jiného tahu zůstává pod větou svého tahu, nad rozepsanou větou dalšího', () => {
  const draft = { turnId: 'turn-2', text: 'A ještě', afterSeq: 3, closed: false };
  const stored = [said(1, 'tradesman', '09:00:00'), said(2, 'assistant', '09:00:08', 'turn-1'), said(3, 'tradesman', '09:10:00')];
  const rows = conversationRows([page(stored, noChanges)], draft, 3, [proposalAt('a', '2026-11-06T09:00:05Z', 'turn-1')]);

  expect(order(rows)).toEqual([1, 2, 'p:a', 3, 'draft']);
});

it('tah známý jen ze záznamu bez řádku (vyřízený návrh) místo nedává: karta stojí podle času a nečeká', () => {
  const resolved = { ...said(2, 'assistant', '09:00:05', 'turn-1'), text: null, kind: 'proposal_ref', proposal_id: 'gone' };
  const stored = [said(1, 'tradesman', '09:00:00'), resolved, said(3, 'tradesman', '09:10:00')];
  const rows = conversationRows([page(stored, noChanges)], null, 3, [proposalAt('a', '2026-11-06T09:00:06Z', 'turn-1')], () => true);

  expect(order(rows)).toEqual([1, 'p:a', 3]);
  expect(heldKeys(rows)).toEqual([]);
});

it('záznam výsledku karty ze serveru (bez odkazu na návrh) místo karty nedává: karta zůstane podle času vzniku', () => {
  const outcome = { ...said(3, 'assistant', '09:20:00'), text: null, kind: 'proposal_outcome', proposal_id: null };
  const stored = [said(1, 'tradesman', '09:00:00'), said(2, 'assistant', '09:10:00'), outcome];
  const rows = conversationRows([page(stored, noChanges)], null, 3, [proposalAt('a', '2026-11-06T09:05:00Z', null)], () => true);

  expect(order(rows)).toEqual([1, 'p:a', 2]);
});

it('tah známý jen ze streamu (rozepsaná věta zmizela po obnovení spojení): karta čeká, podle času, a pak stojí pod větou', () => {
  const open = [proposalAt('a', '2026-11-06T09:30:00Z', 'turn-1')];
  const live = new Set(['turn-1']);
  const waiting = conversationRows([page([said(1, 'tradesman', '09:00:00')], noChanges)], null, 1, open, () => true, live);
  const later = conversationRows([page([said(1, 'tradesman', '09:00:00'), said(2, 'tradesman', '09:40:00')], noChanges)], null, 1, open, () => true, live);
  const stored = conversationRows([page([said(1, 'tradesman', '09:00:00'), said(2, 'assistant', '09:31:00', 'turn-1')], noChanges)], null, 1, open, () => true, live);

  expect(order(waiting)).toEqual([1, 'p:a']);
  expect(heldKeys(waiting)).toEqual(['proposal-a']);
  expect(order(later)).toEqual([1, 'p:a', 2]);
  expect(order(stored)).toEqual([1, 2, 'p:a']);
});

it('čekající karty nezahrnou oznámení, které jen informuje; otázka a karta poptávky ano (#1825)', () => {
  const idle = () => ({ busy: null, failure: null, outcome: null });
  const proposals = [proposalAt('question', '2026-11-06T08:00:00Z'), { ...proposalAt('notice', '2026-11-06T08:10:00Z'), informs_only: true as const }, proposalAt('enquiry', '2026-11-06T08:20:00Z')];
  const rows = conversationRows([page([said(1, 'tradesman', '09:00:00')], noChanges)], null, 1, proposals);

  expect(waitingCards(rows, idle).map(({ proposal }) => proposal.id)).toEqual(['question', 'enquiry']);
});
