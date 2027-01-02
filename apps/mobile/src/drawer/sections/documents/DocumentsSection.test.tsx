import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, byType, readableOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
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

beforeEach(() => {
  resetNativeSystem();
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date(2026, 10, 10, 12, 0));
});
afterEach(async () => {
  await unmountAll();
  vi.useRealTimers();
  onlineManager.setOnline(true);
});

const RECORDS_PATH = `/companies/${COMPANY}/drawer/records`;
const INVOICE = '0192f0c1-7a3e-7000-8000-0000000000d1';

type DocumentDate = { kind: 'due' | 'valid_until' | 'lapsed'; day: string } | null;

/** Řádek dokladu, jak ho posílá server: `subtitle` je pro Báru (s ISO datem), aplikace skládá podtitulek ze `document`. */
const row = (kind: 'invoices' | 'quotes', id: string, title: string, summary: string | null, date: DocumentDate, status: string | null): RecordRow => ({
  address: `${kind}/${id}`,
  kind,
  title,
  subtitle: summary === null ? null : `${summary}${date === null ? '' : `, ${date.kind} ${date.day}`}`,
  date: null,
  status,
  initial: null,
  origin: null,
  job: null,
  ...(summary === null ? {} : { document: { summary, date } }),
});
const page = (items: RecordRow[], count = items.length): RecordPage => ({ items, count, next_cursor: null });

const payable = row('invoices', INVOICE, 'Faktura 2026000042', 'Svoboda, 15 130 Kč, zbývá 15 130 Kč', { kind: 'due', day: '2026-11-12' }, 'payable');
const overdue = row('invoices', 'd2', 'Faktura 2026000041', 'Novák, 2 375 Kč', { kind: 'due', day: '2025-10-22' }, 'overdue');
const paid = row('invoices', 'd3', 'Faktura 2026000038', null, null, 'paid');
const valid = row('quotes', 'q1', 'Nabídka: Pokládka vinylu', 'Dvořák, 24 200 Kč', { kind: 'valid_until', day: '2026-12-03' }, 'sent');
const lapsed = row('quotes', 'q2', 'Nabídka: Koupelna', 'Malý, 80 000 Kč', { kind: 'lapsed', day: '2026-10-30' }, 'sent');
const draft = row('quotes', 'q3', 'Nabídka: Okna', 'Kubín, 9 000 Kč', null, 'draft');

type Reply = { status: number; body?: unknown } | 'network';

/** Přihrádka Doklady nad serverem, který odpovídá podle druhu výpisu; druh, který test neuvádí, je prázdný. */
async function open(byKind: Record<string, RecordPage>) {
  const { server, services } = fakeServices((request): Reply => ({ status: 200, body: byKind[request.query.kind ?? ''] ?? page([]) }));
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <DrawerSectionScreen companyId={COMPANY} name="documents" />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, server };
}

const views = ({ screen }: Awaited<ReturnType<typeof open>>) =>
  byType(screen, 'Pressable')
    .filter((node) => node.props.accessibilityRole === 'radio')
    .map((node) => [node.props.accessibilityLabel, node.props.accessibilityState.checked]);

const switchView = async ({ screen }: Awaited<ReturnType<typeof open>>, label: string) => {
  await tap(byLabel(screen, label));
  await settle();
};

const requestedKinds = ({ server }: Awaited<ReturnType<typeof open>>) => server.requests.filter(({ path }) => path === RECORDS_PATH).map(({ query }) => query.kind);

const ALL = { documents: page([payable, valid, overdue, lapsed, draft, paid], 12), invoices: page([payable, overdue, paid], 9), quotes: page([valid, lapsed, draft], 3) };

it('otevře se na „Vše“, čte druh documents a přepínač řekne počty všech tří pohledů', async () => {
  const shown = await open(ALL);

  expect(requestedKinds(shown).sort()).toEqual(['documents', 'invoices', 'quotes']);
  expect(views(shown)).toEqual([['Vše · 12', true], ['Faktury · 9', false], ['Nabídky · 3', false]]);
  expect(byLabel(shown.screen, 'Které doklady chceš vidět')?.props.accessibilityRole).toBe('radiogroup');
});

it('podtitulek řádku je věta ze serveru a datum slovy podle druhu data; den je ve stejném formátu jako v detailu (rok jen z jiného roku)', async () => {
  const { screen } = await open(ALL);
  const nb = (text: string) => text.replaceAll(' ', '\u00a0');

  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual([
    `Faktura 2026000042, Svoboda, 15 130 Kč, zbývá 15 130 Kč, splatnost\u00a0${nb('12. 11.')}, Čeká`,
    `Nabídka: Pokládka vinylu, Dvořák, 24 200 Kč, platí\u00a0do\u00a0${nb('3. 12.')}, Odeslána`,
    `Faktura 2026000041, Novák, 2 375 Kč, splatnost\u00a0${nb('22. 10. 2025')}, Po splatnosti`,
    `Nabídka: Koupelna, Malý, 80 000 Kč, platnost\u00a0skončila\u00a0${nb('30. 10.')}, Propadla`,
    'Nabídka: Okna, Kubín, 9 000 Kč, Koncept',
    'Faktura 2026000038, Zaplaceno',
  ]);
});

it('ISO datum z podtitulku pro Báru se v řádku neukáže', async () => {
  const { screen } = await open(ALL);

  expect(textsOf(screen).filter((text) => text.includes('2026-'))).toEqual([]);
});

it('přepnutí na Faktury ukáže faktury ze serveru a na Nabídky nabídky', async () => {
  const shown = await open(ALL);

  await switchView(shown, 'Faktury · 9');
  expect(views(shown)).toEqual([['Vše · 12', false], ['Faktury · 9', true], ['Nabídky · 3', false]]);
  expect(readableOf(shown.screen).map((node) => node.props.accessibilityLabel.split(',')[0])).toEqual(['Faktura 2026000042', 'Faktura 2026000041', 'Faktura 2026000038']);

  await switchView(shown, 'Nabídky · 3');
  expect(readableOf(shown.screen).map((node) => node.props.accessibilityLabel.split(',')[0])).toEqual(['Nabídka: Pokládka vinylu', 'Nabídka: Koupelna', 'Nabídka: Okna']);
});

it('řádek faktury je tlačítko, které otevře detail dokladu jen s jeho ID; druhé ťuknutí druhý detail neotevře', async () => {
  const { screen } = await open(ALL);

  await tap(buttonNamed(screen, /^Faktura 2026000042/));
  await tap(buttonNamed(screen, /^Faktura 2026000041/));

  expect(nativeSystem.navigations).toEqual([
    { method: 'navigate', href: { pathname: '/(app)/companies/[company]/drawer/documents/[document]', params: { company: COMPANY, document: INVOICE } } },
  ]);
});

it('řádek nabídky je tlačítko, které otevře detail nabídky jen s jejím ID; druhé ťuknutí druhý detail neotevře', async () => {
  const { screen } = await open(ALL);

  await tap(buttonNamed(screen, /^Nabídka: Pokládka vinylu/));
  await tap(buttonNamed(screen, /^Nabídka: Koupelna/));

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/drawer/documents/quotes/[quote]', params: { company: COMPANY, quote: 'q1' } } }]);
});

it.each([
  ['draft', 'Koncept'],
  ['sent', 'Odeslána'],
  ['accepted', 'Přijata'],
  ['declined', 'Odmítnuta'],
  ['expired', 'Propadla'],
  ['withdrawn', 'Stažena'],
])('nabídka ve stavu %s má vpravo slovo „%s“', async (state, word) => {
  const quote = row('quotes', 'q9', 'Nabídka: Podlaha', 'Kubín, 9 000 Kč', null, state);
  const { screen } = await open({ documents: page([quote]), invoices: page([]), quotes: page([quote]) });

  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual([`Nabídka: Podlaha, Kubín, 9 000 Kč, ${word}`]);
});

it('stav nabídky, který aplikace nezná (novější server), nemá vpravo žádné slovo', async () => {
  const quote = row('quotes', 'q9', 'Nabídka: Podlaha', 'Kubín, 9 000 Kč', null, 'something_new');
  const { screen } = await open({ documents: page([quote]), invoices: page([]), quotes: page([quote]) });

  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual(['Nabídka: Podlaha, Kubín, 9 000 Kč']);
});

it('řádek bez údaje o dokladu (starší server) nechá podtitulek ze serveru', async () => {
  const old: RecordRow = { ...payable, document: undefined, subtitle: 'Svoboda, 15 130 Kč' };
  const { screen } = await open({ documents: page([old]), invoices: page([old]), quotes: page([]) });

  expect(textsOf(screen)).toContain('Svoboda, 15 130 Kč');
});

it('bez dokladů Bára řekne, že tu zatím žádný není, a v pohledu Nabídky, že tu není nabídka', async () => {
  const shown = await open({});

  expect(textsOf(shown.screen)).toContain('Zatím tu žádný doklad není');

  await switchView(shown, 'Nabídky · 0');
  expect(textsOf(shown.screen)).toContain('Zatím tu žádná nabídka není');
});

it.each([
  [0, 'zatím žádný'],
  [1, '1 doklad'],
  [3, '3 doklady'],
  [12, '12 dokladů'],
])('dlaždice Doklady v celém šuplíku řekne počet dokladů ze serveru (%i) slovy „%s“', async (count, words) => {
  const { server, services } = fakeServices(() => ({ status: 200, body: { today: '2026-11-09', recent_days: [], sections: [{ name: 'documents', count }] } }));
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <WholeDrawerScreen companyId={COMPANY} />
    </QueryClientProvider>,
  );
  await settle();

  expect(server.requests).not.toHaveLength(0);
  expect(buttonNamed(screen, `Doklady, ${words}`)).toBeDefined();
});
