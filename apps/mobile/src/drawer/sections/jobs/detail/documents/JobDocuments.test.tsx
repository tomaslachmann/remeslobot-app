import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, readableOf, renderNative, tap, textsOf, touchableOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import type { RecordPage, RecordRow } from '../../../../records/recordSource';
import { memoryRecords } from '../../../../records/memories/memoryFixtures';
import { JobDetailScreen } from '../JobDetailScreen';
import { JobDocuments } from './JobDocuments';
import type { Job } from '../useJob';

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

const doc = (kind: 'quotes' | 'invoices', id: string, title: string, summary: string, date: string | null, status: string, sent_at?: string | null): RecordRow => ({
  address: `${kind}/${id}`,
  kind,
  title,
  subtitle: summary,
  date,
  status,
  initial: null,
  origin: null,
  job: null,
  document: { summary, date: null, ...(sent_at === undefined ? {} : { sent_at }) },
});
const page = (items: RecordRow[]): RecordPage => ({ items, count: items.length, next_cursor: null });

const quote = doc('quotes', 'q1', 'Nabídka: Podlaha 2026', 'Horáková, 12 546 Kč', '2026-10-28T10:00:00+01:00', 'sent', '2026-10-29T14:00:00+01:00');
const invoice = doc('invoices', 'i1', 'Faktura 2026000042', 'Horáková, 12 546 Kč', '2026-11-05T09:30:00+01:00', 'payable');

type Reply = { status: number; body?: unknown } | 'network';
type Replies = { quotes?: Reply | (() => Reply); invoices?: Reply | (() => Reply) };

async function open(documents: Replies, job: Job = floor) {
  const answer = (reply: Reply | (() => Reply) | undefined): Reply => (reply === undefined ? { status: 200, body: page([]) } : typeof reply === 'function' ? reply() : reply);
  const reply = (request: Recorded): Reply => {
    if (request.path !== RECORDS_PATH) return { status: 200, body: job };
    if (request.query.kind === 'quotes') return answer(documents.quotes);
    if (request.query.kind === 'invoices') return answer(documents.invoices);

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

const buttonsNamed = ({ screen }: Awaited<ReturnType<typeof open>>, label: string) => touchableOf(screen).filter((node) => node.props.accessibilityLabel === label);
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

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/drawer/documents/quotes/[quote]', params: { company: COMPANY, quote: 'q1', from: 'job' } } }]);
});

it('zakázka bez dokladů nemá oddíl Doklady', async () => {
  const shown = await open({});

  expect(headers(shown)).toEqual(['Podlaha 2026', 'Kroky']);
});

const ok = (...rows: RecordRow[]): Reply => ({ status: 200, body: page(rows) });
const stepsOf = (shown: Awaited<ReturnType<typeof open>>) => textsOf(shown.screen).filter((text) => /^(Nabídka odeslána|Návštěva|Faktura \d+ vystavena)$/.test(text));

it('kroky z dokladů jsou jen proběhlé a řazené s návštěvami podle času: odeslání nabídky, návštěva, vystavená faktura', async () => {
  const shown = await open({ quotes: ok(quote), invoices: ok(invoice) });

  expect(readableOf(shown.screen).map((node) => node.props.accessibilityLabel)).toEqual(
    expect.arrayContaining(['Nabídka odeslána, hotovo 29. 10.', 'Návštěva, hotovo 2. 11.', 'Faktura 2026000042 vystavena, hotovo 5. 11.']),
  );
  expect(stepsOf(shown)).toEqual(['Nabídka odeslána', 'Návštěva', 'Faktura 2026000042 vystavena']);
});

it('krok „Nabídka odeslána“ zůstane i po přijetí a po uzavření zakázky, když `quoted_at` zakázky už je null', async () => {
  const accepted = { ...quote, status: 'accepted' };
  const shown = await open({ quotes: ok(accepted) }, { ...floor, status: 'completed', quoted_at: null });

  expect(stepsOf(shown)).toEqual(['Nabídka odeslána', 'Návštěva']);
});

it('tři verze nabídky: stažené krok nemají, platná ho má jednou; stažené zůstávají v oddílu Doklady', async () => {
  const older = (id: string) => ({ ...quote, address: `quotes/${id}`, status: 'withdrawn' });
  const shown = await open({ quotes: ok(quote, older('q2'), older('q3')) });

  expect(stepsOf(shown)).toEqual(['Nabídka odeslána', 'Návštěva']);
  expect(readableOf(shown.screen).filter((node) => String(node.props.accessibilityLabel).startsWith('Nabídka: Podlaha 2026'))).toHaveLength(3);
});

it('jediná stažená nabídka nemá krok „Nabídka odeslána“, přijatá ho drží', async () => {
  const withdrawn = await open({ quotes: ok({ ...quote, status: 'withdrawn' }) });
  const accepted = await open({ quotes: ok({ ...quote, status: 'accepted' }) });

  expect(stepsOf(withdrawn)).toEqual(['Návštěva']);
  expect(stepsOf(accepted)).toEqual(['Nabídka odeslána', 'Návštěva']);
});

it('koncept nabídky (bez `sent_at`) krok nemá; žádné čekající kroky ani „přečtena“', async () => {
  const shown = await open({ quotes: ok({ ...quote, status: 'draft', document: { summary: 'x', date: null, sent_at: null } }) });
  const texts = textsOf(shown.screen).join(' ');

  expect(stepsOf(shown)).toEqual(['Návštěva']);
  for (const word of ['čeká', 'přečtena', 'po pokládce']) expect(texts).not.toContain(word);
});

it('zakázka bez návštěv, jen s fakturou, má jediný krok z dokladu', async () => {
  const shown = await open({ invoices: ok(invoice) }, { ...floor, visits_count: 0, visits: [] });

  expect(headers(shown)).toEqual(['Podlaha 2026', 'Kroky', 'Doklady']);
  expect(stepsOf(shown)).toEqual(['Faktura 2026000042 vystavena']);
});

it('faktura z jiného roku, než je letošní, nese v kroku rok', async () => {
  const shown = await open({ invoices: ok({ ...invoice, date: '2025-12-30T09:30:00+01:00' }) }, { ...floor, visits_count: 0, visits: [] });

  expect(readableOf(shown.screen).map((node) => node.props.accessibilityLabel)).toContain('Faktura 2026000042 vystavena, hotovo 30. 12. 2025');
});

it('faktura bez dne vystavení krok nemá, ale v dokladech je', async () => {
  const shown = await open({ invoices: ok({ ...invoice, date: null }) });

  expect(textsOf(shown.screen)).not.toContain('Faktura 2026000042 vystavena');
  expect(buttonNamed(shown.screen, /^Faktura 2026000042/)).toBeDefined();
});

it('při výpadku nad načtenými řádky je jedna chyba a jedno „Zkusit znovu“, které obnoví oba výpisy; řádky zůstávají', async () => {
  const retried: string[] = [];
  const state = (kind: string, rows: RecordRow[]) => memoryRecords(rows, { failure: networkFailure.message, retry: () => retried.push(kind) });
  const screen = await renderNative(<JobDocuments documents={{ quotes: state('quotes', [quote]), invoices: state('invoices', [invoice]) }} onOpen={() => undefined} />);

  expect(textsOf(screen).filter((text) => text === networkFailure.message)).toHaveLength(1);
  expect(touchableOf(screen).filter((node) => node.props.accessibilityLabel === 'Zkusit znovu')).toHaveLength(1);
  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Nabídka: Podlaha 2026', 'Faktura 2026000042']));

  await tap(buttonNamed(screen, 'Zkusit znovu'));

  expect(retried).toEqual(['quotes', 'invoices']);
});

it('selže jeden výpis: druhý se ukáže, kroky z něj zůstanou, chyba je jednou s jedním „Zkusit znovu“', async () => {
  const shown = await open({ quotes: 'network', invoices: ok(invoice) });

  expect(textsOf(shown.screen)).toEqual(expect.arrayContaining(['Doklady', 'Faktura 2026000042', 'Faktura 2026000042 vystavena', networkFailure.message]));
  expect(textsOf(shown.screen).filter((text) => text === networkFailure.message)).toHaveLength(1);
  expect(buttonsNamed(shown, 'Zkusit znovu')).toHaveLength(1);
});

it('selžou oba výpisy: jedna chyba s jedním „Zkusit znovu“, které načte oba znovu a ukáže doklady i kroky', async () => {
  let down = true;
  const shown = await open({ quotes: () => (down ? 'network' : ok(quote)), invoices: () => (down ? 'network' : ok(invoice)) });

  expect(textsOf(shown.screen).filter((text) => text === networkFailure.message)).toHaveLength(1);
  expect(buttonsNamed(shown, 'Zkusit znovu')).toHaveLength(1);

  down = false;
  await tap(buttonNamed(shown.screen, 'Zkusit znovu'));
  await settle();

  expect(headers(shown)).toEqual(['Podlaha 2026', 'Kroky', 'Doklady']);
  expect(stepsOf(shown)).toEqual(['Nabídka odeslána', 'Návštěva', 'Faktura 2026000042 vystavena']);
  expect(textsOf(shown.screen)).not.toContain(networkFailure.message);
});

it('dokud se doklady čtou, oddíl ani jeho nadpis nejsou vidět (neposkočí)', async () => {
  const never = () => new Promise<Reply>(() => undefined) as unknown as Reply;
  const shown = await open({ quotes: never, invoices: never });

  expect(headers(shown)).toEqual(['Podlaha 2026', 'Kroky']);
});
