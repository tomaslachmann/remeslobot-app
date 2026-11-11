import { QueryClientProvider } from '@tanstack/react-query';
import type { ReactElement } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, byType, readableOf, renderNative, tap, textsOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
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

const RECORDS_PATH = `/companies/${COMPANY}/drawer/records`;
const MORE = 'Ukázat další';
const EMPTY_CUSTOMERS = 'Zatím tu nikdo není. Řekni mi, pro koho děláš, nebo počkej, až se někdo ozve. Každého si sem zapíšu.';
const EMPTY_OTHERS = 'Zatím tu nikdo další není. Řekni mi o prodejně, kolegovi nebo účetní, třeba „Liška je kolega, truhlář“, a zapíšu si je sem.';

const person = (id: number, title: string, initial: string | null, subtitle: string | null = null): RecordRow => ({
  address: `people/${id}`,
  kind: 'people',
  title,
  subtitle,
  date: '2026-11-09T08:00:00+01:00',
  status: null,
  initial,
  origin: null,
  job: null,
});
const page = (items: RecordRow[], next_cursor: string | null = null, count = items.length): RecordPage => ({ items, count, next_cursor });

const dvorak = person(1, 'Jan Dvořák', 'D', '+420 777 000 001');
const dvorakova = person(2, 'Eva Dvořáková', 'D');
const horakova = person(3, 'Jana Horáková', 'H');
const kubin = person(4, 'Podlahy Kubín', 'K');

type Reply = { status: number; body?: unknown } | 'network';

/** Otevře obrazovku šuplíku nad falešným serverem, který odpovídá podle `reply`. */
async function show(element: ReactElement, reply: (request: Recorded) => Reply) {
  const { server, services } = fakeServices(reply);
  provideServices(services);
  const screen = await renderNative(<QueryClientProvider client={createQueryClient()}>{element}</QueryClientProvider>);
  await settle();

  return { screen, server };
}

/** Přihrádka Lidé nad serverem, který odpovídá podle filtru `group`; pohled, který test neuvádí, je prázdný. */
const openPeople = (byGroup: Record<string, RecordPage | 'network'>) =>
  show(<DrawerSectionScreen companyId={COMPANY} name="people" />, (request) => {
    const reply = byGroup[request.query['filters[group]'] ?? ''] ?? page([]);

    return reply === 'network' ? reply : { status: 200, body: reply };
  });

type Shown = Awaited<ReturnType<typeof openPeople>>;
const peopleRows = ({ screen }: Shown) => readableOf(screen).map((node) => node.props.accessibilityLabel);
const letters = ({ screen }: Shown) =>
  visibleToReaderOf(screen)
    .filter((node) => node.props.accessibilityRole === 'header')
    .flatMap((node) => node.children);
const peopleViews = ({ screen }: Shown) =>
  byType(screen, 'Pressable')
    .filter((node) => node.props.accessibilityRole === 'radio')
    .map((node) => [node.props.accessibilityLabel, node.props.accessibilityState.checked]);
const switchView = async (shown: Shown, label: string) => {
  await tap(byLabel(shown.screen, label));
  await settle();
};

it('otevře se na zákaznících abecedně ze serveru; oba pohledy čte hned a přepínač řekne jejich počty', async () => {
  const shown = await openPeople({ customers: page([dvorak, dvorakova, horakova], 'cursor-2', 24), others: page([kubin], null, 5) });

  expect(shown.server.requests.map(({ method, path, query }) => ({ method, path, query }))).toEqual([
    { method: 'GET', path: RECORDS_PATH, query: { kind: 'people', 'filters[group]': 'customers', 'filters[order]': 'alphabetical' } },
    { method: 'GET', path: RECORDS_PATH, query: { kind: 'people', 'filters[group]': 'others', 'filters[order]': 'alphabetical' } },
  ]);
  expect(peopleViews(shown)).toEqual([['Zákazníci · 24', true], ['Ostatní · 5', false]]);
  expect(peopleRows(shown)).toEqual(['Jan Dvořák, +420 777 000 001', 'Eva Dvořáková', 'Jana Horáková']);
  expect(byLabel(shown.screen, 'Koho chceš vidět')?.props.accessibilityRole).toBe('radiogroup');
});

it('lidé jsou pod písmenem své iniciály od modelu; čtečka písmeno ohlásí jako nadpis a avatar přeskočí', async () => {
  const shown = await openPeople({ customers: page([dvorak, dvorakova, horakova]) });

  expect(letters(shown)).toEqual(['Lidé', 'D', 'H']);
  expect(textsOf(shown.screen)).toEqual(['Šuplík', 'Lidé', 'Zákazníci · 3', 'Ostatní · 0', 'D', 'D', 'Jan Dvořák', '+420 777 000 001', 'D', 'Eva Dvořáková', 'H', 'H', 'Jana Horáková']);
});

it('člověk bez iniciály písmeno nad sebou nemá a řadí se, jak ho poslal server', async () => {
  const shown = await openPeople({ customers: page([dvorak, person(9, '+420 777 123 456', null), horakova]) });

  expect(letters(shown)).toEqual(['Lidé', 'D', 'H']);
  expect(peopleRows(shown)).toEqual(['Jan Dvořák, +420 777 000 001', '+420 777 123 456', 'Jana Horáková']);
});

it('„Ostatní“ ukáže lidi bez role zákazníka; bez nich Bára řekne, jak se sem někdo dostane', async () => {
  const shown = await openPeople({ customers: page([horakova]), others: page([kubin]) });

  await switchView(shown, 'Ostatní · 1');

  expect(peopleRows(shown)).toEqual(['Podlahy Kubín']);

  const empty = await openPeople({ customers: page([]), others: page([]) });

  expect(peopleRows(empty)).toEqual([EMPTY_CUSTOMERS]);

  await switchView(empty, 'Ostatní · 0');

  expect(peopleRows(empty)).toEqual([EMPTY_OTHERS]);
});

it('další stránku načte „Ukázat další“ kurzorem se stejným pohledem a řazením', async () => {
  const pages: Record<string, RecordPage> = { first: page([dvorak], 'cursor-2', 2), 'cursor-2': page([horakova], null, 2) };
  const shown = await show(<DrawerSectionScreen companyId={COMPANY} name="people" />, (request) =>
    request.query['filters[group]'] === 'customers' ? { status: 200, body: pages[request.query.cursor ?? 'first'] } : { status: 200, body: page([]) },
  );

  await tap(buttonNamed(shown.screen, MORE));
  await settle();

  expect(shown.server.requests.at(-1)?.query).toEqual({ kind: 'people', 'filters[group]': 'customers', 'filters[order]': 'alphabetical', cursor: 'cursor-2' });
  expect(readableOf(shown.screen).map((node) => node.props.accessibilityLabel)).toEqual(['Jan Dvořák, +420 777 000 001', 'Jana Horáková']);
});

it('když první čtení spadne, přihrádka to řekne místo prázdného stavu', async () => {
  const shown = await openPeople({ customers: 'network' });

  expect(textsOf(shown.screen)).toContain(networkFailure.message);
  expect(textsOf(shown.screen)).not.toContain('Zatím tu nikdo není');
});

it.each([
  [0, 'zatím nikdo'],
  [1, '1 člověk'],
  [3, '3 lidé'],
  [24, '24 lidí'],
])('dlaždice Lidé v celém šuplíku řekne počet lidí ze serveru (%i) slovy „%s“, i čtečce', async (count, words) => {
  const { screen } = await show(<WholeDrawerScreen companyId={COMPANY} />, () => ({
    status: 200,
    body: { today: '2026-11-09', recent_days: [], sections: [{ name: 'people', count }] },
  }));

  expect(buttonNamed(screen, `Lidé, ${words}`)).toBeDefined();
});
