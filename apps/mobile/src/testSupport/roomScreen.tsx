import { defaultScheduler, notifyManager, onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, vi } from 'vitest';
import { createQueryClient } from '@/query/createQueryClient';
import { RoomScreen } from '@/room/RoomScreen';
import type { Room, RoomMessage } from '@/room/history/roomSource';
import type { Recorded } from './fakeServer';
import { fakeServices } from './fakeServices';
import { listGeometry, scrollEventAt } from './flatListMock';
import { resetNativeSystem } from './nativeMock';
import { byType, readableOf, renderNative, tap, unmountAll, visibleToReaderOf } from './renderNative';
import { provideServices } from './servicesMock';

/**
 * Harness obrazovky místnosti (#183): místnost Jany Horákové se dvěma zakázkami, zprávy v čase
 * telefonu, falešný server a čtení toho, co obrazovka ukáže a čtečka přečte. Testy si samy
 * nastaví `vi.mock` (nativní prvky, router, služby) a zavolají `setUpRoomScreen`.
 */

/** Středa 4. 11. 2026 odpoledne v časovém pásmu telefonu. */
const roomNow = new Date(2026, 10, 4, 16, 0);

/**
 * Každý test začíná s čistým nativním stavem a s hodinami na `roomNow`, „dnes“ tak nezávisí na dni běhu.
 * Výsledky dotazů chodí do Reactu v mikroúloze místo časovače: testy s falešným `setTimeout` by je
 * jinak nedostaly a `settle` počká na odpověď i překreslení stejně jako dřív. Změna připojení posune
 * hodiny o milisekundu jako na telefonu: chyba čtení po připojení je novější než ta z výpadku
 * (`useReadFailure` je rozliší podle času).
 */
export function setUpRoomScreen(): void {
  let unsubscribe = () => undefined as void;
  beforeEach(() => {
    resetNativeSystem();
    notifyManager.setScheduler(queueMicrotask);
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(roomNow);
    unsubscribe = onlineManager.subscribe(() => vi.setSystemTime(Date.now() + 1));
  });
  afterEach(async () => {
    unsubscribe();
    await unmountAll();
    notifyManager.setScheduler(defaultScheduler);
    vi.useRealTimers();
    vi.restoreAllMocks();
  });
}

export const [company, roomId, horakova, floor, bathroom] = ['company-1', 'room-1', '0192f0c1-7a3e-7000-8000-000000000003', 'job-floor', 'job-bathroom'];

export const room: Room = {
  id: roomId,
  person: {
    id: horakova,
    name: 'Jana Horáková',
    short_name: 'Horáková',
    initial: 'H',
    name_forms: { genitive: 'Horákové', dative: 'Horákové', accusative: 'Horákovou', instrumental: 'Horákovou' },
    identifier: '+420 777 123 456',
  },
  jobs: [
    { id: floor, title: 'Podlaha 2026' },
    { id: bathroom, title: 'Koupelna 2024' },
  ],
  channels: ['sms'],
  reply_channel: 'sms',
  reply_mode: 'normal',
};

let ids = 0;

/** Zpráva v místnosti v čase telefonu (`[den v listopadu, hodina, minuta]`); odchozí odešla. */
export function message(author: RoomMessage['author_kind'], channel: string, body: string, [day, hour, minute]: [number, number, number], job: string | null = null): RoomMessage {
  const customer = author === 'customer';

  return {
    id: `message-${++ids}`,
    author_kind: author,
    author_person_id: customer ? horakova : null,
    author_name: customer ? 'Jana Horáková' : null,
    author_short_name: customer ? 'Horáková' : null,
    author_identifier: customer ? '+420 777 123 456' : null,
    channel,
    body,
    job_id: job,
    status: customer ? null : 'sent',
    undo_until: null,
    created_at: new Date(2026, 10, day, hour, minute).toISOString(),
  };
}

export const history = [
  message('customer', 'storefront', 'Dobrý den, šedý vinyl by šel i do chodby?', [3, 9, 38], floor),
  message('assistant', 'storefront', 'Chodbu pan Hájek doměří v sobotu.', [3, 9, 41], floor),
  message('tradesman', 'sms', 'V sobotu jsem tam v 8.', [3, 12, 10], floor),
  message('customer', 'email', 'A dala by se udělat i dlažba v koupelně?', [4, 15, 20], bathroom),
];

/** Plná stránka nejnovějších zpráv: starší ještě můžou být. */
export const fullPage = Array.from({ length: 50 }, (_, index) => message('customer', 'sms', `Zpráva ${index + 1}`, [4, 8, index]));

type Reply = { status: number; body?: unknown } | 'network';

const byJob = ({ query }: Recorded): Reply => ({ status: 200, body: { messages: history.filter((each) => !query.job_id || each.job_id === query.job_id) } });

/** Server místnosti: hlavička `shownRoom`, zprávy podle `messages` (výchozí filtr `job_id` nad `history`). */
export function serveRoom(messages: (request: Recorded) => Reply | Promise<Reply> = byJob, shownRoom: Room = room) {
  const { server, services } = fakeServices((request) => (request.path.endsWith('/messages') ? messages(request) : { status: 200, body: shownRoom }));
  provideServices(services);

  return server;
}

type Server = ReturnType<typeof serveRoom>;

export const messageRequests = (server: Server) => server.requests.filter((request) => request.path === `/companies/${company}/rooms/${roomId}/messages`);
export const roomRequests = (server: Server) => server.requests.filter((request) => request.path === `/companies/${company}/rooms/${roomId}`);

/** Počká, až falešný server odpoví a obrazovka se překreslí. */
export async function settle() {
  for (let round = 0; round < 3; round++) await act(async () => new Promise((resolve) => setImmediate(resolve)));
}

/** Seznam zpráv ohlásí výšku výřezu; výšku obsahu ještě nezná. */
export async function measureViewport(screen: TestInstance) {
  const list = byType(screen, 'FlatList')[0];
  await act(async () => list?.props.onLayout?.({ nativeEvent: { layout: { x: 0, y: 0, width: listGeometry.width, height: listGeometry.viewport } } }));
}

/** Seznam zpráv se rozvrhne a ohlásí výšku výřezu a obsahu (`content`), jako na telefonu. */
export async function layOut(screen: TestInstance, content = listGeometry.content) {
  await measureViewport(screen);
  await act(async () => byType(screen, 'FlatList')[0]?.props.onContentSizeChange?.(listGeometry.width, content));
  await settle();
}

/** Obrazovka místnosti s vlastní cache dotazů, jako pod `AppQueryProvider` v aplikaci. */
export function roomElement(jobId: string | null = null) {
  return (
    <QueryClientProvider client={createQueryClient()}>
      <RoomScreen companyId={company} roomId={roomId} jobId={jobId} />
    </QueryClientProvider>
  );
}

/** Otevře místnost a nechá seznam rozvrhnout (po otevření stojí dole u nejnovější zprávy). */
export async function openRoom(jobId: string | null = null) {
  const screen = await renderNative(roomElement(jobId));
  await settle();
  await layOut(screen);

  return screen;
}

/** Co čtečka přečte jako zprávy (bubliny mají popisek s dvojtečkou před textem). */
export const heardMessages = (screen: TestInstance) =>
  readableOf(screen)
    .map((node) => String(node.props.accessibilityLabel))
    .filter((label) => label.includes(': '));

export const radio = (screen: TestInstance, label: string) => visibleToReaderOf(screen).find((node) => node.props.accessibilityRole === 'radio' && node.props.accessibilityLabel === label);

export async function choose(screen: TestInstance, label: string) {
  await tap(radio(screen, label));
  await settle();
  await layOut(screen);
}

/** Posun historie na `y` od horního okraje (0 = úplně nahoře u nejstarší zprávy). */
export async function scrollTo(screen: TestInstance, y: number) {
  const list = byType(screen, 'FlatList')[0];
  await act(async () => list?.props.onScroll(scrollEventAt(y)));
  await settle();
}

/** Odpověď, kterou test pustí, až chce (`release`). */
export function later<Value>() {
  let release: (value: Value) => void = () => undefined;
  const promise = new Promise<Value>((resolve) => {
    release = resolve;
  });

  return { promise, release: (value: Value) => release(value) };
}
