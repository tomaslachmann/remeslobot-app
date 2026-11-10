import { QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, readableOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import type { DrawerDay } from '../../source/drawerSource';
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

const DAYS_PATH = `/companies/${COMPANY}/drawer/days`;
const day = (date: string, things: number, line: string): DrawerDay => ({ date, things, line });
const page = (items: DrawerDay[], next_cursor: string | null = null, count = items.length) => ({ items, count, next_cursor });

const today = day('2026-11-09', 11, 'Dnes · 11 věcí');
const thursday = day('2026-11-05', 5, 'čtvrtek · 5 věcí');
const tuesday = day('2026-11-03', 1, 'úterý · 1 věc');

type Reply = { status: number; body?: unknown } | 'network';

/** Přihrádka Dny nad falešným serverem; vstup do šuplíku (kvůli dnešku) i výpis dnů odpovídají podle `days`. */
async function openDays(days: (request: Recorded) => Reply) {
  const { server, services } = fakeServices((request) => (request.path === DAYS_PATH ? days(request) : { status: 200, body: { today: '2026-11-09', recent_days: [], sections: [] } }));
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <DrawerSectionScreen companyId={COMPANY} name="days" />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, server, listed: () => server.requests.filter(({ path }) => path === DAYS_PATH) };
}

const serving = (body: ReturnType<typeof page>) => () => ({ status: 200, body });

it('čte dny bez filtru a každý řekne datum slovy a řádek ze serveru; bez přepínače a bez nadpisů týdnů', async () => {
  const { screen, listed } = await openDays(serving(page([today, thursday, tuesday])));

  expect(listed().map(({ method, query }) => ({ method, query }))).toEqual([{ method: 'GET', query: {} }]);
  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual(['pondělí 9. listopadu, Dnes · 11 věcí', 'čtvrtek 5. listopadu, čtvrtek · 5 věcí', 'úterý 3. listopadu, úterý · 1 věc']);
  expect(byType(screen, 'Pressable').filter((node) => node.props.accessibilityRole === 'radio')).toEqual([]);
  expect(textsOf(screen)).toEqual(['Šuplík', 'Dny', 'PO', '9', 'Dnes · 11 věcí', 'ČT', '5', 'čtvrtek · 5 věcí', 'ÚT', '3', 'úterý · 1 věc']);
});

it('ťuknutí na den otevře jeho detail; druhé ťuknutí druhý detail neotevře', async () => {
  const { screen } = await openDays(serving(page([today, thursday])));

  await tap(buttonNamed(screen, 'čtvrtek 5. listopadu, čtvrtek · 5 věcí'));
  await tap(buttonNamed(screen, 'čtvrtek 5. listopadu, čtvrtek · 5 věcí'));

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/drawer/days/[date]', params: { company: COMPANY, date: '2026-11-05' } } }]);
});

it('bez dnů Bára řekne, jak se naplní', async () => {
  const { screen } = await openDays(serving(page([])));

  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual(['Zatím tu žádný den není. Jakmile spolu něco vyřídíme, najdeš tu každý den na jednom řádku.']);
});

it('další stránku načte „Ukázat další“ kurzorem, který poslal server', async () => {
  const pages: Record<string, ReturnType<typeof page>> = { first: page([today], '2026-11-09', 2), '2026-11-09': page([thursday], null, 2) };
  const { screen, listed } = await openDays((request) => ({ status: 200, body: pages[request.query.cursor ?? 'first'] }));

  await tap(buttonNamed(screen, 'Ukázat další'));
  await settle();

  expect(listed().at(-1)?.query).toEqual({ cursor: '2026-11-09' });
  expect(readableOf(screen)).toHaveLength(2);
});

it('když čtení spadne, přihrádka to řekne místo prázdného stavu', async () => {
  const { screen } = await openDays(() => 'network');

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(textsOf(screen)).not.toContain('Zatím tu žádný den není');
});

it.each([
  [0, 'zatím žádný'],
  [1, '1 den'],
  [3, '3 dny'],
  [12, '12 dnů'],
])('dlaždice Dny v celém šuplíku řekne počet dnů ze serveru (%i) slovy „%s“, i čtečce', async (count, words) => {
  const { services } = fakeServices(() => ({ status: 200, body: { today: '2026-11-09', recent_days: [], sections: [{ name: 'days', count }] } }));
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <WholeDrawerScreen companyId={COMPANY} />
    </QueryClientProvider>,
  );
  await settle();

  expect(buttonNamed(screen, `Dny, ${words}`)).toBeDefined();
});
