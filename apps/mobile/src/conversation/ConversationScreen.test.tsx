import type { ConversationStreamMessage } from '@remeslobot/contracts';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { Recorded } from '../testSupport/fakeServer';
import { fakeServices } from '../testSupport/fakeServices';
import { resetNativeSystem } from '../testSupport/nativeMock';
import { byLabel, byType, renderNative, tap, textsOf, unmountAll } from '../testSupport/renderNative';
import { provideServices } from '../testSupport/servicesMock';
import { ConversationScreen } from './ConversationScreen';
import type { ConversationDay, ConversationEntry } from './conversationSource';
import { SEEN_AFTER_MS } from './seen/useReportSeen';

vi.mock('react-native', async () => (await import('../testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('../testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('../testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('../testSupport/nativeMock')).routerMock);
vi.mock('../ui/icon/Icon', async () => (await import('../testSupport/nativeMock')).iconMock);
vi.mock('../services/ServicesContext', async () => (await import('../testSupport/servicesMock')).servicesContextMock);

const COMPANY = 'firma-1';
const DAY_PATH = `/companies/${COMPANY}/conversation/day`;
const ENTRIES_PATH = `/companies/${COMPANY}/conversation/entries`;
const SEEN_PATH = `/companies/${COMPANY}/conversation/seen`;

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

type Answer = { status: number; body?: unknown } | 'network';
type Handler = (request: Recorded) => Answer | Promise<Answer>;

const settle = async () => {
  for (let round = 0; round < 6; round++) await act(async () => new Promise((resolve) => setTimeout(resolve, 0)));
};

async function open(handler: Handler) {
  const fake = fakeServices(handler);
  provideServices(fake.services);
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  const screen = await renderNative(
    <QueryClientProvider client={client}>
      <ConversationScreen userId="user-1" companyId={COMPANY} />
    </QueryClientProvider>,
  );
  await settle();

  return { ...fake, screen };
}

const typeAndSend = async (screen: TestInstance, text: string) => {
  const field = byType(screen, 'TextInput')[0];
  await act(async () => field?.props.onChangeText(text));
  await tap(byLabel(screen, 'Odeslat'));
  await settle();
};

/** Co Bára říká, jak to slyší čtečka: rozepsaná věta je na obrazovce po slovech. */
const said = (screen: TestInstance) =>
  screen.queryAll((node) => typeof node.props.accessibilityLabel === 'string' && node.props.accessibilityLabel.startsWith('Bára: ')).map((node) => node.props.accessibilityLabel.slice('Bára: '.length));

const requests = (server: { requests: Recorded[] }, method: string, path: string) =>
  server.requests.filter((request) => request.method === method && request.path.startsWith(path));

beforeEach(() => {
  resetNativeSystem();
});
afterEach(async () => {
  await unmountAll();
});

it('ukáže větu o změnách a záznamy dne, záznam bez textu obrazovku neshodí', async () => {
  const { screen } = await open(() => ({
    status: 200,
    body: page([entry(1, 'tradesman', 'Co mám dnes?'), entry(2, 'assistant', null), entry(3, 'assistant', 'Dnes máš zaměření v 10:00.')]),
  }));

  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Od včera se nic nezměnilo.', 'Co mám dnes?', 'Dnes máš zaměření v 10:00.']));
});

it('odeslaná zpráva se ukáže hned a pole se vyprázdní', async () => {
  const { screen, server } = await open((request) =>
    request.method === 'PUT' ? { status: 200, body: entry(1, 'tradesman', 'Co mám zítra?') } : { status: 200, body: page([]) },
  );

  await typeAndSend(screen, '  Co mám zítra?  ');

  const [sent] = requests(server, 'PUT', `/companies/${COMPANY}/conversation/messages/`);
  expect(sent?.path).toBe(`/companies/${COMPANY}/conversation/messages/uuid-1`);
  expect(sent?.body).toEqual({ text: 'Co mám zítra?' });
  expect(textsOf(screen)).toContain('Co mám zítra?');
  expect(byType(screen, 'TextInput')[0]?.props.value).toBe('');
});

it('prázdná zpráva se neposílá', async () => {
  const { screen, server } = await open(() => ({ status: 200, body: page([]) }));

  const field = byType(screen, 'TextInput')[0];
  await act(async () => field?.props.onChangeText('   '));
  await settle();

  expect(requests(server, 'PUT', `/companies/${COMPANY}/conversation/messages/`)).toEqual([]);
});

it('po výpadku se text vrátí do pole a další pokus nese stejné ID', async () => {
  let online = false;
  const { screen, server } = await open((request) => {
    if (request.method !== 'PUT') return { status: 200, body: page([]) };

    return online ? { status: 200, body: entry(1, 'tradesman', 'Pošli to') } : 'network';
  });

  await typeAndSend(screen, 'Pošli to');
  expect(byType(screen, 'TextInput')[0]?.props.value).toBe('Pošli to');
  expect(textsOf(screen)).toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');

  online = true;
  await tap(byLabel(screen, 'Odeslat'));
  await settle();

  const sends = requests(server, 'PUT', `/companies/${COMPANY}/conversation/messages/`);
  expect(sends.map((request) => request.path)).toEqual([sends[0]?.path, sends[0]?.path]);
  expect(textsOf(screen)).not.toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');
});

it('co řemeslník mezitím napsal, se s vráceným textem neztratí', async () => {
  let fail: () => void = () => undefined;
  const { screen } = await open((request) =>
    request.method === 'PUT' ? new Promise<'network'>((resolve) => (fail = () => resolve('network'))) : { status: 200, body: page([]) },
  );

  await typeAndSend(screen, 'První');
  await act(async () => byType(screen, 'TextInput')[0]?.props.onChangeText('Druhá'));
  await act(async () => fail());
  await settle();

  expect(byType(screen, 'TextInput')[0]?.props.value).toBe('První Druhá');
});

it('druh zprávy, který aplikace nezná, přeskočí', async () => {
  const { screen, socket } = await open(() => ({ status: 200, body: page([entry(1, 'assistant', 'Haló')]) }));
  const unknown = { type: 'something_new' } as unknown as ConversationStreamMessage;
  const unknownEvent = { type: 'turn_event', turn_id: 't', event: { type: 'something_new' } } as unknown as ConversationStreamMessage;

  await act(async () => socket.emit(unknown));
  await act(async () => socket.emit(unknownEvent));
  await settle();

  expect(textsOf(screen)).toContain('Haló');
});

it('entry_added dočte nový záznam po kurzoru bez znovuotevření', async () => {
  const { screen, server, socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: [entry(2, 'assistant', 'Zítra máš volno.')] } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Co mám zítra?')]) },
  );

  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();

  expect(requests(server, 'GET', ENTRIES_PATH)[0]?.query).toEqual({ after_seq: '1', limit: '100' });
  expect(said(screen)).toContain('Zítra máš volno.');
});

it('prázdný den nedočítá celou historii, ale načte den znovu', async () => {
  let entries: ConversationEntry[] = [];
  const { screen, server, socket } = await open(() => ({ status: 200, body: page(entries) }));

  entries = [entry(40, 'assistant', 'Dobré ráno.')];
  await act(async () => socket.emit({ type: 'entry_added', seq: 40 }));
  await settle();

  expect(requests(server, 'GET', ENTRIES_PATH)).toEqual([]);
  expect(said(screen)).toContain('Dobré ráno.');
});

it('text_delta se skládá do rozepsané odpovědi a hotový záznam ji nahradí', async () => {
  const { screen, socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: [entry(2, 'assistant', 'Zítra máš volno.', 'turn-1')] } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Co mám zítra?')]) },
  );

  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'Zítra ' } }));
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'máš' } }));
  await settle();
  expect(said(screen)).toContain('Zítra máš');

  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();
  expect(said(screen)).not.toContain('Zítra máš');
  expect(said(screen).filter((text) => text === 'Zítra máš volno.')).toHaveLength(1);
});

it('rozepsaná věta a její hotový záznam jsou tentýž řádek, věta se nespouští znovu', async () => {
  const { screen, socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: [entry(2, 'assistant', 'Zítra máš volno.', 'turn-1')] } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Co mám zítra?')]) },
  );
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'Zítra ' } }));
  const line = () => byType(screen, 'View').find((node) => node.props.accessibilityLabel?.startsWith('Bára: '));
  const before = line();
  expect(before).toBeDefined();
  await settle();

  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();

  expect(line()).toBe(before);
});

it('koule mluví, dokud Bára větu nedořekne, ne jen dokud chodí text', async () => {
  const { screen, socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: [entry(2, 'assistant', 'Dobrý den.', 'turn-1')] } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Haló')]) },
  );
  expect(textsOf(screen)).toContain('mlčí');

  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'Dobrý ' } }));
  expect(textsOf(screen)).toContain('mluví');

  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await act(async () => vi.advanceTimersByTimeAsync(100));
  expect(said(screen)).toContain('Dobrý den.');
  expect(textsOf(screen)).toContain('mluví');

  // Každé slovo naplánuje další až v efektu, ten proběhne na konci `act`.
  for (let word = 0; word < 6; word++) await act(async () => vi.advanceTimersByTimeAsync(1_000));
  vi.useRealTimers();
  expect(textsOf(screen)).toContain('mlčí');
});

it('vlastní odeslaná zpráva kouli nerozmluví', async () => {
  const { screen } = await open((request) =>
    request.method === 'PUT' ? { status: 200, body: entry(1, 'tradesman', 'Haló') } : { status: 200, body: page([], { changes: null }) },
  );

  await typeAndSend(screen, 'Haló');

  expect(textsOf(screen)).toContain('Haló');
  expect(textsOf(screen)).toContain('mlčí');
});

it('věta z otevření rozhovoru se po slovech nepřehrává, nová ano', async () => {
  const { screen, socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: [entry(2, 'assistant', 'Nová věta.')] } }
      : { status: 200, body: page([entry(1, 'assistant', 'Stará věta.')]) },
  );
  expect(textsOf(screen)).toContain('Stará věta.');

  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();

  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Nová', 'věta.']));
});

it('chyba tahu rozepsaný text zahodí', async () => {
  const { screen, socket } = await open(() => ({ status: 200, body: page([]) }));

  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'Zítra' } }));
  await settle();
  expect(said(screen)).toContain('Zítra');

  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'error', category: 'provider', message: 'x' } }));
  await settle();
  expect(said(screen)).not.toContain('Zítra');
});

it('po obnovení spojení dočte, co zmeškal', async () => {
  const { screen, socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: [entry(2, 'assistant', 'Zatímco jsi byl pryč.')] } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Haló')]) },
  );

  await act(async () => socket.opened());
  await settle();

  expect(said(screen)).toContain('Zatímco jsi byl pryč.');
});

it('Minule hlásí až záznam, který zůstal na obrazovce, a jen jednou', async () => {
  const { screen, server } = await open((request) =>
    request.path === SEEN_PATH ? { status: 200, body: { seen_seq: 2 } } : { status: 200, body: page([entry(1, 'tradesman', 'A'), entry(2, 'assistant', 'B')]) },
  );
  const list = byType(screen, 'FlatList')[0];
  const viewable = { viewableItems: [{ item: { seq: 1 } }, { item: { seq: 2 } }, { item: {} }] };

  vi.useFakeTimers();
  await act(async () => list?.props.onViewableItemsChanged(viewable));
  expect(requests(server, 'PUT', SEEN_PATH)).toEqual([]);
  await act(async () => vi.advanceTimersByTime(SEEN_AFTER_MS));
  vi.useRealTimers();
  await settle();

  expect(requests(server, 'PUT', SEEN_PATH).map((request) => request.body)).toEqual([{ seq: 2 }]);

  vi.useFakeTimers();
  await act(async () => list?.props.onViewableItemsChanged(viewable));
  await act(async () => vi.advanceTimersByTime(SEEN_AFTER_MS));
  vi.useRealTimers();
  await settle();
  expect(requests(server, 'PUT', SEEN_PATH)).toHaveLength(1);
});

it('kdo aplikaci hned zavře, nic neviděl', async () => {
  const { screen, server } = await open(() => ({ status: 200, body: page([entry(1, 'assistant', 'A')]) }));
  const list = byType(screen, 'FlatList')[0];

  vi.useFakeTimers();
  await act(async () => list?.props.onViewableItemsChanged({ viewableItems: [{ item: { seq: 1 } }] }));
  await unmountAll();
  vi.advanceTimersByTime(SEEN_AFTER_MS);
  vi.useRealTimers();
  await new Promise((resolve) => setTimeout(resolve, 0));

  expect(requests(server, 'PUT', SEEN_PATH)).toEqual([]);
});

it('ťuknutí na předchozí den ho načte nad dnešek', async () => {
  const yesterday = page([entry(1, 'assistant', 'Včerejší věta.')], {
    date: '2026-11-05',
    changes: null,
  });
  const { screen, server } = await open((request) =>
    request.query.date === '2026-11-05'
      ? { status: 200, body: yesterday }
      : { status: 200, body: page([entry(2, 'assistant', 'Dnešní věta.')], { previous_day: { date: '2026-11-05', things: 1, line: 'čtvrtek · 1 věc' } }) },
  );

  const line = screen.queryAll((node) => node.props.accessibilityRole === 'button' && textsOf(node).includes('čtvrtek · 1 věc'))[0];
  await tap(line);
  await settle();

  expect(requests(server, 'GET', DAY_PATH).at(-1)?.query).toEqual({ date: '2026-11-05' });
  const texts = textsOf(screen);
  expect(texts.indexOf('Včerejší věta.')).toBeLessThan(texts.indexOf('Dnešní věta.'));
  expect(texts).not.toContain('čtvrtek · 1 věc');
});

it('když se rozhovor nenačte, ukáže chybu a jde to zkusit znovu', async () => {
  let online = false;
  const { screen } = await open(() => (online ? { status: 200, body: page([entry(1, 'assistant', 'Už to jde.')]) } : 'network'));

  expect(textsOf(screen)).toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');

  online = true;
  await tap(screen.queryAll((node) => node.props.accessibilityRole === 'button' && textsOf(node).includes('Zkusit znovu'))[0]);
  await settle();

  expect(textsOf(screen)).toContain('Už to jde.');
  expect(textsOf(screen)).not.toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');
});

it('při odchodu z obrazovky zavře stream', async () => {
  const { socket } = await open(() => ({ status: 200, body: page([]) }));
  expect(socket.companies).toEqual([COMPANY]);

  await unmountAll();

  expect(socket.closed).toBe(1);
});
