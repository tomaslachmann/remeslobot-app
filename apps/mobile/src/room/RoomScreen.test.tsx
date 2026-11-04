import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { Recorded } from '../testSupport/fakeServer';
import { fakeServices } from '../testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '../testSupport/nativeMock';
import { buttonNamed, byLabel, byType, readableOf, renderNative, tap, textsOf, unmountAll, visibleToReaderOf } from '../testSupport/renderNative';
import { provideServices } from '../testSupport/servicesMock';
import type { Room, RoomMessage } from './history/roomSource';
import { RoomScreen } from './RoomScreen';

vi.mock('react-native', async () => (await import('../testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('../testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('../testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('../testSupport/nativeMock')).routerMock);
vi.mock('../ui/icon/Icon', async () => (await import('../testSupport/nativeMock')).iconMock);
vi.mock('../services/ServicesContext', async () => (await import('../testSupport/servicesMock')).servicesContextMock);

/** Středa 4. 11. 2026 odpoledne v časovém pásmu telefonu. */
const now = new Date(2026, 10, 4, 16, 0);

beforeEach(() => {
  resetNativeSystem();
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(now);
});
afterEach(async () => {
  await unmountAll();
  vi.useRealTimers();
});

const [company, roomId, horakova, floor, bathroom] = ['company-1', 'room-1', '0192f0c1-7a3e-7000-8000-000000000003', 'job-floor', 'job-bathroom'];

const room: Room = {
  id: roomId,
  person: { id: horakova, name: 'Jana Horáková' },
  jobs: [
    { id: floor, title: 'Podlaha 2026' },
    { id: bathroom, title: 'Koupelna 2024' },
  ],
};

let ids = 0;

/** Zpráva v místnosti v čase telefonu (`[den v listopadu, hodina, minuta]`). */
function message(author: RoomMessage['author_kind'], channel: string, body: string, [day, hour, minute]: [number, number, number], job: string | null = null): RoomMessage {
  const customer = author === 'customer';

  return {
    id: `message-${++ids}`,
    author_kind: author,
    author_person_id: customer ? horakova : null,
    author_name: customer ? 'Jana Horáková' : null,
    channel,
    body,
    job_id: job,
    created_at: new Date(2026, 10, day, hour, minute).toISOString(),
  };
}

const history = [
  message('customer', 'storefront', 'Dobrý den, šedý vinyl by šel i do chodby?', [3, 9, 38], floor),
  message('assistant', 'storefront', 'Chodbu pan Hájek doměří v sobotu.', [3, 9, 41], floor),
  message('tradesman', 'sms', 'V sobotu jsem tam v 8.', [3, 12, 10], floor),
  message('customer', 'email', 'A dala by se udělat i dlažba v koupelně?', [4, 15, 20], bathroom),
];

type Reply = { status: number; body?: unknown } | 'network';

/** Server místnosti: hlavička `room`, zprávy podle filtru `job_id` a kurzoru, nebo jiná odpověď. */
function serve(messages: (request: Recorded) => Reply = ({ query }) => ({ status: 200, body: { messages: history.filter((each) => !query.job_id || each.job_id === query.job_id) } })) {
  const { server, services } = fakeServices((request) => (request.path.endsWith('/messages') ? messages(request) : { status: 200, body: room }));
  provideServices(services);

  return server;
}

const messageRequests = (server: ReturnType<typeof serve>) => server.requests.filter((request) => request.path === `/companies/${company}/rooms/${roomId}/messages`);

/** Počká, až falešný server odpoví a obrazovka se překreslí. */
async function settle() {
  for (let round = 0; round < 3; round++) await act(async () => new Promise((resolve) => setImmediate(resolve)));
}

async function open(jobId: string | null = null) {
  const screen = await renderNative(<RoomScreen companyId={company} roomId={roomId} jobId={jobId} />);
  await settle();

  return screen;
}

/** Co čtečka přečte jako zprávy (bubliny mají popisek s dvojtečkou před textem). */
const heardMessages = (screen: TestInstance) =>
  readableOf(screen)
    .map((node) => String(node.props.accessibilityLabel))
    .filter((label) => label.includes(': '));

const radio = (screen: TestInstance, label: string) => visibleToReaderOf(screen).find((node) => node.props.accessibilityRole === 'radio' && node.props.accessibilityLabel === label);

async function choose(screen: TestInstance, label: string) {
  await tap(radio(screen, label));
  await settle();
}

it('u každé zprávy je vidět autor a kanál a čtečka je přečte se zprávou', async () => {
  serve();
  const screen = await open();

  expect(heardMessages(screen)).toEqual([
    'Jana Horáková, výloha, út 9:38: Dobrý den, šedý vinyl by šel i do chodby?',
    'Bára, AI za tebe, výloha, út 9:41: Chodbu pan Hájek doměří v sobotu.',
    'Ty osobně, SMS, út 12:10: V sobotu jsem tam v 8.',
    'Jana Horáková, e-mail, dnes 15:20: A dala by se udělat i dlažba v koupelně?',
  ]);
  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Jana Horáková', 'výloha', 'Bára · AI za tebe', 'Ty osobně', 'SMS', 'e-mail', 'dnes 15:20']));
  expect(byType(screen, 'Icon').map((icon) => icon.props.name)).toEqual(['storefront', 'storefront', 'chatText']);
});

it('zúžení na zakázku zavolá API s jejím filtrem a ukáže jen její zprávy', async () => {
  const server = serve();
  const screen = await open();

  await choose(screen, 'Koupelna 2024');

  expect(messageRequests(server).at(-1)?.query).toEqual({ job_id: bathroom, limit: '50' });
  expect(heardMessages(screen)).toEqual(['Jana Horáková, e-mail, dnes 15:20: A dala by se udělat i dlažba v koupelně?']);
  expect(radio(screen, 'Koupelna 2024')?.props.accessibilityState).toEqual({ checked: true, disabled: false });
  expect(radio(screen, 'Všechno')?.props.accessibilityState).toEqual({ checked: false, disabled: false });
  expect(textsOf(screen)).toContain('Místnost · zúženo na Koupelna 2024');
});

it('„Všechno“ vrátí historii napříč zakázkami bez filtru', async () => {
  const server = serve();
  const screen = await open(floor);

  await choose(screen, 'Všechno');

  expect(messageRequests(server).map((request) => request.query.job_id)).toEqual([floor, undefined]);
  expect(heardMessages(screen)).toHaveLength(4);
  expect(textsOf(screen)).toContain('Místnost · Jana Horáková vidí tvoje i Bářiny zprávy');
});

it('otevřená z „Do místnosti“ u zakázky je hned zúžená na ni', async () => {
  const server = serve();
  const screen = await open(floor);

  expect(messageRequests(server).map((request) => request.query)).toEqual([{ job_id: floor, limit: '50' }]);
  expect(heardMessages(screen)).toHaveLength(3);
  expect(radio(screen, 'Podlaha 2026')?.props.accessibilityState).toEqual({ checked: true, disabled: false });
});

it('ťuknutí na zvolenou zakázku znovu nic nenačítá', async () => {
  const server = serve();
  const screen = await open(floor);

  await choose(screen, 'Podlaha 2026');

  expect(messageRequests(server)).toHaveLength(1);
});

it('prázdná místnost řekne, že tu zatím nic není, prázdná zakázka mluví o zakázce', async () => {
  serve(() => ({ status: 200, body: { messages: [] } }));
  const screen = await open();

  expect(byLabel(screen, 'Zatím tu nic není. Jakmile si se zákazníkem napíšete, uvidíš tu každou zprávu i kudy přišla.')).toBeDefined();
  await choose(screen, 'Podlaha 2026');
  expect(byLabel(screen, 'K téhle zakázce tu nic není. Zprávy k ní se tu ukážou, jakmile o ní bude řeč.')).toBeDefined();
});

it('když historie nepřijde, proužek to řekne i čtečce a „Zkusit znovu“ ji načte', async () => {
  let fail = true;
  const server = serve(() => (fail ? { status: 500 } : { status: 200, body: { messages: history } }));
  const screen = await open();

  expect(textsOf(screen)).toContain('Něco se pokazilo na naší straně. Zkus to znovu.');
  expect(nativeSystem.announcements).toEqual(['Něco se pokazilo na naší straně. Zkus to znovu.']);
  expect(heardMessages(screen)).toEqual([]);

  fail = false;
  await tap(buttonNamed(screen, 'Zkusit znovu'));
  await settle();

  expect(messageRequests(server)).toHaveLength(2);
  expect(heardMessages(screen)).toHaveLength(4);
  expect(buttonNamed(screen, 'Zkusit znovu')).toBeUndefined();
});

/** Plná stránka nejnovějších zpráv: starší ještě můžou být. */
const fullPage = Array.from({ length: 50 }, (_, index) => message('customer', 'sms', `Zpráva ${index + 1}`, [4, 8, index]));

const scrollToTop = async (screen: TestInstance) => {
  const scroll = byType(screen, 'ScrollView').find((node) => node.props.onScroll);
  await act(async () => scroll?.props.onScroll({ nativeEvent: { contentOffset: { x: 0, y: 0 }, contentSize: { width: 390, height: 4000 }, layoutMeasurement: { width: 390, height: 600 } } }));
  await settle();
};

it('posun k nejstarší zprávě dočte starší před ní a nechá je nad novějšími', async () => {
  const older = message('customer', 'sms', 'Úplně první zpráva', [2, 7, 0]);
  const server = serve(({ query }) => ({ status: 200, body: { messages: query.before_id ? [older] : fullPage } }));
  const screen = await open();

  await scrollToTop(screen);

  expect(messageRequests(server).at(-1)?.query).toEqual({ before_id: fullPage[0]?.id, limit: '50' });
  expect(heardMessages(screen)).toHaveLength(51);
  expect(heardMessages(screen)[0]).toBe('Jana Horáková, SMS, po 7:00: Úplně první zpráva');
});

it('bez signálu zůstanou poslední zprávy a proužek řekne, že nejsi online', async () => {
  serve(({ query }) => (query.before_id ? 'network' : { status: 200, body: { messages: fullPage } }));
  const screen = await open();

  await scrollToTop(screen);

  expect(textsOf(screen)).toContain('Nejsi online. Ukazuju poslední stav.');
  expect(heardMessages(screen)).toHaveLength(50);
});

it('pilulka Báry je tlačítko „Zpět k Báře“, které vrátí zpět', async () => {
  serve();
  const screen = await open();

  await tap(buttonNamed(screen, 'Zpět k Báře'));

  expect(nativeSystem.navigations).toEqual([{ method: 'back' }]);
});

it('čtečka ohlásí jméno jako nadpis jednou i s tím, co místnost ukazuje, a filtr jako skupinu voleb', async () => {
  serve();
  const screen = await open();
  const reader = visibleToReaderOf(screen);

  expect(reader.filter((node) => node.props.accessibilityRole === 'header').map((node) => node.props.accessibilityLabel)).toEqual([
    'Jana Horáková, Místnost · Jana Horáková vidí tvoje i Bářiny zprávy',
  ]);
  expect(reader.filter((node) => node.props.accessibilityLabel === 'Jana Horáková')).toEqual([]);
  expect(reader.find((node) => node.props.accessibilityRole === 'radiogroup')?.props.accessibilityLabel).toBe('Zúžit historii na zakázku');
  expect(reader.filter((node) => node.props.accessibilityRole === 'radio').map((node) => node.props.accessibilityLabel)).toEqual(['Všechno', 'Podlaha 2026', 'Koupelna 2024']);
});

it('místnost bez zakázek filtr nemá a zpráva kanálem, který aplikace nezná, je bez kanálu', async () => {
  const { server, services } = fakeServices((request) =>
    request.path.endsWith('/messages')
      ? { status: 200, body: { messages: [{ ...message('customer', 'phone', 'Vzkaz: ozvěte se.', [4, 10, 5]), author_person_id: null, author_name: null }] } }
      : { status: 200, body: { id: roomId, person: null, jobs: [] } },
  );
  provideServices(services);
  const screen = await open();

  expect(server.requests).toHaveLength(2);
  expect(visibleToReaderOf(screen).some((node) => node.props.accessibilityRole === 'radiogroup')).toBe(false);
  expect(heardMessages(screen)).toEqual(['Bez jména, dnes 10:05: Vzkaz: ozvěte se.']);
});
