import { QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, readableOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import type { RecordPage, RecordRow } from '../../records/recordSource';
import { DrawerSectionScreen } from '../../section/DrawerSectionScreen';
import { WholeDrawerScreen } from '../../whole/WholeDrawerScreen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const EMPTY = 'Ceník je zatím prázdný. Řekni mi cenu, až ji budeš potřebovat, nebo mi vyfoť starou fakturu.';

const item = (id: number, title: string, subtitle: string, status: 'confirmed' | 'unconfirmed'): RecordRow => ({
  address: `price_list/${id}`,
  kind: 'price_list',
  title,
  subtitle,
  date: '2026-11-09T08:00:00+01:00',
  status,
  initial: null,
  origin: null,
  job: null,
});
const page = (items: RecordRow[], next_cursor: string | null = null, count = items.length): RecordPage => ({ items, count, next_cursor });

const vinyl = item(1, 'Pokládka vinylu', '350 Kč/m²', 'confirmed');
const strips = item(2, 'Lišty', '120 Kč/m', 'unconfirmed');

type Reply = { status: number; body?: unknown } | 'network';

/** Přihrádka Ceník nad falešným serverem, který odpovídá podle `reply`. */
async function openPriceList(reply: (request: Recorded) => Reply) {
  const { server, services } = fakeServices(reply);
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <DrawerSectionScreen companyId={COMPANY} name="price_list" />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, server };
}

const serving = (body: RecordPage) => () => ({ status: 200, body });

it('čte položky ceníku bez filtru a řádek řekne název a cenu v jednotce, bez přepínače', async () => {
  const { screen, server } = await openPriceList(serving(page([vinyl])));

  expect(server.requests.map(({ method, path, query }) => ({ method, path, query }))).toEqual([{ method: 'GET', path: `/companies/${COMPANY}/drawer/records`, query: { kind: 'price_list' } }]);
  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual(['Pokládka vinylu, 350 Kč/m²']);
  expect(byType(screen, 'Pressable').filter((node) => node.props.accessibilityRole === 'radio')).toEqual([]);
});

it('nepotvrzená položka je v seznamu a vpravo má slovo stavu, potvrzená ho nemá', async () => {
  const { screen } = await openPriceList(serving(page([vinyl, strips])));

  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual(['Pokládka vinylu, 350 Kč/m²', 'Lišty, 120 Kč/m, Nepotvrzeno']);
  expect(textsOf(screen)).toEqual(['Šuplík', 'Ceník', 'Pokládka vinylu', '350 Kč/m²', 'Lišty', '120 Kč/m', 'Nepotvrzeno']);
});

const from = (row: RecordRow, origin?: 'photo' | 'conversation' | 'dictation' | 'manual'): RecordRow => ({ ...row, price_list_item: { uses: 0, ...(origin === undefined ? {} : { origin }) } });

it.each([
  ['photo', 'Pokládka vinylu, 350 Kč/m², z fotky'],
  ['conversation', 'Pokládka vinylu, 350 Kč/m²'],
  ['dictation', 'Pokládka vinylu, 350 Kč/m²'],
  ['manual', 'Pokládka vinylu, 350 Kč/m²'],
  // Odpověď hledání uložená před #63 původ nemá.
  [undefined, 'Pokládka vinylu, 350 Kč/m²'],
] as const)('potvrzená položka s původem ceny %s se přečte „%s“', async (origin, label) => {
  const { screen } = await openPriceList(serving(page([from(vinyl, origin)])));

  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual([label]);
});

it('nepotvrzená položka z fotky má jen „Nepotvrzeno“', async () => {
  const { screen } = await openPriceList(serving(page([from(strips, 'photo')])));

  expect(textsOf(screen)).toEqual(['Šuplík', 'Ceník', 'Lišty', '120 Kč/m', 'Nepotvrzeno']);
});

it('položka se tady nemění: řádek není tlačítko', async () => {
  const { screen } = await openPriceList(serving(page([vinyl, strips])));

  expect(buttonNamed(screen, 'Pokládka vinylu, 350 Kč/m²')).toBeUndefined();
});

it('prázdný ceník Bára řekne větou, jak se naplní', async () => {
  const { screen } = await openPriceList(serving(page([])));

  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual([EMPTY]);
});

it('další stránku načte „Ukázat další“ kurzorem', async () => {
  const pages: Record<string, RecordPage> = { first: page([vinyl], 'cursor-2', 2), 'cursor-2': page([strips], null, 2) };
  const { screen, server } = await openPriceList((request) => ({ status: 200, body: pages[request.query.cursor ?? 'first'] }));

  await tap(buttonNamed(screen, 'Ukázat další'));
  await settle();

  expect(server.requests.at(-1)?.query).toEqual({ kind: 'price_list', cursor: 'cursor-2' });
  expect(readableOf(screen)).toHaveLength(2);
});

it('když čtení spadne, přihrádka to řekne místo prázdného stavu', async () => {
  const { screen } = await openPriceList(() => 'network');

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(textsOf(screen)).not.toContain('Ceník je zatím prázdný');
});

it.each([
  [0, 'zatím prázdný'],
  [1, '1 položka'],
  [3, '3 položky'],
  [14, '14 položek'],
])('dlaždice Ceník v celém šuplíku řekne počet všech položek ze serveru (%i) slovy „%s“, i čtečce', async (count, words) => {
  const { server, services } = fakeServices(() => ({ status: 200, body: { today: '2026-11-09', recent_days: [], sections: [{ name: 'price_list', count }] } }));
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <WholeDrawerScreen companyId={COMPANY} />
    </QueryClientProvider>,
  );
  await settle();

  // Šuplík a karta „Odnes si všechno“ (#1623), kvůli počtu na dlaždici nic dalšího.
  expect(server.requests.map((request) => request.path).sort()).toEqual([`/companies/${COMPANY}/drawer`, `/companies/${COMPANY}/exports`]);
  expect(buttonNamed(screen, `Ceník, ${words}`)).toBeDefined();
});
