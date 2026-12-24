import { QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, readableOf, renderNative, tap, textsOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { memoryRow as memory } from '../../../records/memories/memoryFixtures';
import type { RecordPage, RecordRow } from '../../../records/recordSource';
import { DrawerSectionScreen } from '../../../section/DrawerSectionScreen';
import type { Job } from '../../jobs/detail/useJob';
import { PersonDetailScreen } from './PersonDetailScreen';
import type { Person } from './usePerson';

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
});

const PERSON = '0192f0c1-7a3e-7000-8000-00000000000b';
const FLOOR = '0192f0c1-7a3e-7000-8000-0000000000f1';
const BATH = '0192f0c1-7a3e-7000-8000-0000000000f2';
const PERSON_PATH = `/companies/${COMPANY}/drawer/records/people/${PERSON}`;
const RECORDS_PATH = `/companies/${COMPANY}/drawer/records`;
const ROOM = 'Do místnosti';
const BACK = 'Zpět na lidi';

const horakova: Person = {
  address: `people/${PERSON}`,
  name: 'Jana Horáková',
  short_name: 'Horáková',
  initial: 'H',
  name_forms: { genitive: 'Horákové', dative: 'Horákové', accusative: 'Horákovou', instrumental: 'Horákovou' },
  identifier: '+420 777 123 456',
  kind: 'individual',
  roles: ['customer'],
  identifiers: [{ type: 'phone', value: '+420 777 123 456' }],
  unverified_contacts: [],
  contact_refused: false,
  billing: null,
  created_at: '2024-03-12T10:00:00+01:00',
  jobs_count: 2,
  jobs: [
    { address: `jobs/${FLOOR}`, title: 'Podlaha 2026', status: 'quoted', state: 'open', job_site_address: 'Na Ořechovce 14', money: null },
    { address: `jobs/${BATH}`, title: 'Koupelna 2024', status: 'completed', state: 'closed', job_site_address: 'Na Ořechovce 14', money: null },
  ],
  room_id: 'r-5',
};

const floor: Job = {
  address: `jobs/${FLOOR}`,
  title: 'Podlaha 2026',
  status: 'quoted',
  close_reason: null,
  close_note: null,
  job_site_address: 'Na Ořechovce 14',
  created_at: '2026-10-29T15:05:00+01:00',
  customer: { address: `people/${PERSON}`, name: 'Jana Horáková', short_name: null, initial: null, name_forms: null },
  sentence: 'waiting_on_customer',
  progress: null,
  quoted_at: '2026-10-29T15:05:00+01:00',
  muted: false,
  contacts: [],
  visits_count: 1,
  visits: [{ address: 'visits/1', starts_at: '2026-10-29T14:00:00+01:00', ends_at: '2026-10-29T15:00:00+01:00' }],
  room_id: 'r-5',
  work_balance: null,
  money: null,
  handover_protocol: null,
};

const memories = (items: RecordRow[]): RecordPage => ({ items, count: items.length, next_cursor: null });
const dog = memory(2, 'Zvonit dvakrát, mají psa.', 'said', '2024-03-12T10:00:00+01:00');
const vinyl = memory(1, 'Chce šedý vinyl, i do chodby.', 'from_customer', '2026-10-29T15:00:00+01:00');

type Reply = { status: number; body?: unknown } | 'network';

/** Server s člověkem `person`, kroky zakázky `floor` a pamětí `notes`. */
const serving =
  (person: Person | 'network', notes: RecordPage = memories([dog, vinyl])) =>
  (request: Recorded): Reply => {
    if (request.path === PERSON_PATH) return person === 'network' ? person : { status: 200, body: person };
    if (request.path === RECORDS_PATH) return { status: 200, body: request.query.kind === 'papers' ? memories([]) : notes };

    return { status: 200, body: floor };
  };

/** Otevře detail člověka nad falešným serverem. */
async function open(reply: (request: Recorded) => Reply, origin?: 'search') {
  const { server, services } = fakeServices(reply);
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <PersonDetailScreen companyId={COMPANY} personId={PERSON} origin={origin} />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, server };
}

type Shown = Awaited<ReturnType<typeof open>>;
const spoken = ({ screen }: Shown) => readableOf(screen).map((node) => node.props.accessibilityLabel);
const headers = ({ screen }: Shown) =>
  visibleToReaderOf(screen)
    .filter((node) => node.props.accessibilityRole === 'header')
    .flatMap((node) => node.children);

it('ukáže jméno s místem a odkdy se znají, kapitoly zakázek s kroky a co si o člověku Bára pamatuje', async () => {
  const shown = await open(serving(horakova));

  expect(headers(shown)).toEqual(['Jana Horáková', 'Kontakty', 'Kapitoly', 'Podlaha 2026', 'Co si pamatuju']);
  expect(textsOf(shown.screen)).toEqual([
    'Lidé',
    'H',
    'Jana Horáková',
    'Zákazník · Na Ořechovce 14 · od 2024',
    ROOM,
    'Kontakty',
    '+420 777 123 456',
    'Telefon',
    'SMS',
    'Kapitoly',
    'Podlaha 2026',
    'Rozdělaná',
    'Návštěva',
    '29. 10.',
    'Koupelna 2024',
    'Na Ořechovce 14',
    'Dokončeno',
    'Co si pamatuju',
    'Zvonit dvakrát, mají psa.',
    'z hovoru 12. 3. 2024',
    'Chce šedý vinyl, i do chodby.',
    'od zákazníka 29. 10.',
  ]);
  expect(spoken(shown)).toEqual([
    'Jana Horáková',
    '+420 777 123 456, Telefon',
    'Návštěva, hotovo 29. 10.',
    'Koupelna 2024, Na Ořechovce 14, Dokončeno',
    'Zvonit dvakrát, mají psa. z hovoru 12. 3. 2024',
    'Chce šedý vinyl, i do chodby. od zákazníka 29. 10.',
  ]);
});

it('paměť čte druh paměti filtrem toho člověka, kroky rozdělané zakázky detail zakázky', async () => {
  const shown = await open(serving(horakova));

  expect(shown.server.requests.map(({ path, query }) => ({ path, query }))).toEqual(
    expect.arrayContaining([
      { path: PERSON_PATH, query: {} },
      { path: RECORDS_PATH, query: { kind: 'memories', 'filters[person_id]': PERSON } },
      { path: `/companies/${COMPANY}/drawer/records/jobs/${FLOOR}`, query: {} },
    ]),
  );
  expect(shown.server.requests.map(({ path }) => path)).not.toContain(`/companies/${COMPANY}/drawer/records/jobs/${BATH}`);
});

it('„Do místnosti“ otevře místnost člověka a krok kapitoly tutéž místnost zúženou na zakázku; odejít jde jen jednou', async () => {
  const shown = await open(serving(horakova));

  await tap(buttonNamed(shown.screen, ROOM));
  await tap(buttonNamed(shown.screen, 'Návštěva, hotovo 29. 10.'));

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/rooms/[room]', params: { company: COMPANY, room: 'r-5' } } }]);

  const fresh = await open(serving(horakova));
  await tap(buttonNamed(fresh.screen, 'Návštěva, hotovo 29. 10.'));

  expect(nativeSystem.navigations.at(-1)).toEqual({ method: 'navigate', href: { pathname: '/(app)/companies/[company]/rooms/[room]', params: { company: COMPANY, room: 'r-5', job: FLOOR } } });
});

it('člověk, který ještě nenapsal, „Do místnosti“ nemá a kroky jsou jen čtené', async () => {
  const shown = await open(serving({ ...horakova, room_id: null }));

  expect(buttonNamed(shown.screen, ROOM)).toBeUndefined();
  expect(buttonNamed(shown.screen, 'Návštěva, hotovo 29. 10.')).toBeUndefined();
  expect(spoken(shown)).toContain('Návštěva, hotovo 29. 10.');
});

it('člověk bez jména se ukáže identifikátorem; bez zakázek kapitoly nemá a bez paměti to Bára řekne', async () => {
  const nameless: Person = { ...horakova, name: null, short_name: null, initial: null, name_forms: null, jobs_count: 0, jobs: [], created_at: '2026-11-01T10:00:00+01:00' };
  const shown = await open(serving(nameless, memories([])));

  expect(headers(shown)).toEqual(['+420 777 123 456', 'Kontakty', 'Co si pamatuju']);
  expect(textsOf(shown.screen)).toContain('Zákazník · od 2026');
  expect(spoken(shown)).toContain('Zatím si nic nepamatuju. Řekni mi, co mám o tomhle člověku vědět, třeba že mají psa, a zapamatuju si to.');
});

it('když se kroky rozdělané zakázky nenačtou, řekne to věta pod kartou a „Zkusit znovu“ je načte', async () => {
  let job: Reply = 'network';
  const shown = await open((request) => (request.path.endsWith(FLOOR) ? job : serving(horakova)(request)));

  expect(headers(shown)).toContain('Podlaha 2026');
  expect(textsOf(shown.screen)).toContain(networkFailure.message);
  expect(spoken(shown)).not.toContain('Návštěva, hotovo 29. 10.');

  job = { status: 200, body: floor };
  await tap(buttonNamed(shown.screen, 'Zkusit znovu'));
  await settle();

  expect(textsOf(shown.screen)).not.toContain(networkFailure.message);
  expect(spoken(shown)).toContain('Návštěva, hotovo 29. 10.');
});

it('člověk, o kterém se neví místo ani odkdy, nemá v hlavičce prázdnou řádku', async () => {
  const shown = await open(serving({ ...horakova, created_at: null, jobs_count: 0, jobs: [] }));

  expect(textsOf(shown.screen).slice(0, 5)).toEqual(['Lidé', 'H', 'Jana Horáková', 'Zákazník', ROOM]);
  expect(byType(shown.screen, 'Text').filter((node) => node.children.length === 0)).toEqual([]);
});

it('víc rolí jde v hlavičce čárkou jako jedna část, role, kterou aplikace nezná, tam není', async () => {
  const shown = await open(serving({ ...horakova, roles: ['customer', 'shop', 'unknown_role'] as unknown as Person['roles'] }));

  expect(textsOf(shown.screen)).toContain('Zákazník, Obchod · Na Ořechovce 14 · od 2024');
});

it('starší zakázky, které server neposlal, řekne řádek pod kapitolami', async () => {
  const shown = await open(serving({ ...horakova, jobs_count: 7 }));

  expect(textsOf(shown.screen)).toContain('+ 5 starších');
});

it('pilulka „Lidé“ vede do přihrádky Lidé; z výsledku hledání vede zpátky na hledání', async () => {
  const shown = await open(serving(horakova));

  await tap(buttonNamed(shown.screen, BACK));

  expect(nativeSystem.navigations).toEqual([{ method: 'dismissTo', href: { pathname: '/(app)/companies/[company]/drawer/sections/[section]', params: { company: COMPANY, section: 'people' } } }]);

  const searched = await open(serving(horakova), 'search');
  await tap(buttonNamed(searched.screen, 'Zpět na hledání'));

  expect(nativeSystem.navigations.at(-1)).toEqual({ method: 'back' });
});

it('když se člověk nenačte, detail to řekne a „Zkusit znovu“ ho načte', async () => {
  let person: Person | 'network' = 'network';
  const shown = await open((request) => serving(person)(request));

  expect(textsOf(shown.screen)).toContain(networkFailure.message);

  person = horakova;
  await tap(buttonNamed(shown.screen, 'Zkusit znovu'));
  await settle();

  expect(headers(shown)).toContain('Jana Horáková');
});

it('ťuknutí na člověka v přihrádce Lidé otevře jeho detail; jen jednou', async () => {
  const row: RecordRow = { address: `people/${PERSON}`, kind: 'people', title: 'Jana Horáková', subtitle: null, date: null, status: null, initial: 'H', origin: null, job: null };
  const { services } = fakeServices(() => ({ status: 200, body: { items: [row], count: 1, next_cursor: null } }));
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <DrawerSectionScreen companyId={COMPANY} name="people" />
    </QueryClientProvider>,
  );
  await settle();

  await tap(buttonNamed(screen, 'Jana Horáková'));
  await tap(buttonNamed(screen, 'Jana Horáková'));

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/drawer/people/[person]', params: { company: COMPANY, person: PERSON } } }]);
});

it('u paměti, kterou Báře někdo z firmy řekl, je jméno kolegy, u vlastní „řekl jsi“; prošlá paměť říká, že už neplatí', async () => {
  const fromPavel = { ...dog, memory: { author: { you: false, name: 'Pavel', gender: null }, valid_until: null } };
  const mine = memory(3, 'Tyká si s tebou.', 'said', '2026-11-03T10:00:00+01:00', { author: { you: true, name: null, gender: null }, valid_until: '2026-11-07T18:00:00+01:00' });
  const shown = await open(serving(horakova, memories([mine, fromPavel])));

  expect(spoken(shown).slice(-2)).toEqual(['Tyká si s tebou. řekl jsi 3. 11. · už neplatí', 'Zvonit dvakrát, mají psa. řekl Pavel 12. 3. 2024']);
});

it('kapitoly nesou nabídku a zaplaceno ze serveru: u rozdělané pod názvem, u hotové za místem', async () => {
  const money = (payable_hellers: number, state: string, paid_hellers: number): Person['jobs'][number]['money'] => ({ currency: 'CZK', quote: { address: 'quotes/1', payable_hellers, state }, paid_hellers });
  const [open_, done] = horakova.jobs;
  const shown = await open(serving({ ...horakova, jobs: [{ ...open_!, money: money(1_254_600, 'sent', 0) }, { ...done!, money: money(2_230_000, 'accepted', 2_230_000) }] }));

  expect(textsOf(shown.screen)).toContain('nabídka 12\u00a0546\u00a0Kč, odeslána');
  expect(spoken(shown)).toContain('Koupelna 2024, Na Ořechovce 14 · nabídka 22\u00a0300\u00a0Kč, přijata · zaplaceno 22\u00a0300\u00a0Kč, Dokončeno');
});

it('zakázka bez nabídky a bez plateb peníze v kapitole nemá', async () => {
  const jobs = horakova.jobs.map((job) => ({ ...job, money: { currency: 'CZK', quote: null, paid_hellers: 0 } }));
  const shown = await open(serving({ ...horakova, jobs }));

  expect(textsOf(shown.screen).join(' ')).not.toMatch(/nabídka|zaplaceno/);
  expect(spoken(shown)).toContain('Koupelna 2024, Na Ořechovce 14, Dokončeno');
});
