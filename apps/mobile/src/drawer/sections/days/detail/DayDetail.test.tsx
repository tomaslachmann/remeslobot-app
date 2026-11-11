import { QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, readableOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { DayDetailScreen } from './DayDetailScreen';
import type { Day } from './useDay';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const DAY_PATH = `/companies/${COMPANY}/drawer/days/2026-10-29`;

const stop = (id: number, title: string, subtitle: string, date: string | null): Day['stops'][number] => ({ address: `visits/${id}`, kind: 'visits', title, subtitle, date, status: null, initial: null, origin: null, job: null });

const svoboda = stop(1, 'Svoboda · pokládka vinylu', 'Bubeneč', '2026-10-29T08:00:00+01:00');
const horakova = stop(2, 'Horáková · zaměření', 'Dejvice', '2026-10-29T14:00:00+01:00');
const day = (stops: Day['stops'], steps: Day['steps']): Day => ({ day: { date: '2026-10-29', things: 11, line: 'čtvrtek · 11 věcí' }, stops, steps });
const busy = day([horakova, svoboda], [{ id: 'krok-2', kind: 'did', at: '2026-10-29T14:38:00+01:00' }, { id: 'krok-1', kind: 'proposed', at: '2026-10-29T11:20:00+01:00' }]);

/** Detail dne 29. 10. nad falešným serverem, který odpoví `body` (nebo spadne). */
async function openDay(body: Day | 'network') {
  const { server, services } = fakeServices(() => (body === 'network' ? 'network' : { status: 200, body }));
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <DayDetailScreen companyId={COMPANY} date="2026-10-29" />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, server };
}

it('čte den podle data a ukáže datum slovy a řádek s počtem věcí a zastávek', async () => {
  const { screen, server } = await openDay(busy);

  expect(server.requests.map(({ method, path }) => ({ method, path }))).toEqual([{ method: 'GET', path: DAY_PATH }]);
  expect(textsOf(screen)).toContain('Čtvrtek 29. října');
  expect(textsOf(screen)).toContain('11 věcí · 2 zastávky');
});

it('zastávky a kroky Báry jsou jedna osa podle času, ne podle pořadí ze serveru, a čtečka čte čas, název a poznámku', async () => {
  const { screen } = await openDay(busy);

  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual([
    '8:00, Svoboda · pokládka vinylu, Bubeneč',
    '11:20, Bára navrhla',
    '14:00, Horáková · zaměření, Dejvice',
    '14:38, Bára udělala',
  ]);
});

it('osa se jen čte: žádná položka není tlačítko, tlačítko je jen pilulka zpět', async () => {
  const { screen } = await openDay(busy);

  expect(byType(screen, 'Pressable').map((node) => node.props.accessibilityLabel)).toEqual(['Zpět na dny']);
});

it('den bez zastávek a kroků řekne větou, že tu nic není, a řádek počtů ukáže nuly', async () => {
  const { screen } = await openDay({ day: { date: '2026-10-29', things: 0, line: 'čtvrtek · 0 věcí' }, stops: [], steps: [] });

  expect(textsOf(screen)).toContain('žádná věc · žádná zastávka');
  expect(textsOf(screen)).toContain('Na ose dne zatím nic není');
});

it('zastávka bez data je na začátku osy a nemá čas', async () => {
  const { screen } = await openDay(day([horakova, stop(3, 'Plot', 'Řepy', null)], []));

  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual(['Plot, Řepy', '14:00, Horáková · zaměření, Dejvice']);
});

it('vícedenní návštěva, která začala dřív, je na začátku osy bez času, ať se čas jiného dne nevydává za čas tohoto', async () => {
  const { screen } = await openDay(day([horakova, stop(4, 'Podlaha', 'Bubeneč', '2026-10-28T16:00:00+01:00')], []));

  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual(['Podlaha, Bubeneč', '14:00, Horáková · zaměření, Dejvice']);
});

it('pilulka zpět vede do přihrádky Dny, jen jednou', async () => {
  const { screen } = await openDay(busy);

  await tap(buttonNamed(screen, 'Zpět na dny'));
  await tap(buttonNamed(screen, 'Zpět na dny'));

  expect(nativeSystem.navigations).toEqual([{ method: 'dismissTo', href: { pathname: '/(app)/companies/[company]/drawer/sections/[section]', params: { company: COMPANY, section: 'days' } } }]);
});

it('když čtení spadne, detail to řekne a nic neukáže', async () => {
  const { screen } = await openDay('network');

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(textsOf(screen)).not.toContain('Na ose dne zatím nic není');
});
