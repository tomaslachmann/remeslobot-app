import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { minimumTouchTarget } from '@/ui/theme';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, readableOf, renderNative, tap, textsOf, touchableOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { balanceOf, costRow } from './balance/balanceFixtures';
import { jobMoneyOf } from './money/jobMoneyFixtures';
import { memoryRow } from '../../../records/memories/memoryFixtures';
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
const JOB_PATH = `/companies/${COMPANY}/drawer/records/jobs/${JOB}`;
const RECORDS_PATH = `/companies/${COMPANY}/drawer/records`;
const BACK = 'Zpět na zakázky';
const ROOM = 'Do místnosti';
const RETRY = 'Zkusit znovu';

const visit = (id: number, starts_at: string, ends_at: string) => ({ address: `visits/${id}`, starts_at, ends_at });

const floor: Job = {
  address: `jobs/${JOB}`,
  title: 'Podlaha 2026',
  status: 'in_progress',
  close_reason: null,
  close_note: null,
  job_site_address: 'Na Ořechovce 14',
  created_at: '2026-10-29T15:05:00+01:00',
  customer: { address: 'people/p-1', name: 'Jana Horáková', short_name: null, initial: null, name_forms: null },
  sentence: null,
  progress: null,
  quoted_at: null,
  muted: false,
  contacts: [],
  visits_count: 2,
  // Server posílá návštěvy od nejnovější.
  visits: [visit(2, '2026-11-08T08:00:00+01:00', '2026-11-09T15:00:00+01:00'), visit(1, '2026-10-29T14:00:00+01:00', '2026-10-29T15:00:00+01:00')],
  room_id: 'r-5',
  work_balance: null,
  money: null,
  handover_protocol: null,
};

type Reply = { status: number; body?: unknown } | 'network';

const memories = (items: RecordRow[]): RecordPage => ({ items, count: items.length, next_cursor: null });

/** Server se zakázkou podle `job`, pamětí `notes` (výchozí: Bára si nic nepamatuje) a náklady `spent` (výchozí: žádné). */
const serving =
  (job: () => Reply | Promise<Reply>, notes: RecordPage = memories([]), spent: Reply = { status: 200, body: memories([]) }) =>
  (request: Recorded): Reply | Promise<Reply> =>
    request.path !== RECORDS_PATH ? job() : request.query.kind === 'costs' ? spent : request.query.kind === 'memories' ? { status: 200, body: notes } : { status: 200, body: memories([]) };

/** Otevře detail zakázky nad falešným serverem, který odpovídá podle `reply`. */
async function open(reply: (request: Recorded) => Reply | Promise<Reply>, origin?: 'search') {
  const { server, services } = fakeServices(reply);
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <JobDetailScreen companyId={COMPANY} jobId={JOB} origin={origin} />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, server };
}

const showing = (job: Job, notes?: RecordPage) => open(serving(() => ({ status: 200, body: job }), notes));
type Shown = Awaited<ReturnType<typeof open>>;
const spoken = ({ screen }: Shown) => readableOf(screen).map((node) => node.props.accessibilityLabel);
const headers = ({ screen }: Shown) =>
  visibleToReaderOf(screen)
    .filter((node) => node.props.accessibilityRole === 'header')
    .flatMap((node) => node.children);

it('čte zakázku ze serveru a ukáže nad názvem odznak stavu s datem založení, pak název, zákazníka s místem a návštěvy jako kroky od nejstarší', async () => {
  const shown = await showing(floor);

  expect(shown.server.requests.map(({ method, path, query }) => ({ method, path, query }))).toEqual([
    { method: 'GET', path: JOB_PATH, query: {} },
    // Paměť k zakázce i k jejímu zákazníkovi jedním výpisem: filtr zakázky bere i zákazníka.
    { method: 'GET', path: RECORDS_PATH, query: { kind: 'memories', 'filters[job_id]': JOB } },
    // Doklady zakázky dvěma existujícími výpisy s filtrem zakázky.
    { method: 'GET', path: RECORDS_PATH, query: { kind: 'quotes', 'filters[job_id]': JOB } },
    { method: 'GET', path: RECORDS_PATH, query: { kind: 'invoices', 'filters[job_id]': JOB } },
    // Dokumenty zakázky (#2286).
    { method: 'GET', path: RECORDS_PATH, query: { kind: 'papers', 'filters[job_id]': JOB } },
    // Bez `work_balance` se náklady nečtou.
  ]);
  expect(headers(shown)).toEqual(['Podlaha 2026', 'Kroky']);
  expect(textsOf(shown.screen)).toEqual(['Zakázky', 'Probíhá', 'od 29. 10.', 'Podlaha 2026', 'Jana Horáková · Na Ořechovce 14', 'Kroky', 'Návštěva', '29. 10.', 'Návštěva', '8. 11. – 9. 11.', ROOM]);
  expect(spoken(shown)).toEqual(['Probíhá, od 29. 10.', 'Návštěva, hotovo 29. 10.', 'Návštěva, hotovo 8. 11. – 9. 11.']);
});

it('zákazník s tvarem jména od modelu má dole „Do místnosti s Horákovou“, který otevře tutéž místnost; bez tvaru zůstane „Do místnosti“', async () => {
  const forms = { genitive: 'Horákové', dative: 'Horákové', accusative: 'Horákovou', instrumental: 'Horákovou' };
  const named = await showing({ ...floor, customer: { ...floor.customer, short_name: 'Horáková', initial: 'H', name_forms: forms } });
  const bare = await showing(floor);

  await tap(buttonNamed(named.screen, 'Do místnosti s Horákovou'));

  expect(buttonNamed(named.screen, ROOM)).toBeUndefined();
  expect(buttonNamed(bare.screen, ROOM)).toBeDefined();
  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/rooms/[room]', params: { company: COMPANY, room: 'r-5', job: JOB } } }]);
});

it('„Do místnosti“ otevře místnost zákazníka zúženou na tuhle zakázku; jen jednou', async () => {
  const { screen } = await showing(floor);

  await tap(buttonNamed(screen, ROOM));
  await tap(buttonNamed(screen, ROOM));

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/rooms/[room]', params: { company: COMPANY, room: 'r-5', job: JOB } } }]);
});

it.each([
  [false, 'Podepsat předávací protokol'],
  [true, 'Předávací protokol'],
])('zakázka s protokolem (podepsaný: %s) má tlačítko „%s“, které protokol otevře; jen jednou', async (signed, label) => {
  const { screen } = await showing({ ...floor, handover_protocol: { id: 'h-1', signed } });

  await tap(buttonNamed(screen, label));
  await tap(buttonNamed(screen, label));

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/drawer/handover-protocols/[protocol]', params: { company: COMPANY, protocol: 'h-1' } } }]);
});

it('zakázka bez protokolu tlačítko na protokol nemá', async () => {
  const { screen } = await showing(floor);

  expect(buttonNamed(screen, 'Podepsat předávací protokol')).toBeUndefined();
  expect(buttonNamed(screen, 'Předávací protokol')).toBeUndefined();
});

const stepButtons = ({ screen }: Shown) => touchableOf(screen).filter((node) => node.props.accessibilityRole === 'button' && String(node.props.accessibilityLabel).startsWith('Návštěva'));

it('ťuknutí na krok otevře rozhovor u té věci stejnou cestou jako „Do místnosti“; druhé ťuknutí druhý neotevře', async () => {
  const shown = await showing(floor);

  await tap(stepButtons(shown)[0]);
  await tap(stepButtons(shown)[1]);
  await tap(buttonNamed(shown.screen, ROOM));

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/rooms/[room]', params: { company: COMPANY, room: 'r-5', job: JOB } } }]);
});

it('čtečka ohlásí každý krok jako tlačítko a jeho cíl sedí na palec', async () => {
  const shown = await showing(floor);

  expect(stepButtons(shown).map((node) => node.props.accessibilityLabel)).toEqual(['Návštěva, hotovo 29. 10.', 'Návštěva, hotovo 8. 11. – 9. 11.']);
  expect(stepButtons(shown).every((node) => (node.props.style as { minHeight?: number }[]).some(({ minHeight = 0 }) => minHeight >= minimumTouchTarget))).toBe(true);
});

it('zakázka bez místnosti má kroky jen čtené, ne tlačítka', async () => {
  const shown = await showing({ ...floor, room_id: null });

  expect(stepButtons(shown)).toEqual([]);
  expect(spoken(shown)).toContain('Návštěva, hotovo 29. 10.');
});

it('zakázka, jejíž zákazník místnost nemá, „Do místnosti“ nenabízí', async () => {
  const { screen } = await showing({ ...floor, room_id: null });

  expect(buttonNamed(screen, ROOM)).toBeUndefined();
});

it('pilulka zpět řekne čtečce, kam vede, a vede do přihrádky Zakázky téže firmy, i když pod detailem není; jen jednou', async () => {
  const { screen } = await showing(floor);

  await tap(buttonNamed(screen, BACK));
  await tap(buttonNamed(screen, BACK));

  expect(nativeSystem.navigations).toEqual([{ method: 'dismissTo', href: { pathname: '/(app)/companies/[company]/drawer/sections/[section]', params: { company: COMPANY, section: 'jobs' } } }]);
});

it('detail otevřený z výsledku hledání nese pilulku „Hledání“, čtečce řekne, že vede zpět na hledání, a vrátí se o krok zpět; jen jednou', async () => {
  const { screen } = await open(serving(() => ({ status: 200, body: floor })), 'search');

  expect(textsOf(screen)).toContain('Hledání');
  expect(buttonNamed(screen, BACK)).toBeUndefined();

  await tap(buttonNamed(screen, 'Zpět na hledání'));
  await tap(buttonNamed(screen, 'Zpět na hledání'));

  expect(nativeSystem.navigations).toEqual([{ method: 'back' }]);
});

it('zakázka bez zákazníkova jména, místa, data a návštěv ukáže jen název a stav', async () => {
  const shown = await showing({ ...floor, status: 'lost', job_site_address: null, created_at: null, customer: { address: 'people/p-1', name: null, short_name: null, initial: null, name_forms: null }, visits_count: 0, visits: [] });

  expect(textsOf(shown.screen)).toEqual(['Zakázky', 'Ztraceno', 'Podlaha 2026', ROOM]);
  expect(spoken(shown)).toEqual(['Ztraceno']);
});

const forms = { genitive: 'Horákové', dative: 'Horákové', accusative: 'Horákovou', instrumental: 'Horákovou' };

it.each([
  ['waiting_on_customer', { short_name: 'Horáková', initial: 'H', name_forms: forms }, 'Čeká na Horákovou'],
  ['waiting_on_customer', {}, 'Čeká na zákazníka'],
  ['proposed', {}, 'Navrženo'],
  ['waiting_on_you', {}, 'Čeká na tebe'],
] as const)('věta stavu %s je v odznaku nad názvem místo slova stavu: „%s“', async (sentence, names, words) => {
  const shown = await showing({ ...floor, status: 'quoted', sentence, customer: { ...floor.customer, ...names } });

  expect(textsOf(shown.screen).slice(0, 4)).toEqual(['Zakázky', words, 'od 29. 10.', 'Podlaha 2026']);
  expect(spoken(shown)[0]).toBe(`${words}, od 29. 10.`);
  expect(textsOf(shown.screen)).not.toContain('Nabídnuto');
});

it('věta stavu, kterou aplikace nezná (novější server), ustoupí slovu stavu', async () => {
  const shown = await showing({ ...floor, status: 'quoted', sentence: 'waiting_on_supplier' as Job['sentence'] });

  expect(spoken(shown)[0]).toBe('Nabídnuto, od 29. 10.');
});

it('den z jiného roku, než je letošní, nese i rok', async () => {
  const shown = await showing({ ...floor, created_at: '2025-10-29T15:05:00+01:00', visits_count: 1, visits: [visit(1, '2025-12-30T08:00:00+01:00', '2026-01-02T15:00:00+01:00')] });

  expect(spoken(shown)).toEqual(['Probíhá, od 29. 10. 2025', 'Návštěva, hotovo 30. 12. 2025 – 2. 1.']);
});

it('stav, který aplikace nezná, zůstane bez slova', async () => {
  const shown = await showing({ ...floor, status: 'on_hold' as Job['status'], visits_count: 0, visits: [] });

  expect(spoken(shown)).toEqual(['od 29. 10.']);
});

it('když server poslal jen část návštěv, řekne, kolik starších zbývá', async () => {
  const { screen } = await showing({ ...floor, visits_count: 7 });

  // Chybějí ty nejstarší, proto je řádek před prvním krokem, ne za posledním.
  expect(textsOf(screen).slice(5, 8)).toEqual(['Kroky', '+ 5 starších', 'Návštěva']);
});

it('dokud zakázka nepřišla, ohlásí načítání a zpět jde hned', async () => {
  const { screen } = await open(serving(() => new Promise<Reply>(() => undefined)));

  expect(byType(screen, 'ActivityIndicator').map((node) => node.props.accessibilityLabel)).toEqual(['Načítám zakázku']);
  expect(textsOf(screen)).toEqual(['Zakázky']);
  expect(buttonNamed(screen, BACK)).toBeDefined();
});

it('neúspěch čtení řekne větou a „Zkusit znovu“ zakázku načte', async () => {
  let fail = true;
  const shown = await open(serving(() => (fail ? 'network' : { status: 200, body: floor })));

  expect(textsOf(shown.screen)).toEqual(['Zakázky', networkFailure.message, RETRY]);
  fail = false;
  await tap(buttonNamed(shown.screen, RETRY));
  await settle();

  expect(headers(shown)).toEqual(['Podlaha 2026', 'Kroky']);
});

const vinyl = memoryRow(3, 'Chce šedý vinyl, i do chodby.', 'said', '2026-10-29T15:00:00+01:00', { author: { you: false, name: 'Pavel', gender: 'male' } });
const keys = memoryRow(2, 'Klíče jsou do pátku u sousedky.', 'from_customer', '2026-11-03T10:00:00+01:00', { valid_until: '2026-11-07T18:00:00+01:00' });
const dog = memoryRow(1, 'Zvonit dvakrát, mají psa.', 'said', '2024-03-12T10:00:00+01:00', { author: { you: true, name: null, gender: null } });

it('pod kroky je, co si Bára pamatuje o zakázce i zákaznici: kdo to řekl a kdy, prošlá paměť s „už neplatí“', async () => {
  const shown = await showing(floor, memories([vinyl, keys, dog]));

  expect(headers(shown)).toEqual(['Podlaha 2026', 'Kroky', 'Co si pamatuju']);
  expect(textsOf(shown.screen).slice(-8)).toEqual([
    'Co si pamatuju',
    'Chce šedý vinyl, i do chodby.',
    'řekl Pavel 29. 10.',
    'Klíče jsou do pátku u sousedky.',
    'od zákazníka 3. 11. · už neplatí',
    'Zvonit dvakrát, mají psa.',
    'řekl jsi 12. 3. 2024',
    ROOM,
  ]);
  // Čtečka přečte větu s původem jako jeden celek.
  expect(spoken(shown).slice(-3)).toEqual([
    'Chce šedý vinyl, i do chodby. řekl Pavel 29. 10.',
    'Klíče jsou do pátku u sousedky. od zákazníka 3. 11. · už neplatí',
    'Zvonit dvakrát, mají psa. řekl jsi 12. 3. 2024',
  ]);
});

it('rod, který aplikace nezná (novější server), nespadne a mluví se jako bez rodu', async () => {
  const unknown = { ...vinyl, memory: { author: { you: false, name: 'Alex', gender: 'other' as never }, valid_until: null } };
  const shown = await showing(floor, memories([unknown]));

  expect(spoken(shown).slice(-1)).toEqual(['Chce šedý vinyl, i do chodby. řekl Alex 29. 10.']);
});

it('u kolegyně a u řemeslnice, jejichž účet má ženský rod, je „řekla“; bez rodu zůstává „řekl“', async () => {
  const fromJana = { ...vinyl, memory: { author: { you: false, name: 'Jana', gender: 'female' as const }, valid_until: null } };
  const mine = { ...dog, memory: { author: { you: true, name: null, gender: 'female' as const }, valid_until: null } };
  const shown = await showing(floor, memories([fromJana, keys, mine]));

  expect(spoken(shown).slice(-3)).toEqual([
    'Chce šedý vinyl, i do chodby. řekla Jana 29. 10.',
    'Klíče jsou do pátku u sousedky. od zákazníka 3. 11. · už neplatí',
    'Zvonit dvakrát, mají psa. řekla jsi 12. 3. 2024',
  ]);
});

it('paměť, která ještě platí, řekne dokdy; kdo to řekl, když se neví, zůstane slovo původu', async () => {
  const shown = await showing(floor, memories([{ ...keys, memory: { author: null, valid_until: '2026-11-14T18:00:00+01:00' } }, { ...vinyl, memory: { author: null, valid_until: null } }]));

  expect(spoken(shown).slice(-2)).toEqual(['Klíče jsou do pátku u sousedky. od zákazníka 3. 11. · platí do 14. 11.', 'Chce šedý vinyl, i do chodby. z hovoru 29. 10.']);
});

it('když si Bára o zakázce ani zákaznici nic nepamatuje, oddíl tam není, ani když se paměť nenačte', async () => {
  const empty = await showing(floor);
  const failed = await open((request) => (request.path !== RECORDS_PATH ? { status: 200, body: floor } : request.query.kind === 'memories' ? 'network' : { status: 200, body: memories([]) }));

  for (const shown of [empty, failed]) {
    expect(headers(shown)).toEqual(['Podlaha 2026', 'Kroky']);
    expect(textsOf(shown.screen)).not.toContain('Co si pamatuju');
    expect(textsOf(shown.screen)).not.toContain(networkFailure.message);
  }
});

const owned = (work_balance: Job['work_balance'], spent: RecordRow[] = []) => open(serving(() => ({ status: 200, body: { ...floor, work_balance } }), memories([]), { status: 200, body: memories(spent) }));
const costs = [costRow(2, 'Lepidlo a lišty', 124_500, 'missing_receipt'), costRow(1, 'Parkování', null, 'needs_clarification', ['total']), costRow(0, 'Vinyl', 2_100_000, 'complete')];
const NBSP = '\u00A0';
const MINUS = '\u2212';

it('bez `work_balance` (kdo náklady nevidí) není dlaždice ani náklady', async () => {
  const shown = await showing(floor);

  expect(headers(shown)).toEqual(['Podlaha 2026', 'Kroky']);
  expect(textsOf(shown.screen)).not.toContain('Zbývá na práci');
});

it('ukáže vyfakturováno, náklady a zbývá částkami ze serveru bez přepočtu; čtečka přečte výsledek jednou větou', async () => {
  const shown = await owned(balanceOf(), costs);

  expect(shown.server.requests.map(({ query }) => query.kind)).toEqual([undefined, 'memories', 'quotes', 'invoices', 'costs', 'papers']);
  expect(shown.server.requests.find(({ query }) => query.kind === 'costs')?.query).toEqual({ kind: 'costs', 'filters[job_id]': JOB });
  expect(headers(shown)).toEqual(['Podlaha 2026', 'Zbývá na práci', 'Náklady zakázky', 'Kroky']);
  expect(textsOf(shown.screen)).toEqual(
    expect.arrayContaining([`61${NBSP}550${NBSP}Kč`, 'Vyfakturováno', `85${NBSP}000${NBSP}Kč`, 'Náklady', `23${NBSP}450${NBSP}Kč`, 'Částky jsou s DPH. Přehled je pro řemeslníka, ne pro daně; daně řeší účetní.']),
  );
  expect(spoken(shown)).toContain(`Zbývá na práci, 61${NBSP}550${NBSP}Kč`);
  expect(spoken(shown)).toContain(`Vyfakturováno, 85${NBSP}000${NBSP}Kč`);
});

it('u nákladů řekne slovy, který je bez dokladu a který k upřesnění; hotový slovo nemá', async () => {
  const shown = await owned(balanceOf(), costs);

  expect(spoken(shown)).toEqual(expect.arrayContaining([`Lepidlo a lišty, Bez dokladu, 1${NBSP}245${NBSP}Kč`, 'Parkování, K upřesnění, částka k upřesnění', `Vinyl, 21${NBSP}000${NBSP}Kč`]));
});

it('neúplný výsledek řekne slovy, co chybí, a cizí měnu dá zvlášť mimo rozdíl', async () => {
  const shown = await owned(
    balanceOf({
      basis: 'without_vat',
      complete: false,
      gaps: [
        { kind: 'unclear_costs', count: 2 },
        { kind: 'costs_without_vat_base', count: 1 },
      ],
      other_currencies: [{ currency: 'EUR', costs_hellers: 12_000, count: 1 }],
    }),
    costs,
  );

  expect(textsOf(shown.screen)).toEqual(
    expect.arrayContaining([
      'Výsledek je neúplný: 2 náklady nemají jistou částku a do výpočtu nevešly; 1 účtenka nemá zapsané DPH a vešla se celou částkou.',
      'Náklady v EUR',
      'Nejsou v rozdílu výše',
      `120${NBSP}EUR`,
      'Částky jsou bez DPH. Přehled je pro řemeslníka, ne pro daně; daně řeší účetní.',
    ]),
  );
});

it('druh neúplnosti, který aplikace nezná, i neúplnost bez rozpisu jsou vidět slovy', async () => {
  const unknown = await owned(balanceOf({ complete: false, gaps: [{ kind: 'novinka', count: 3 }] }), costs);
  const bare = await owned(balanceOf({ complete: false }), costs);

  expect(textsOf(unknown.screen)).toContain('Výsledek je neúplný: 3× v podkladech něco chybí.');
  expect(textsOf(bare.screen)).toContain('Výsledek je neúplný.');
});

it('nic nevyfakturováno a záporný zůstatek řeknou proč slovy, záporná částka má minus', async () => {
  const none = await owned(balanceOf({ nothing_invoiced: true, invoiced_hellers: 0, remaining_hellers: -2_345_000 }), costs);
  const over = await owned(balanceOf({ invoiced_hellers: 2_000_000, remaining_hellers: -345_000 }), costs);

  expect(spoken(none)).toContain(`Zbývá na práci, ${MINUS}23${NBSP}450${NBSP}Kč, Zatím nic nevyfakturováno, proto je vidět jen mínus nákladů.`);
  expect(spoken(over)).toContain(`Zbývá na práci, ${MINUS}3${NBSP}450${NBSP}Kč, Náklady jsou vyšší než vyfakturované.`);
});

it('zakázka bez nákladů má dlaždici s větou „Zatím žádné náklady“ a bez seznamu nákladů', async () => {
  const shown = await owned(balanceOf({ costs_hellers: 0, remaining_hellers: 8_500_000 }));

  expect(headers(shown)).toEqual(['Podlaha 2026', 'Zbývá na práci', 'Kroky']);
  expect(textsOf(shown.screen)).toContain('Zatím žádné náklady.');
});

it('výpadek čtení nákladů řekne obecný stav čtení a dlaždice zůstane', async () => {
  const shown = await open(serving(() => ({ status: 200, body: { ...floor, work_balance: balanceOf() } }), memories([]), 'network'));

  expect(textsOf(shown.screen)).toEqual(expect.arrayContaining(['Zbývá na práci', networkFailure.message]));
  expect(buttonNamed(shown.screen, RETRY)).toBeDefined();
});

it('částky řádků jsou ty, které vstupují do výpočtu: u plátce základ bez DPH, takže součet řádků je „Náklady“ dlaždice', async () => {
  // Hornbach 2 420 Kč s DPH je pro plátce 2 000 Kč; server dal řádku základ, aplikace nic neodečítá.
  const payer = [costRow(2, 'Hornbach', 242_000, 'complete', [], 200_000), costRow(1, 'Lepidlo', 100_000, 'missing_receipt')];
  const shown = await owned(balanceOf({ basis: 'without_vat', costs_hellers: 300_000, invoiced_hellers: 1_000_000, remaining_hellers: 700_000 }), payer);
  const texts = textsOf(shown.screen);

  expect(texts).toEqual(expect.arrayContaining([`2${NBSP}000${NBSP}Kč`, `1${NBSP}000${NBSP}Kč`, `3${NBSP}000${NBSP}Kč`, 'Částky jsou bez DPH. Přehled je pro řemeslníka, ne pro daně; daně řeší účetní.']));
  expect(texts).not.toContain(`2${NBSP}420${NBSP}Kč`);
});

it('náklad v jiné měně ukáže svou částku a řekne slovy, že není v rozdílu; částka bez měny je v korunách', async () => {
  const shown = await owned(balanceOf(), [costRow(2, 'Zásilka z Německa', 12_000, 'complete', [], null), { ...costRow(1, 'Parkování', 5_000, 'complete'), cost: { ...costRow(1, '', 5_000, 'complete').cost!, currency: null } }]);

  expect(spoken(shown)).toEqual(expect.arrayContaining([`Zásilka z Německa, není v rozdílu, 120${NBSP}Kč`, `Parkování, 50${NBSP}Kč`]));
});

it('zakázka bez faktury a bez nákladů neříká nic o mínusu nákladů', async () => {
  const shown = await owned(balanceOf({ nothing_invoiced: true, invoiced_hellers: 0, costs_hellers: 0, remaining_hellers: 0 }));

  expect(spoken(shown)).toContain(`Zbývá na práci, 0${NBSP}Kč, Zatím žádné náklady.`);
  expect(textsOf(shown.screen).join(' ')).not.toContain('mínus');
});

it('vlastník vidí hned pod hlavičkou „Nabídka“ a „Zaplaceno“ ze serveru; kdo peníze nevidí (`money` chybí), dlaždice nemá', async () => {
  const owner = await showing({ ...floor, money: jobMoneyOf({ paid_hellers: 270_050 }) });
  const member = await showing(floor);

  expect(textsOf(owner.screen).slice(4, 11)).toEqual(['Jana Horáková · Na Ořechovce 14', 'Nabídka', `12${NBSP}546${NBSP}Kč`, 'Odeslána', 'Zaplaceno', `2${NBSP}700,50${NBSP}Kč`, 'Kroky']);
  expect(spoken(owner).slice(0, 3)).toEqual(['Probíhá, od 29. 10.', `Nabídka, 12${NBSP}546${NBSP}Kč, Odeslána`, `Zaplaceno, 2${NBSP}700,50${NBSP}Kč`]);
  expect(textsOf(member.screen)).not.toContain('Zaplaceno');
  expect(textsOf(member.screen)).not.toContain('Nabídka');
});
