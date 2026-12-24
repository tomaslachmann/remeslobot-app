import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { act, type ReactElement } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { documentPdfTexts, paperWordTexts } from '@/documents/pdf/documentPdfTexts';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, readableOf, renderNative, tap, textsOf, touchableOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { JobDetailScreen } from '../../sections/jobs/detail/JobDetailScreen';
import type { Job } from '../../sections/jobs/detail/useJob';
import { PersonDetailScreen } from '../../sections/people/detail/PersonDetailScreen';
import type { Person } from '../../sections/people/detail/usePerson';
import type { RecordPage, RecordRow } from '../recordSource';
import { paperRow } from './paperFixtures';
import { papersTexts } from './papersTexts';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => {
  resetNativeSystem();
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date(2026, 11, 24, 12, 0));
});
afterEach(async () => {
  await unmountAll();
  vi.useRealTimers();
  onlineManager.setOnline(true);
});

const ID = '0192f0c1-7a3e-7000-8000-00000000000a';
const RECORDS_PATH = `/companies/${COMPANY}/drawer/records`;
const OPEN_WARRANTY = `${documentPdfTexts.open}, Záruční list`;

const job: Job = {
  address: `jobs/${ID}`, title: 'Koupelna', status: 'in_progress', close_reason: null, close_note: null, job_site_address: null, created_at: null,
  customer: { address: 'people/p-1', name: 'Jana Horáková', short_name: null, initial: null, name_forms: null },
  sentence: null, progress: null, quoted_at: null, muted: false, contacts: [], visits_count: 0, visits: [], room_id: null,
  work_balance: null, money: null, handover_protocol: null,
};
const person: Person = {
  address: `people/${ID}`, name: 'Jana Horáková', short_name: null, initial: null, name_forms: null, identifier: null, kind: 'individual',
  roles: ['customer'], identifiers: [], unverified_contacts: [], contact_refused: false, billing: null, created_at: null,
  jobs_count: 0, jobs: [], room_id: null,
};

const warranty = paperRow('w-1', 'Záruční list', '2026-12-20T10:00:00+01:00');
const letter = paperRow('l-1', 'Dopis o termínu', '2025-11-03T10:00:00+01:00', 'signed');
const page = (items: RecordRow[], next_cursor: string | null = null): RecordPage => ({ items, count: items.length, next_cursor });

type Reply = { status: number; body?: unknown; text?: string } | 'network';

async function open(screenOf: 'job' | 'person', papers: (request: Recorded) => Reply | Promise<Reply>, pdf: Reply = { status: 200, text: '%PDF' }, word: (request: Recorded) => Reply = () => ({ status: 404, body: {} })) {
  const reply = (request: Recorded): Reply | Promise<Reply> => {
    if (request.path.endsWith('/pdf')) return pdf;
    if (request.path.includes('/files/')) return word(request);
    if (request.path === RECORDS_PATH) return request.query.kind === 'papers' ? papers(request) : { status: 200, body: page([]) };

    return { status: 200, body: screenOf === 'job' ? job : person };
  };
  const { server, services, pdfs } = fakeServices(reply);
  provideServices(services);
  const element: ReactElement = screenOf === 'job' ? <JobDetailScreen companyId={COMPANY} jobId={ID} /> : <PersonDetailScreen companyId={COMPANY} personId={ID} />;
  const screen = await renderNative(<QueryClientProvider client={createQueryClient()}>{element}</QueryClientProvider>);
  await settle();

  return { screen, server, pdfs };
}

const listed = (items: RecordRow[]) => () => ({ status: 200, body: page(items) });
type Shown = Awaited<ReturnType<typeof open>>;
const headers = ({ screen }: Shown) => visibleToReaderOf(screen).filter((node) => node.props.accessibilityRole === 'header').flatMap((node) => node.children);
const spoken = ({ screen }: Shown) => readableOf(screen).map((node) => node.props.accessibilityLabel);
const paperQueries = ({ server }: Shown) => server.requests.filter(({ query }) => query.kind === 'papers').map(({ query }) => query);

it.each([
  ['job', 'filters[job_id]'],
  ['person', 'filters[person_id]'],
] as const)('detail (%s) čte dokumenty svým filtrem a čtečce řekne název, den a stav; loňské i s rokem', async (screenOf, filter) => {
  const shown = await open(screenOf, listed([warranty, letter]));

  expect(paperQueries(shown)).toEqual([{ kind: 'papers', [filter]: ID }]);
  expect(headers(shown)).toContain(papersTexts.title);
  expect(spoken(shown)).toEqual(expect.arrayContaining(['Záruční list, 20. 12., Rozepsaný', 'Dopis o termínu, 3. 11. 2025, Podepsaný']));
  expect(touchableOf(shown.screen).map((node) => node.props.accessibilityLabel)).toEqual(expect.arrayContaining([OPEN_WARRANTY, `${documentPdfTexts.open}, Dopis o termínu`]));
});

it.each(['job', 'person'] as const)('detail (%s) bez dokumentů oddíl nemá', async (screenOf) => {
  const shown = await open(screenOf, listed([]));

  expect(headers(shown)).not.toContain(papersTexts.title);
  expect(textsOf(shown.screen)).not.toContain(documentPdfTexts.open);
});

it('„Otevřít PDF“ stáhne PDF toho dokumentu a ukáže ho; nápovědu čtečka slyší', async () => {
  const shown = await open('person', listed([warranty]));
  const button = buttonNamed(shown.screen, OPEN_WARRANTY);

  expect(button?.props.accessibilityHint).toBe(documentPdfTexts.openHint);
  await tap(button);
  await settle();

  expect(shown.server.requests.filter(({ path }) => path.endsWith('/pdf')).map(({ path }) => path)).toEqual([`/companies/${COMPANY}/papers/w-1/pdf`]);
  expect(shown.pdfs.shown).toHaveLength(1);
});

it.each(['job', 'person'] as const)('detail (%s): „Stáhnout jako Word“ si u druhého řádku vyžádá Word toho dokumentu, počká na něj a otevře ho', async (screenOf) => {
  let ready = false;
  const shown = await open(screenOf, listed([warranty, letter]), undefined, ({ method }) => {
    if (method === 'PUT') return { status: 204 };

    return ready ? { status: 200, text: 'PK word' } : { status: 404, body: {} };
  });
  const wordCalls = () => shown.server.requests.filter(({ path }) => path.includes('/files/')).map(({ method, path }) => [method, path]);
  const path = `/companies/${COMPANY}/papers/l-1/files/docx`;

  expect(touchableOf(shown.screen).map((node) => node.props.accessibilityLabel)).toContain(`${paperWordTexts.open}, Záruční list`);
  vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] });
  await tap(buttonNamed(shown.screen, `${paperWordTexts.open}, Dopis o termínu`));
  await act(async () => void (await vi.advanceTimersByTimeAsync(0)));

  expect(wordCalls()).toEqual([['GET', path], ['PUT', path]]);
  expect(shown.pdfs.shown).toHaveLength(0);

  ready = true;
  await act(async () => void (await vi.advanceTimersByTimeAsync(2000)));

  expect(wordCalls()).toHaveLength(3);
  expect(shown.pdfs.shown).toHaveLength(1);
});

it('PDF, které ještě není, řekne obyčejnou větu a nic neotevře', async () => {
  const shown = await open('job', listed([warranty]), { status: 404, body: {} });

  await tap(buttonNamed(shown.screen, OPEN_WARRANTY));
  await settle();

  expect(textsOf(shown.screen)).toContain(documentPdfTexts.preparing);
  expect(shown.pdfs.shown).toHaveLength(0);
});

it('stav, který aplikace nezná, řádek nemá', async () => {
  const shown = await open('job', listed([paperRow('x-1', 'Smlouva', '2026-12-01T10:00:00+01:00', 'archived')]));

  expect(spoken(shown)).toContain('Smlouva, 1. 12.');
});

it('nenačtený seznam řekne chybu se „Zkusit znovu“, které ho načte', async () => {
  let online = false;
  const shown = await open('job', () => (online ? { status: 200, body: page([warranty]) } : 'network'));

  expect(headers(shown)).toContain(papersTexts.title);
  online = true;
  await tap(buttonNamed(shown.screen, 'Zkusit znovu'));
  await settle();

  expect(spoken(shown)).toContain('Záruční list, 20. 12., Rozepsaný');
});

const spinners = ({ screen }: Shown) => visibleToReaderOf(screen).filter((node) => node.type === 'ActivityIndicator').map((node) => node.props.accessibilityLabel);

it.each(['job', 'person'] as const)('detail (%s): během „Zkusit znovu“ oddíl nezmizí a čtečka slyší, že se načítá', async (screenOf) => {
  let failed = false;
  let answer: (reply: Reply) => void = () => undefined;
  const shown = await open(screenOf, () => {
    if (!failed) return (failed = true), 'network';

    return new Promise<Reply>((resolve) => (answer = resolve));
  });

  await tap(buttonNamed(shown.screen, 'Zkusit znovu'));
  await settle();

  expect(headers(shown)).toContain(papersTexts.title);
  expect(spinners(shown)).toEqual([papersTexts.loading]);

  answer({ status: 200, body: page([warranty]) });
  await settle();

  expect(spinners(shown)).toEqual([]);
  expect(spoken(shown)).toContain('Záruční list, 20. 12., Rozepsaný');
});

it('spadlá další stránka nechá načtené řádky, řekne to a „Zkusit znovu“ ji načte', async () => {
  let down = true;
  const shown = await open('person', (request) => {
    if (request.query.cursor === undefined) return { status: 200, body: page([warranty], 'next') };

    return down ? 'network' : { status: 200, body: page([letter]) };
  });

  await tap(buttonNamed(shown.screen, 'Ukázat další'));
  await settle();

  expect(textsOf(shown.screen)).toContain(papersTexts.moreFailed);
  expect(spoken(shown)).toContain('Záruční list, 20. 12., Rozepsaný');

  down = false;
  await tap(buttonNamed(shown.screen, 'Zkusit znovu'));
  await settle();

  expect(textsOf(shown.screen)).not.toContain(papersTexts.moreFailed);
  expect(spoken(shown)).toEqual(expect.arrayContaining(['Záruční list, 20. 12., Rozepsaný', 'Dopis o termínu, 3. 11. 2025, Podepsaný']));
});

it('další stránku načte tlačítko pod seznamem', async () => {
  const shown = await open('person', (request) => ({ status: 200, body: request.query.cursor === undefined ? page([warranty], 'next') : page([letter]) }));

  await tap(buttonNamed(shown.screen, 'Ukázat další'));
  await settle();

  expect(spoken(shown)).toContain('Dopis o termínu, 3. 11. 2025, Podepsaný');
});
