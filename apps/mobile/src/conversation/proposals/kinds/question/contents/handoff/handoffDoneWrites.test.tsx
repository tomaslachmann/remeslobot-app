import { onlineManager } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, renderNative, tap, textsOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { ProposalCard, type CardLinks, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal } from '@/conversation/proposals/proposalModule';
import type { QuestionPayloadOf } from '@/conversation/proposals/kinds/question/questionProposal';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

/*
 * Předání po neúspěšném tahu (#1726): co tah stihl zapsat (`done_writes`, hotové věty od serveru) a karty k rozhodnutí,
 * které tah založil a pořád čekají (`waiting_cards`, odkaz s posunem v rozhovoru).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | tah zapsal náklad a pak se odpověď nepovedla | karta předání řekne, že náklad je zapsaný |
 * | tah nic nezapsal | karta jako dnes |
 * | tah založil kartu ke schválení | předání na ni odkáže, nezdvojí ji |
 */

beforeEach(() => {
  resetNativeSystem();
  onlineManager.setOnline(true);
});
afterEach(async () => {
  await unmountAll();
  onlineManager.setOnline(true);
});

const idle: ProposalState = { busy: null, failure: null, outcome: null };

const SENTENCE = 'Tady si nevím rady a potřebuju tebe.';

const COST = 'Náklad 2 000 Kč za cestu je zapsaný k zakázce Koupelna u Nováka.';

const PAYMENT = 'Platba 5 000 Kč k faktuře 2026000003 je zapsaná.';

type AfterTurn = Partial<Pick<QuestionPayloadOf<'handoff'>, 'done_writes' | 'waiting_cards'>>;

/** Předání zálohou tahu řemeslníka (bez místnosti a tématu), s tím, co server o tahu poslal. */
const handoff = (afterTurn: AfterTurn = {}): OpenProposal => ({
  id: 'p-handoff',
  type: 'question',
  status: 'pending',
  payload: { kind: 'handoff', reason: 'unfinished_reply', after_input_id: 'i-1', last_input_id: 'i-2', pending_tools: [], customer_notified: true, ...afterTurn },
  appointments: [],
  answer_options: [],
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-07T09:00:00Z',
  room_id: null,
  turn_id: null,
});

/** Karty v načteném rozhovoru, na které jde odkázat; `open` zapisuje, kam se posouvalo. */
const linksTo = (shown: readonly string[]) => {
  const opened: string[] = [];
  const links: CardLinks = { has: (id) => shown.includes(id), open: (id) => opened.push(id) };

  return { links, opened };
};

const showCard = (proposal: OpenProposal, cardLinks?: CardLinks) =>
  renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={() => undefined} onOpenRoom={() => undefined} cardLinks={cardLinks} />);

it('tah zapsal náklad a pak se odpověď nepovedla: pod větou je, že se stihlo, a věta serveru, jak přišla', async () => {
  const card = await showCard(handoff({ done_writes: [COST] }));

  expect(textsOf(card)).toEqual([SENTENCE, 'V tahu se stihlo:', COST]);
});

it('víc zápisů: věty v pořadí zápisů, každá na svém řádku, i dvě stejné; čtečka je přečte ve stejném pořadí za nadpisem', async () => {
  const card = await showCard(handoff({ done_writes: [COST, PAYMENT, COST] }));
  const heard = visibleToReaderOf(card)
    .filter((node) => node.type === 'Text')
    .flatMap((node) => node.children.filter((child) => typeof child === 'string'));

  expect(textsOf(card)).toEqual([SENTENCE, 'V tahu se stihlo:', COST, PAYMENT, COST]);
  expect(heard).toEqual(['V tahu se stihlo:', COST, PAYMENT, COST]);
});

it('tah nic nezapsal ani nezaložil: karta jako dřív, bez nadpisu a bez odkazů', async () => {
  const { links } = linksTo(['p-quote']);
  const empty = await showCard(handoff({ done_writes: [], waiting_cards: [] }), links);
  const absent = await showCard(handoff(), links);

  for (const card of [empty, absent]) {
    expect(textsOf(card)).toEqual([SENTENCE]);
    expect(buttonNamed(card, 'Ukázat kartu, která čeká')).toBeUndefined();
  }
});

it('tah založil kartu ke schválení: předání na ni odkáže tlačítkem, které sjede k té kartě, a kartu samo neukazuje', async () => {
  const { links, opened } = linksTo(['p-quote']);
  const card = await showCard(handoff({ done_writes: [COST], waiting_cards: ['p-quote'] }), links);

  await tap(buttonNamed(card, 'Ukázat kartu, která čeká'));

  expect(opened).toEqual(['p-quote']);
  expect(textsOf(card)).toEqual([SENTENCE, 'V tahu se stihlo:', COST, 'Ukázat kartu, která čeká']);
});

it('víc čekajících karet: tlačítko za každou s pořadím; karta, která v načteném rozhovoru není, odkaz nemá', async () => {
  const { links, opened } = linksTo(['p-quote', 'p-invoice']);
  const card = await showCard(handoff({ waiting_cards: ['p-quote', 'p-older', 'p-invoice'] }), links);

  await tap(buttonNamed(card, 'Ukázat kartu, která čeká (2 z 2)'));

  expect(buttonNamed(card, 'Ukázat kartu, která čeká (1 z 2)')).toBeDefined();
  expect(buttonNamed(card, 'Ukázat kartu, která čeká (3 z 3)')).toBeUndefined();
  expect(opened).toEqual(['p-invoice']);
});

it('stejná karta ve waiting_cards dvakrát: jeden odkaz, pořadí ostatních ze serveru', async () => {
  const { links, opened } = linksTo(['p-quote', 'p-invoice']);
  const card = await showCard(handoff({ waiting_cards: ['p-quote', 'p-invoice', 'p-quote'] }), links);

  await tap(buttonNamed(card, 'Ukázat kartu, která čeká (1 z 2)'));
  await tap(buttonNamed(card, 'Ukázat kartu, která čeká (2 z 2)'));

  expect(buttonNamed(card, 'Ukázat kartu, která čeká (3 z 3)')).toBeUndefined();
  expect(opened).toEqual(['p-quote', 'p-invoice']);
});

it('bez odkazů z rozhovoru (karta mimo rozhovor) se tlačítka neukážou, věty o zápisech ano', async () => {
  const card = await showCard(handoff({ done_writes: [COST], waiting_cards: ['p-quote'] }));

  expect(textsOf(card)).toEqual([SENTENCE, 'V tahu se stihlo:', COST]);
});

it('odkaz nic neposílá: jde ťuknout i bez signálu', async () => {
  onlineManager.setOnline(false);
  const { links, opened } = linksTo(['p-quote']);
  const card = await showCard(handoff({ waiting_cards: ['p-quote'] }), links);

  await tap(buttonNamed(card, 'Ukázat kartu, která čeká'));

  expect(opened).toEqual(['p-quote']);
});
