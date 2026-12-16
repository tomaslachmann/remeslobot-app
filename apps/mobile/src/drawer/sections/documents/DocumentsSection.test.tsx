import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, readableOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import type { RecordPage, RecordRow } from '../../records/recordSource';
import { DrawerSectionScreen } from '../../section/DrawerSectionScreen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  await unmountAll();
  onlineManager.setOnline(true);
});

const RECORDS_PATH = `/companies/${COMPANY}/drawer/records`;
const INVOICE = '0192f0c1-7a3e-7000-8000-0000000000d1';

const invoice = (id: string, title: string, subtitle: string | null, status: string | null): RecordRow => ({ address: `invoices/${id}`, kind: 'invoices', title, subtitle, date: null, status, initial: null, origin: null, job: null });
const page = (items: RecordRow[]): RecordPage => ({ items, count: items.length, next_cursor: null });

const payable = invoice(INVOICE, 'Faktura 2026000042', 'Svoboda, 15 130 Kč', 'payable');
const overdue = invoice('d2', 'Faktura 2026000041', 'Novák, 2 375 Kč', 'overdue');
const paid = invoice('d3', 'Faktura 2026000038', null, 'paid');

async function open(items: RecordRow[]) {
  const { server, services } = fakeServices(() => ({ status: 200, body: page(items) }));
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <DrawerSectionScreen companyId={COMPANY} name="documents" />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, server };
}

it('čte faktury a řádek řekne název, podtitul a stav úhrady slovem', async () => {
  const { screen, server } = await open([payable, overdue, paid]);

  expect(server.requests.filter(({ path }) => path === RECORDS_PATH).map(({ query }) => query)).toEqual([{ kind: 'invoices' }]);
  expect(textsOf(screen)).toEqual(['Šuplík', 'Doklady', 'Faktura 2026000042', 'Svoboda, 15 130 Kč', 'K úhradě', 'Faktura 2026000041', 'Novák, 2 375 Kč', 'Po splatnosti', 'Faktura 2026000038', 'Zaplaceno']);
  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toContain('Faktura 2026000038, Zaplaceno');
});

it('řádek je tlačítko, které otevře detail dokladu s názvem a podtitulem; druhé ťuknutí druhý detail neotevře', async () => {
  const { screen } = await open([payable, overdue]);

  await tap(buttonNamed(screen, 'Faktura 2026000042, Svoboda, 15 130 Kč, K úhradě'));
  await tap(buttonNamed(screen, 'Faktura 2026000041, Novák, 2 375 Kč, Po splatnosti'));

  expect(nativeSystem.navigations).toEqual([
    { method: 'navigate', href: { pathname: '/(app)/companies/[company]/drawer/documents/[document]', params: { company: COMPANY, document: INVOICE, title: 'Faktura 2026000042', subtitle: 'Svoboda, 15 130 Kč' } } },
  ]);
});

it('doklad bez podtitulu ho do adresy detailu nedává', async () => {
  const { screen } = await open([paid]);

  await tap(buttonNamed(screen, 'Faktura 2026000038, Zaplaceno'));

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/drawer/documents/[document]', params: { company: COMPANY, document: 'd3', title: 'Faktura 2026000038' } } }]);
});

it('bez dokladů Bára řekne, že tu zatím žádný není', async () => {
  const { screen } = await open([]);

  expect(textsOf(screen)).toContain('Zatím tu žádný doklad není');
});
