import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { blockSamples } from '@/conversation/blocks/stories/blockSamples';
import { entry, open, page, settle } from '@/testSupport/conversationScreen';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import type { ConversationEntry } from './conversationSource';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const ERASED = 'Smazáno s údaji zákazníka.';
const NAME = 'Vymazaná Testová';

const erased = (seq: number, turn: string | null = null): ConversationEntry => ({ ...entry(seq, 'assistant', null, turn), kind: 'erased' });

const world = (entries: ConversationEntry[]) =>
  open((request) => ({ status: 200, body: request.path.endsWith('/entries') ? { entries: [] } : page(entries, { changes: null }) }));

/** Smazaná místa, jak je přečte čtečka: jeden celek s popiskem. Seznam je do dojetí skrytý celý, proto se jeho skrytí nepočítá. */
const places = (screen: TestInstance) => screen.queryAll((node) => node.props.accessible === true && node.props.accessibilityLabel === ERASED);

it('smazané místo se ukáže větou, kterou čtečka přečte, a nejde na ně ťuknout', async () => {
  const { screen } = await world([entry(1, 'tradesman', 'Co mám zítra?'), erased(2, 'turn-1')]);

  expect(textsOf(screen)).toContain(ERASED);
  expect(places(screen)).toHaveLength(1);
  expect(buttonNamed(screen, ERASED)).toBeUndefined();
});

it('z původního záznamu se neukáže nic, ani kdyby ho server poslal s obsahem', async () => {
  const { screen } = await world([{ ...erased(1, 'turn-1'), text: `${NAME} chce pátek.`, block: blockSamples.visits, quick_replies: [`Zavolej: ${NAME}`], proposal_id: 'p-1' }]);

  expect(textsOf(screen).join(' ')).not.toContain(NAME);
  expect(screen.queryAll((node) => String(node.props.accessibilityLabel ?? '').includes(NAME))).toHaveLength(0);
  expect(places(screen)).toHaveLength(1);
});

it('místa hned za sebou jsou jedno, místa oddělená jinou zprávou zůstanou dvě', async () => {
  const { screen } = await world([erased(1), erased(2, 'turn-1'), erased(3, 'turn-1'), entry(4, 'tradesman', 'A co pondělí?'), erased(5, 'turn-2')]);

  expect(places(screen)).toHaveLength(2);
});

it('po vyřízení karty se rozhovor načte znovu a smazaný starší text z obrazovky zmizí', async () => {
  const card = {
    id: 'q1',
    type: 'question',
    status: 'pending',
    payload: { kind: 'text', text: 'Vymazat zákazníka?' },
    answer_options: [{ option: 'Ano' }],
    free_text_field: 'text',
    requires_signature: false,
    created_at: '2026-11-06T09:05:00Z',
    room_id: null,
    turn_id: null,
    appointments: [],
  };
  let answered = false;
  const { screen } = await open(
    (request) => {
      if (request.method === 'POST') {
        answered = true;

        return { status: 200, body: {} };
      }
      const entries = [answered ? erased(1, 'turn-1') : entry(1, 'assistant', `${NAME} chce pátek.`, 'turn-1')];

      return { status: 200, body: request.path.endsWith('/entries') ? { entries: [] } : page(entries, { changes: null }) };
    },
    () => ({ status: 200, body: { proposals: answered ? [] : [card] } }),
  );
  expect(places(screen)).toHaveLength(0);

  await tap(buttonNamed(screen, 'Ano'));
  await settle();

  expect(places(screen)).toHaveLength(1);
  expect(textsOf(screen).join(' ')).not.toContain(NAME);
});

const TURN = 'turn-1';
const THOUGHT = 'Najdu si, co chce Vymazaná Testová.';
const SENTENCE = `${NAME} chce pátek.`;

const card = (turn: string | null = null) => ({
  id: 'q1',
  type: 'question',
  status: 'pending',
  payload: { kind: 'text', text: 'Vymazat zákazníka?' },
  answer_options: [{ option: 'Ano' }],
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-06T09:05:00Z',
  room_id: null,
  turn_id: turn,
  appointments: [],
});

const elapse = async (ms: number) => {
  for (let step = 0; step < 100; step++) await act(async () => vi.advanceTimersByTimeAsync(ms / 100));
};

/**
 * Rozhovor s kartou a živým streamem. `world.stored` jsou záznamy, jak je server právě vrací, `world.outcome` výsledek
 * vyřízené karty (`null`: výmaz ještě běží); `world.erase()` je doběhlý výmaz.
 */
async function live(turn: string | null = null) {
  const world = {
    stored: [] as ConversationEntry[],
    answered: false,
    outcome: 'approved' as string | null,
    erase: () => {
      world.outcome = 'approved';
      world.stored = world.stored.map(({ seq, turn_id: turnId }) => erased(seq, turnId));
    },
    onAnswer: () => world.erase(),
  };
  const opened = await open(
    (request) => {
      if (request.method === 'POST') {
        world.answered = true;
        world.onAnswer();

        return { status: 200, body: {} };
      }
      if (request.path.endsWith('/entries')) return { status: 200, body: { entries: world.stored.filter((row) => row.seq > Number(request.query.after_seq)) } };
      const decided = world.answered ? [{ proposal_id: 'q1', answer: { option: 'Ano' }, answered_via: 'tap', outcome: world.outcome, document_id: null, document_kind: null, document_number: null }] : [];

      return { status: 200, body: page([entry(1, 'assistant', 'Dobré ráno.'), ...world.stored], { changes: null, decided_proposals: decided as never }) };
    },
    () => ({ status: 200, body: { proposals: world.answered ? [] : [card(turn)] } }),
  );
  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] });
  const emit = async (message: Parameters<typeof opened.socket.emit>[0]) => {
    await act(async () => opened.socket.emit(message));
    await elapse(100);
  };
  const event = (type: 'thinking_delta' | 'text_delta' | 'done', fields: object) => emit({ type: 'turn_event', turn_id: TURN, event: { type, ...fields } as never });
  const record = async () => {
    world.stored = [entry(2, 'assistant', SENTENCE, TURN)];
    await emit({ type: 'entry_added', seq: 2 });
  };
  const approve = async () => {
    await tap(buttonNamed(opened.screen, 'Ano'));
    await elapse(5_000);
  };
  /** Všechno, co je ve stromu vidět nebo slyšet. */
  const shown = () => [...textsOf(opened.screen), ...opened.screen.queryAll(() => true).map((node) => String(node.props.accessibilityLabel ?? ''))].join(' ');

  return { ...opened, world, emit, event, record, approve, shown };
}

afterEach(() => vi.useRealTimers());

it('koncept ze streamu se po výmazu nevrátí', async () => {
  const { event, record, approve, shown, screen } = await live();
  await event('text_delta', { text: SENTENCE });
  await event('done', { stop_reason: 'end_turn' });
  await record();
  await elapse(10_000);

  await approve();

  expect(places(screen)).toHaveLength(1);
  expect(shown()).not.toContain(NAME);
});

it('koncept tahu, jehož záznam telefon dostal až smazaný, se zahodí', async () => {
  const { world, event, approve, shown, screen } = await live();
  await event('text_delta', { text: SENTENCE });
  world.onAnswer = () => {
    world.stored = [erased(2, TURN)];
  };

  await approve();

  expect(places(screen)).toHaveLength(1);
  expect(shown()).not.toContain(NAME);
});

it('živě zachycené přemýšlení smazaného tahu nezůstane nad smazaným místem', async () => {
  const { event, record, approve, shown, screen } = await live();
  await event('thinking_delta', { text: THOUGHT });
  await event('text_delta', { text: SENTENCE });
  await event('done', { stop_reason: 'end_turn' });
  await record();
  await elapse(30_000);
  expect(shown()).toContain('Přemýšlela');

  await approve();

  expect(places(screen)).toHaveLength(1);
  expect(shown()).not.toContain('Přemýšlela');
  expect(shown()).not.toContain(NAME);
});

it('dokud výmaz běží (`outcome: null`), rozhovor se nenačítá; po výsledku se načte a text zmizí', async () => {
  const { world, emit, record, approve, shown, screen, server } = await live();
  await record();
  await elapse(10_000);
  world.onAnswer = () => {
    world.outcome = null;
  };
  const dayReads = () => server.requests.filter((request) => request.path.endsWith('/day')).length;

  await approve();
  expect(shown()).toContain(NAME);
  const before = dayReads();

  world.erase();
  await emit({ type: 'proposal_raised' });
  await elapse(5_000);

  // Jedno čtení výsledku karty a jedno nové načtení.
  expect(dayReads()).toBe(before + 2);
  expect(places(screen)).toHaveLength(1);
  expect(shown()).not.toContain(NAME);
});

it('stopa karty smazaného tahu po výmazu zmizí', async () => {
  const { record, approve, shown } = await live(TURN);
  await record();
  await elapse(10_000);

  await approve();

  expect(shown()).not.toContain('Tvoje odpověď');
});

it('karta smazaného tahu, která po výmazu dál čeká, po ťuknutí ukáže odpověď', async () => {
  const { world, emit, approve, shown, screen } = await live(TURN);
  world.stored = [erased(2, TURN)];
  await emit({ type: 'entry_added', seq: 2 });
  await elapse(5_000);
  expect(places(screen)).toHaveLength(1);

  await approve();

  expect(shown()).toContain('Tvoje odpověď');
});

it('po výmazu zmizí i stopa vyřízené karty mimo smazaný tah', async () => {
  const { record, approve, shown, screen } = await live();
  await record();
  await elapse(10_000);

  await approve();

  expect(places(screen)).toHaveLength(1);
  expect(shown()).not.toContain('Tvoje odpověď');
});

it('pozdní odpověď smazaného tahu se dořekne a koule zmlkne', async () => {
  const { world, emit, screen } = await live();
  world.stored = [erased(2, TURN), entry(3, 'assistant', 'Pozdní odpověď po výmazu.', TURN)];

  await emit({ type: 'entry_added', seq: 3 });
  await elapse(30_000);

  expect(textsOf(screen)).toContain('mlčí');
  expect(textsOf(screen)).not.toContain('mluví');
});

it('výmaz potvrzený na jiném telefonu: po zprávě ze streamu se rozhovor i návrhy načtou znovu a text zmizí', async () => {
  const { world, emit, record, shown, screen, server } = await live();
  await record();
  await elapse(10_000);
  expect(shown()).toContain(NAME);
  const reads = (path: string) => server.requests.filter((request) => request.path.endsWith(path)).length;
  const before = [reads('/day'), reads('/proposals')];
  world.erase();

  await emit({ type: 'entries_erased' });
  await elapse(1_000);

  expect(places(screen)).toHaveLength(1);
  expect(shown()).not.toContain(NAME);
  expect([reads('/day'), reads('/proposals')]).toEqual(before.map((count) => count + 1));
});

it('koncept smazaného tahu, který telefon jiného člena ještě ukazuje, po zprávě ze streamu zmizí', async () => {
  const { world, event, emit, shown } = await live();
  await event('text_delta', { text: SENTENCE });
  await elapse(10_000);
  expect(shown()).toContain(NAME);
  world.stored = [erased(2, TURN)];

  await emit({ type: 'entries_erased' });
  await elapse(1_000);

  expect(shown()).not.toContain(NAME);
});
