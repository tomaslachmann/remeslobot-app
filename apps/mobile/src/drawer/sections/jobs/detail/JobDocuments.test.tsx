import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, readableOf, renderNative, tap, textsOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import type { RecordPage, RecordRow } from '../../../records/recordSource';
import { JobDetailScreen } from './JobDetailScreen';
import type { Job } from './useJob';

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

const JOB = '0192f0c1-7a3e-7000-8000-00000000000a';
const RECORDS_PATH = `/companies/${COMPANY}/drawer/records`;

const floor: Job = {
  address: `jobs/${JOB}`,
  title: 'Podlaha 2026',
  status: 'in_progress',
  close_reason: null,
  close_note: null,
  job_site_address: null,
  created_at: '2026-10-29T15:05:00+01:00',
  customer: { address: 'people/p-1', name: 'Jana Horáková', short_name: null, initial: null, name_forms: null },
  sentence: null,
  progress: null,
  quoted_at: null,
  muted: false,
  contacts: [],
  visits_count: 1,
  visits: [{ address: 'visits/1', starts_at: '2026-11-02T08:00:00+01:00', ends_at: '2026-11-02T15:00:00+01:00' }],
  room_id: null,
  work_balance: null,
};

const doc = (kind: 'quotes' | 'invoices', id: string, title: string, summary: string, date: string | null, status: string): RecordRow => ({
  address: `${kind}/${id}`,
  kind,
  title,
  subtitle: summary,
  date,
  status,
  initial: null,
  origin: null,
  job: null,
  document: { summary, date: null },
});
const page = (items: RecordRow[]): RecordPage => ({ items, count: items.length, next_cursor: null });

const quote = doc('quotes', 'q1', 'Nabídka: Podlaha 2026', 'Horáková, 12 546 Kč', '2026-10-28T10:00:00+01:00', 'sent');
const invoice = doc('invoices', 'i1', 'Faktura 2026000042', 'Horáková, 12 546 Kč', '2026-11-05T09:30:00+01:00', 'payable');

type Reply = { status: number; body?: unknown } | 'network';

async function open(documents: { quotes?: Reply; invoices?: Reply }, job: Job = floor) {
  const reply = (request: Recorded): Reply => {
    if (request.path !== RECORDS_PATH) return { status: 200, body: job };
    if (request.query.kind === 'quotes') return documents.quotes ?? { status: 200, body: page([]) };
    if (request.query.kind === 'invoices') return documents.invoices ?? { status: 200, body: page([]) };

    return { status: 200, body: page([]) };
  };
  const { server, services } = fakeServices(reply);
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <JobDetailScreen companyId={COMPANY} jobId={JOB} />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, server };
}

const headers = ({ screen }: Awaited<ReturnType<typeof open>>) =>
  visibleToReaderOf(screen)
    .filter((node) => node.props.accessibilityRole === 'header')
    .flatMap((node) => node.children);

it('doklady zakázky jsou pod kroky: nabídky, pak faktury, řádky jako v přihrádce Doklady (stav vpravo, název z druhu)', async () => {
  const shown = await open({ quotes: { status: 200, body: page([quote]) }, invoices: { status: 200, body: page([invoice]) } });

  expect(headers(shown)).toEqual(['Podlaha 2026', 'Kroky', 'Doklady']);
  expect(readableOf(shown.screen).map((node) => node.props.accessibilityLabel)).toEqual(expect.arrayContaining(['Nabídka: Podlaha 2026, Horáková, 12 546 Kč, Odeslána', 'Faktura 2026000042, Horáková, 12 546 Kč, Čeká']));
  expect(shown.server.requests.filter(({ query }) => query.kind === 'quotes' || query.kind === 'invoices').map(({ query }) => query)).toEqual([
    { kind: 'quotes', 'filters[job_id]': JOB },
    { kind: 'invoices', 'filters[job_id]': JOB },
  ]);
});

it('ťuknutí na nabídku a na fakturu otevře jejich detail jen s ID; druhé ťuknutí nic', async () => {
  const shown = await open({ quotes: { status: 200, body: page([quote]) }, invoices: { status: 200, body: page([invoice]) } });

  await tap(buttonNamed(shown.screen, /^Nabídka: Podlaha 2026/));
  await tap(buttonNamed(shown.screen, /^Faktura 2026000042/));

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/drawer/documents/quotes/[quote]', params: { company: COMPANY, quote: 'q1' } } }]);
});

it('zakázka bez dokladů nemá oddíl Doklady', async () => {
  const shown = await open({});

  expect(headers(shown)).toEqual(['Podlaha 2026', 'Kroky']);
});

it('kroky z dokladů jsou jen proběhlé a řazené s návštěvami podle času: odeslaná nabídka (`quoted_at`), návštěva, vystavená faktura', async () => {
  const shown = await open({ invoices: { status: 200, body: page([invoice]) } }, { ...floor, quoted_at: '2026-10-29T14:00:00+01:00' });

  expect(readableOf(shown.screen).map((node) => node.props.accessibilityLabel)).toEqual(
    expect.arrayContaining(['Nabídka odeslána, hotovo 29. 10.', 'Návštěva, hotovo 2. 11.', 'Faktura 2026000042 vystavena, hotovo 5. 11.']),
  );
  const steps = textsOf(shown.screen).filter((text) => /^(Nabídka odeslána|Návštěva|Faktura 2026000042 vystavena)$/.test(text));
  expect(steps).toEqual(['Nabídka odeslána', 'Návštěva', 'Faktura 2026000042 vystavena']);
});

it('žádné čekající kroky ani „přečtena“: zakázka bez odeslané nabídky a bez faktury má jen návštěvu', async () => {
  const shown = await open({ quotes: { status: 200, body: page([quote]) } });
  const texts = textsOf(shown.screen).join(' ');

  expect(texts).not.toContain('čeká');
  expect(texts).not.toContain('přečtena');
  expect(texts).not.toContain('po pokládce');
});

it('faktura bez dne vystavení krok nemá, ale v dokladech je', async () => {
  const shown = await open({ invoices: { status: 200, body: page([{ ...invoice, date: null }]) } });

  expect(textsOf(shown.screen)).not.toContain('Faktura 2026000042 vystavena');
  expect(buttonNamed(shown.screen, /^Faktura 2026000042/)).toBeDefined();
});

it('výpadek čtení dokladů řekne stav čtení a „Zkusit znovu“, kroky a zbytek detailu zůstanou', async () => {
  const shown = await open({ quotes: 'network' });

  expect(textsOf(shown.screen)).toEqual(expect.arrayContaining(['Kroky', 'Návštěva', networkFailure.message]));
  expect(buttonNamed(shown.screen, 'Zkusit znovu')).toBeDefined();
});
