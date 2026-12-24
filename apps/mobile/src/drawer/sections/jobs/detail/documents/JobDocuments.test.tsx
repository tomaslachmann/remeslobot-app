import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { documentPdfTexts } from '@/documents/pdf/documentPdfTexts';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, readableOf, renderNative, tap, textsOf, touchableOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import type { RecordPage, RecordRow } from '../../../../records/recordSource';
import { memoryRecords } from '../../../../records/memories/memoryFixtures';
import { drawerTexts } from '../../../../drawerTexts';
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
  money: null,
  handover_protocol: null,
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

type Reply = { status: number; body?: unknown; text?: string } | 'network';
type Replies = { pdf?: Reply; quotes?: Reply | (() => Reply); invoices?: Reply | (() => Reply) };

async function open(documents: Replies, job: Job = floor) {
  const answer = (reply: Reply | (() => Reply) | undefined): Reply => (reply === undefined ? { status: 200, body: page([]) } : typeof reply === 'function' ? reply() : reply);
  const reply = (request: Recorded): Reply => {
    if (request.path.endsWith('/pdf')) return answer(documents.pdf);
    if (request.path !== RECORDS_PATH) return { status: 200, body: job };
    if (request.query.kind === 'quotes') return answer(documents.quotes);
    if (request.query.kind === 'invoices') return answer(documents.invoices);

    return { status: 200, body: page([]) };
  };
  const { server, services, pdfs } = fakeServices(reply);
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <JobDetailScreen companyId={COMPANY} jobId={JOB} />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, server, pdfs };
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
const stepsOf = (shown: Awaited<ReturnType<typeof open>>) => textsOf(shown.screen).filter((text) => /^(Nabídka (odeslána|přijata|odmítnuta)|Návštěva|Faktura \d+ (vystavena|uhrazena))$/.test(text));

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
  const screen = await renderNative(<JobDocuments documents={{ companyId: COMPANY, quotes: state('quotes', [quote]), invoices: state('invoices', [invoice]) }} onOpen={() => undefined} />);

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

it('během opakování po neúspěchu obou výpisů oddíl nezmizí a načítá se jednou za oba', async () => {
  let down = true;
  const never = () => new Promise<Reply>(() => undefined) as unknown as Reply;
  const shown = await open({ quotes: () => (down ? 'network' : never()), invoices: () => (down ? 'network' : never()) });

  down = false;
  await tap(buttonNamed(shown.screen, 'Zkusit znovu'));
  await settle();

  expect(headers(shown)).toContain('Doklady');
  expect(visibleToReaderOf(shown.screen).filter((node) => node.type === 'ActivityIndicator').map((node) => node.props.accessibilityLabel)).toEqual([drawerTexts.documents.loading]);
});

it('člen firmy (oba výpisy `records_owner_only`): věta serveru je jednou a „Zkusit znovu“ se nenabízí', async () => {
  const refused: Reply = { status: 422, body: { code: 'records_owner_only', message: 'Tohle vidí jen vlastník firmy.' } };
  const shown = await open({ quotes: refused, invoices: refused });

  expect(textsOf(shown.screen).filter((text) => text === 'Tohle vidí jen vlastník firmy.')).toHaveLength(1);
  expect(buttonsNamed(shown, 'Zkusit znovu')).toHaveLength(0);
});

it('dokud se doklady čtou, oddíl ani jeho nadpis nejsou vidět (neposkočí)', async () => {
  const never = () => new Promise<Reply>(() => undefined) as unknown as Reply;
  const shown = await open({ quotes: never, invoices: never });

  expect(headers(shown)).toEqual(['Podlaha 2026', 'Kroky']);
});

const version = { ...quote, document: { ...quote.document!, revision_no: 2, pdf_revision_id: 'revision-2' } };

it('řadí odpovědi a doplacení s návštěvou podle času, čtečka řekne den a stažená nabídka nemá žádný krok', async () => {
  const accepted = { ...version, status: 'accepted', document: { ...version.document, accepted_at: '2026-11-02T09:00:00+01:00' } };
  const declined = { ...quote, address: 'quotes/q2', status: 'declined', document: { ...quote.document!, sent_at: '2026-10-27T09:00:00+01:00', declined_at: '2026-10-28T15:00:00+01:00' } };
  const withdrawn = { ...declined, address: 'quotes/q3', status: 'withdrawn' };
  const paid = { ...invoice, status: 'paid', document: { ...invoice.document!, paid_at: '2026-11-06T09:00:00+01:00' } };
  const shown = await open({ quotes: ok(accepted, declined, withdrawn), invoices: ok(paid) });
  expect(stepsOf(shown)).toEqual(['Nabídka odeslána', 'Nabídka odmítnuta', 'Nabídka odeslána', 'Návštěva', 'Nabídka přijata', 'Faktura 2026000042 vystavena', 'Faktura 2026000042 uhrazena']);
  expect(readableOf(shown.screen).map((node) => node.props.accessibilityLabel)).toEqual(
    expect.arrayContaining(['Nabídka odmítnuta, hotovo 28. 10.', 'Nabídka přijata, hotovo 2. 11.', 'Faktura 2026000042 uhrazena, hotovo 6. 11.']),
  );
});

it('otevře uložené PDF uvedené verze bez přechodu na detail nabídky', async () => {
  const { screen, server, pdfs } = await open({ quotes: ok(version), pdf: { status: 200, text: '%PDF-1.7 nabídka' } });
  await tap(buttonNamed(screen, 'Otevřít PDF, Verze 2'));
  await settle();
  expect(server.requests.filter(({ path }) => path.endsWith('/pdf')).map(({ path }) => path)).toEqual([`/companies/${COMPANY}/quote-revisions/revision-2/pdf`]);
  expect(new TextDecoder().decode(pdfs.shown[0]?.bytes)).toBe('%PDF-1.7 nabídka');
  expect(nativeSystem.navigations).toEqual([]);
});

it('bez renderu ukáže číslo verze a nechá otevřít detail, PDF nenabídne', async () => {
  const { screen } = await open({ quotes: ok({ ...quote, document: { ...quote.document!, revision_no: 3 } }) });
  expect(textsOf(screen)).toContain('Verze 3');
  expect(touchableOf(screen).some((node) => node.props.accessibilityLabel?.startsWith('Otevřít PDF'))).toBe(false);
  await tap(buttonNamed(screen, /^Nabídka: Podlaha/));
  expect(nativeSystem.navigations).toHaveLength(1);
});

it('výpadek stažení oznámí čtečce a PDF lze zkusit znovu', async () => {
  const { screen, server, pdfs } = await open({ quotes: ok(version), pdf: 'network' });
  await tap(buttonNamed(screen, 'Otevřít PDF, Verze 2'));
  await settle();
  expect(nativeSystem.announcements).toContain(documentPdfTexts.offline);
  expect(textsOf(screen)).toContain(documentPdfTexts.offline);
  await tap(buttonNamed(screen, 'Otevřít PDF, Verze 2'));
  await settle();
  expect(server.requests.filter(({ path }) => path.endsWith('/pdf'))).toHaveLength(2);
  expect(pdfs.shown).toEqual([]);
});
