import type { components } from '@remeslobot/contracts';
import { act } from 'react';
import { QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { IDEMPOTENCY_HEADER } from '@/api/idempotency/idempotencyMiddleware';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import { me, type Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, byType, readableOf, renderNative, tap, textsOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { DrawerSectionScreen } from '../../section/DrawerSectionScreen';
import { WholeDrawerScreen } from '../../whole/WholeDrawerScreen';
import type { DrawerStep } from './useSteps';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const STEPS_PATH = `/companies/${COMPANY}/drawer/steps`;
const UNDO_PATH = `/companies/${COMPANY}/rooms/room-1/messages/m-1/undo`;
const STEP_UNDO_PATH = `/companies/${COMPANY}/drawer/steps/s-1/undo`;
const isUndo = (path: string) => path === UNDO_PATH || path === STEP_UNDO_PATH;
/** „Vrátit“ čtečka čte i s krokem, kterého se týká („Vrátit: Zápis nákladu · …“). */
const UNDO = /^Vrátit/;
const LATER = '2099-01-01T00:00:00.000000Z';
const PAST = '2000-01-01T00:00:00.000000Z';

type Message = NonNullable<DrawerStep['message']>;
type Customer = NonNullable<DrawerStep['customer']>;

const forms = { genitive: 'Horákové', dative: 'Horákové', accusative: 'Horákovou', instrumental: 'Horákovou' };
const horakova: Customer = { id: 'p-1', name: 'Jana Horáková', short_name: 'Horáková', initial: 'H', name_forms: forms, identifier: null, unverified_contacts: [] };
const message = (overrides: Partial<Message> = {}): Message => ({ id: 'm-1', room_id: 'room-1', channel: 'email', template: null, status: 'queued', status_reason: null, undo_until: null, ...overrides });
const step = (overrides: Partial<DrawerStep> = {}): DrawerStep => ({ id: 's-1', kind: 'did', at: '2026-11-09T15:07:00+01:00', command: null, command_outcome: null, proposal: null, room_id: null, message: null, undoable: false, ...overrides });
type DayCount = { date: string; count: number };
/** Dny kroků na stránce a kolik kroků z nich na stránce je; deník, který má celé dny na jedné stránce. */
const daysOf = (items: DrawerStep[]): DayCount[] =>
  [...new Set(items.map(({ at }) => at.slice(0, 10)))].map((date) => ({ date, count: items.filter(({ at }) => at.slice(0, 10) === date).length }));
const page = (items: DrawerStep[], next_cursor: string | null = null, days: DayCount[] = daysOf(items)) => ({ items, count: items.length, next_cursor, days });

/** Odpověď ze serveru se schválenou odpovědí Horákové, která čeká na odeslání a jde ji vrátit. */
const queuedReply = (overrides: Partial<Message> = {}) =>
  step({ command: 'customer_reply', proposal: { id: 'n-1', type: 'approval', outcome: 'approved' }, room_id: 'room-1', customer: horakova, message: message({ undo_until: LATER, ...overrides }) });

type Reply = { status: number; body?: unknown } | 'network';

type Gender = components['schemas']['AccountGender'];

/**
 * Přihrádka Co udělala Bára nad falešným serverem; deník odpovídá podle `steps`, zpět vrácení podle
 * `undo`. S `reader` je přihlášený uživatel, jehož účet má ten rod (`/me`; `null` účet bez rodu), jinak se ještě neví.
 */
async function openLog(steps: (request: Recorded) => Reply, undo: (request: Recorded) => Reply = () => ({ status: 200, body: {} }), reader?: Gender | null) {
  const { server, services } = fakeServices((request) =>
    request.path === STEPS_PATH
      ? steps(request)
      : isUndo(request.path)
        ? undo(request)
        : request.path === '/me'
          ? { status: 200, body: { ...me, gender: reader ?? null } }
          : { status: 200, body: { today: '2026-11-09', recent_days: [], sections: [] } },
  );
  if (reader !== undefined) await services.session.signedIn('t-1');
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <DrawerSectionScreen companyId={COMPANY} name="step_log" />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, read: () => server.requests.filter(({ path }) => path === STEPS_PATH).map(({ query }) => query), undone: () => server.requests.filter(({ path }) => isUndo(path)) };
}

const serving = (items: DrawerStep[]) => () => ({ status: 200, body: page(items) });
const rows = (screen: Awaited<ReturnType<typeof openLog>>['screen']) => readableOf(screen).map((node) => node.props.accessibilityLabel);

it('čte všechny kroky od nejnovějšího po dnech; krok řekne čas, co Bára udělala, komu a jak to dopadlo', async () => {
  const { screen, read } = await openLog(
    serving([
      step({ id: 's-4', command: 'customer_reply', proposal: { id: 'n-1', type: 'approval', outcome: 'approved' }, room_id: 'room-1', customer: horakova, message: message({ status: 'delivered' }) }),
      step({ id: 's-3', kind: 'proposed', at: '2026-11-09T07:15:00+01:00', proposal: { id: 'n-2', type: 'approval', outcome: null }, room_id: 'room-1', customer: horakova }),
      step({ id: 's-2', kind: 'discarded', at: '2026-11-05T07:20:00+01:00', proposal: { id: 'n-3', type: 'approval', outcome: 'declined' }, room_id: 'room-1', customer: horakova }),
      step({ id: 's-1', kind: 'discarded', at: '2026-11-05T07:14:00+01:00', command_outcome: 'rejected_hard_limit' }),
    ]),
  );

  expect(read()).toEqual([{}]);
  expect(textsOf(screen)).toEqual([
    'Šuplík',
    'Co udělala Bára',
    'Vše',
    'Odeslala',
    'Zahodila',
    'Dnes · 2 kroky',
    '15:07',
    'Odpověď Horákové',
    'poslala, doručeno',
    '7:15',
    'Návrh pro Horákovou',
    'navrhla, čeká na tebe',
    'čtvrtek 5. listopadu · 2 kroky',
    '7:20',
    'Návrh pro Horákovou',
    'zahodila, zamítl jsi',
    '7:14',
    'Krok',
    'zahodila, narazila na pevnou hranici',
  ]);
});

it('co řádek říká o tom, kdo čte, je v rodě jeho účtu: řemeslnice „schválila“, „zamítla“, „vrátila“ (#992)', async () => {
  const settled = (id: string, outcome: 'approved' | 'declined' | 'answered') => step({ id, kind: 'proposed', proposal: { id, type: 'approval', outcome }, room_id: 'room-1', customer: horakova });
  const shown = [
    settled('s-5', 'approved'),
    settled('s-4', 'declined'),
    settled('s-3', 'answered'),
    { ...queuedReply({ status: 'undone', undo_until: null }), id: 's-2' },
    step({ id: 's-1', room_id: 'room-1', customer: horakova, message: message({ status: 'withdrawn', status_reason: 'initiation_closed' }) }),
  ];
  const { screen } = await openLog(serving(shown), undefined, 'female');

  expect(rows(screen)).toEqual([
    '15:07, Návrh pro Horákovou, navrhla, schválila jsi ty',
    '15:07, Návrh pro Horákovou, navrhla, zamítla jsi',
    '15:07, Návrh pro Horákovou, navrhla, odpověděla jsi',
    '15:07, Odpověď Horákové, vrátila jsi, nic neodešlo',
    '15:07, Zpráva Horákové, nakonec neposlala, protože jsi jí psaní zákazníkům sama od sebe vypnula',
  ]);
});

it.each([
  ['s mužským rodem', 'male' as const],
  ['bez rodu', null],
])('účet %s čte jako dosud: „schválil jsi ty“', async (_, reader) => {
  const approved = step({ kind: 'proposed', proposal: { id: 'n-1', type: 'approval', outcome: 'approved' }, room_id: 'room-1', customer: horakova });
  const { screen } = await openLog(serving([approved]), undefined, reader);

  expect(rows(screen)).toEqual(['15:07, Návrh pro Horákovou, navrhla, schválil jsi ty']);
});

it('potvrzení položky ceníku je „Uložení do ceníku“ s ikonou ceníku, ne „Krok“; zamítnuté má stejný název a „zamítl jsi“ (#1552)', async () => {
  const confirmation = (id: string, kind: DrawerStep['kind'], outcome: 'approved' | 'declined') =>
    step({ id, kind, command: 'confirm_price_list_item', proposal: { id, type: 'approval', outcome } });
  const { screen } = await openLog(serving([confirmation('s-3', 'did', 'approved'), confirmation('s-2', 'proposed', 'declined'), confirmation('s-1', 'discarded', 'declined')]));

  expect(rows(screen)).toEqual(['15:07, Uložení do ceníku, schválil jsi ty', '15:07, Uložení do ceníku, navrhla, zamítl jsi', '15:07, Uložení do ceníku, zahodila, zamítl jsi']);
  // Zahozený řádek ikonu nemá (návrh 11h); provedený i navržený mají ikonu ceníku, ne obecnou.
  expect(byType(screen, 'Icon').map((icon) => icon.props.name).filter((name) => name === 'coins' || name === 'checks')).toEqual(['coins', 'coins']);
});

it('dohoda je v deníku „Nová dohoda“ s ikonou dohod, ne „Krok“ (#295)', async () => {
  const { screen } = await openLog(serving([step({ id: 's-1', command: 'agree_rule', proposal: { id: 's-1', type: 'approval', outcome: 'approved' } })]));

  expect(rows(screen)).toEqual(['15:07, Nová dohoda, schválil jsi ty']);
  expect(byType(screen, 'Icon').map((icon) => icon.props.name)).toContain('handshakeLine');
});

it('ukončení dohody je v deníku „Konec dohody“ s ikonou dohod, ne „Krok“ (#1616)', async () => {
  const { screen } = await openLog(serving([step({ id: 's-1', command: 'end_rule', proposal: { id: 's-1', type: 'approval', outcome: 'approved' } })]));

  expect(rows(screen)).toEqual(['15:07, Konec dohody, schválil jsi ty']);
  expect(byType(screen, 'Icon').map((icon) => icon.props.name)).toContain('handshakeLine');
});

it('zapnutí a zrušení zákazu kontaktu jsou kroky s vlastním názvem podle `change`, ne „Krok“ (#1038)', async () => {
  const changed = (id: string, change: DrawerStep['change']) => step({ id, room_id: 'room-1', customer: horakova, change });
  const { screen } = await openLog(serving([changed('s-2', 'contact_allowed'), changed('s-1', 'contact_refused')]));

  expect(rows(screen)).toEqual(['15:07, Zrušení zákazu zpráv od Báry pro Horákovou, udělala sama', '15:07, Zákaz zpráv od Báry pro Horákovou, udělala sama']);
  expect(byType(screen, 'Icon').map((icon) => icon.props.name).filter((name) => name === 'chatText' || name === 'warningTriangle' || name === 'checks')).toEqual(['chatText', 'warningTriangle']);
});

it('změny Zápisníku jsou kroky s vlastním názvem podle `change` a ikonou bloku, ne „Krok“ (#1585)', async () => {
  const changed = (id: string, change: DrawerStep['change']) => step({ id, change });
  const { screen } = await openLog(serving([changed('s-4', 'notebook_entry_cancelled'), changed('s-3', 'notebook_entry_reopened'), changed('s-2', 'notebook_entry_done'), changed('s-1', 'notebook_entry_added')]));

  expect(rows(screen)).toEqual([
    '15:07, Zrušení věci v Zápisníku, udělala sama',
    '15:07, Vrácení věci v Zápisníku, udělala sama',
    '15:07, Odškrtnutí v Zápisníku, udělala sama',
    '15:07, Zápis do Zápisníku, udělala sama',
  ]);
  expect(byType(screen, 'Icon').map((icon) => icon.props.name).filter((name) => name === 'notepadLine' || name === 'checks')).toEqual(['notepadLine', 'notepadLine', 'notepadLine', 'notepadLine']);
});

/** Krok nákladu (#1549) bez zákazníka: výčet nákladu ze serveru a jestli je náklad teď zrušený. */
const costStep = (change: DrawerStep['change'], cancelled = false, overrides: Partial<DrawerStep> = {}) =>
  step({ change, cost: { id: 'c-1', text: '2 000 Kč, cesta, Koupelna', cancelled }, ...overrides });

it('změny nákladu jsou kroky s vlastním názvem, výčtem nákladu a ikonou účtenky; řádek řekne, když je náklad teď jinak (#1549)', async () => {
  const changes = ['cost_recorded', 'cost_receipt_attached', 'cost_receipt_detached', 'cost_clarified', 'cost_corrected', 'cost_cancelled', 'cost_restored'] as const;
  const { screen } = await openLog(serving([...changes.map((change, index) => costStep(change, false, { id: `s-${index + 10}` })), costStep('cost_recorded', true, { id: 's-2' }), costStep('cost_cancelled', false, { id: 's-1' })]));

  expect(rows(screen)).toEqual([
    '15:07, Zápis nákladu · 2 000 Kč, cesta, Koupelna, udělala sama',
    '15:07, Doložení účtenky · 2 000 Kč, cesta, Koupelna, účtenka je teď od nákladu odpojená',
    '15:07, Odpojení účtenky · 2 000 Kč, cesta, Koupelna, udělala sama',
    '15:07, Doplnění nákladu · 2 000 Kč, cesta, Koupelna, udělala sama',
    '15:07, Oprava nákladu · 2 000 Kč, cesta, Koupelna, udělala sama',
    '15:07, Zrušení nákladu · 2 000 Kč, cesta, Koupelna, náklad teď zase platí',
    '15:07, Obnovení nákladu · 2 000 Kč, cesta, Koupelna, udělala sama',
    '15:07, Zápis nákladu · 2 000 Kč, cesta, Koupelna, náklad je teď zrušený',
    '15:07, Zrušení nákladu · 2 000 Kč, cesta, Koupelna, náklad teď zase platí',
  ]);
  expect(byType(screen, 'Icon').filter((icon) => icon.props.name === 'receipt')).toHaveLength(9);
  expect(buttonNamed(screen, UNDO)).toBeUndefined();
});

it('„Vrátit“ u kroku nákladu ho vrátí přes deník, čtečka to ohlásí a řádek pak řekne, že je náklad zrušený', async () => {
  let undone = false;
  const { screen, read, undone: undos } = await openLog(
    () => ({ status: 200, body: page([undone ? costStep('cost_recorded', true) : costStep('cost_recorded', false, { undoable: true })]) }),
    () => ((undone = true), { status: 200, body: costStep('cost_recorded', true) }),
  );

  await tap(buttonNamed(screen, UNDO));
  await settle();

  expect(undos().map(({ method, path, headers }) => [method, path, headers.has(IDEMPOTENCY_HEADER)])).toEqual([['POST', STEP_UNDO_PATH, true]]);
  expect(read()).toHaveLength(2);
  expect(nativeSystem.announcements).toContain('Vráceno, náklad je zrušený.');
  expect(rows(screen)).toEqual(['15:07, Zápis nákladu · 2 000 Kč, cesta, Koupelna, náklad je teď zrušený']);
  expect(buttonNamed(screen, UNDO)).toBeUndefined();
});

it('odmítnutí vrácení nákladu řekne větu serveru pod krokem i po obnovení; bez sítě další ťuknutí nese stejný klíč', async () => {
  const refused = 'Tenhle náklad už zase platí, není co vracet.';
  let answered = false;
  const { screen, read } = await openLog(
    () => ({ status: 200, body: page([costStep('cost_cancelled', answered, { undoable: !answered })]) }),
    () => ((answered = true), { status: 422, body: { code: 'step_not_undoable', message: refused } }),
  );
  await tap(buttonNamed(screen, UNDO));
  await settle();

  expect(read()).toHaveLength(2);
  expect(textsOf(screen)).toContain(refused);
  expect(nativeSystem.announcements).toContain(refused);

  await unmountAll();
  const offline = await openLog(serving([costStep('cost_cancelled', true, { undoable: true })]), () => 'network');
  await tap(buttonNamed(offline.screen, UNDO));
  await settle();
  expect(textsOf(offline.screen)).toContain(networkFailure.message);
  await tap(buttonNamed(offline.screen, UNDO));
  await settle();
  const [first, again] = offline.undone().map(({ headers }) => headers.get(IDEMPOTENCY_HEADER));
  expect(again).toBe(first);
  expect(offline.read()).toHaveLength(1);
});

it('zpráva stažená kvůli zákazu kontaktu řekne proč (#1038)', async () => {
  const { screen } = await openLog(serving([step({ room_id: 'room-1', customer: horakova, message: message({ status: 'withdrawn', status_reason: 'contact_refused' }) })]));

  expect(rows(screen)).toEqual(['15:07, Zpráva Horákové, nakonec neposlala, protože zákazník nechce zprávy od Báry']);
});

it('stažená zpráva je jeden krok se stavem: řekne proč neodešla a nepíše „zahodila“', async () => {
  const withdrawn = (id: string, kind: DrawerStep['kind'], reason: string | null) =>
    step({ id, kind, room_id: 'room-1', customer: horakova, message: message({ id, status: 'withdrawn', status_reason: reason }) });
  const { screen } = await openLog(serving([withdrawn('m-a', 'did', 'customer_wrote'), withdrawn('m-b', 'discarded', 'initiated_limit'), withdrawn('m-c', 'did', 'něco_nového')]));

  expect(rows(screen)).toEqual([
    '15:07, Zpráva Horákové, nakonec neposlala, protože zákazník mezitím napsal',
    '15:07, Zpráva Horákové, nakonec neposlala, protože by překročila denní strop zpráv',
    '15:07, Zpráva Horákové, nakonec neposlala',
  ]);
});

it('den řekne počet kroků celého dne ze serveru, i když jeho část je na další stránce; počet je podle přepínače', async () => {
  const today = (id: string, at = '2026-11-09T15:07:00+01:00') => step({ id, at, command: 'set_weekend_reminders' });
  const { screen } = await openLog(({ query }) =>
    query.cursor === 's-3'
      ? { status: 200, body: page([today('s-2', '2026-11-09T07:00:00+01:00'), step({ id: 's-1', at: '2026-11-05T07:00:00+01:00' })], null, [{ date: '2026-11-09', count: 11 }, { date: '2026-11-05', count: 1 }]) }
      : { status: 200, body: page([today('s-4'), today('s-3')], 's-3', [{ date: '2026-11-09', count: query.step_kind === 'did' ? 4 : 11 }]) },
  );
  const days = () => byType(screen, 'Text').filter((node) => node.props.accessibilityRole === 'header').map((node) => node.children.join(''));

  expect(days()).toContain('Dnes · 11 kroků');
  await tap(buttonNamed(screen, 'Ukázat další'));
  await settle();
  expect(days().filter((day) => day.startsWith('Dnes') || day.startsWith('čtvrtek'))).toEqual(['Dnes · 11 kroků', 'čtvrtek 5. listopadu · 1 krok']);

  await tap(byLabel(screen, 'Odeslala'));
  await settle();
  expect(days()).toContain('Dnes · 4 kroky');
});

it('neznámý druh, příkaz i stav zprávy nespadne; zákazník bez tvarů jména stojí za názvem, jak je', async () => {
  const unknown = { kind: 'thought', command: 'brand_new_command', message: { ...message(), status: 'teleported' } } as unknown as Partial<DrawerStep>;
  const { screen } = await openLog(serving([step({ ...unknown, room_id: 'room-1', customer: { ...horakova, name_forms: null } })]));

  expect(rows(screen)).toEqual(['15:07, Zpráva · Jana Horáková, udělala']);
});

it('přepínač vybere druh kroku a deník čte jen ten; „Odeslala“ čte provedené kroky, i ty ze schválených návrhů', async () => {
  const { screen, read } = await openLog(serving([]));

  expect(byLabel(screen, 'Které kroky chceš vidět')?.props.accessibilityRole).toBe('radiogroup');
  await tap(byLabel(screen, 'Odeslala'));
  await settle();
  await tap(byLabel(screen, 'Zahodila'));
  await settle();

  expect(read()).toEqual([{}, { step_kind: 'did' }, { step_kind: 'discarded' }]);
  expect(textsOf(screen)).toContain('Zatím tu ode mě nic není');
});

it.each([
  ['jde vrátit', queuedReply(), true],
  ['okno na vrácení uplynulo', queuedReply({ undo_until: PAST }), false],
  ['server vrátit nedovolí (už odešla, nebo kanál bez okna)', queuedReply({ status: 'sent', undo_until: null }), false],
  ['krok bez zprávy', step({ kind: 'proposed', proposal: { id: 'n-1', type: 'approval', outcome: null } }), false],
])('„Vrátit“ je jen u kroku, který ještě nedošel k zákazníkovi: %s', async (_, shown, undoable) => {
  const { screen } = await openLog(serving([shown]));

  expect(buttonNamed(screen, UNDO) !== undefined).toBe(undoable);
});

it('když okno na vrácení uplyne, „Vrátit“ zmizí a deník se jednou načte znovu, ať řádek ukáže, co se se zprávou stalo', async () => {
  let elapsed = false;
  const { screen, read } = await openLog(() => ({ status: 200, body: page([elapsed ? queuedReply({ status: 'sent', undo_until: null }) : queuedReply({ undo_until: new Date(Date.now() + 1200).toISOString() })]) }));
  expect(buttonNamed(screen, UNDO)).toBeDefined();
  elapsed = true;

  await act(async () => new Promise((resolve) => setTimeout(resolve, 2300)));
  await settle();

  expect(buttonNamed(screen, UNDO)).toBeUndefined();
  expect(read()).toHaveLength(2);
  expect(rows(screen)).toEqual(['15:07, Odpověď Horákové, poslala']);
});

it('když server po vypršení okna stav ještě nezmění, další obnovení deníku nepřijde', async () => {
  const { screen, read } = await openLog(serving([queuedReply({ undo_until: new Date(Date.now() + 1200).toISOString() })]));

  await act(async () => new Promise((resolve) => setTimeout(resolve, 2300)));
  await settle();
  await act(async () => new Promise((resolve) => setTimeout(resolve, 2300)));

  expect(buttonNamed(screen, UNDO)).toBeUndefined();
  expect(read()).toHaveLength(2);
});

it('„Vrátit“ vrátí zprávu kroku a deník se načte znovu; krok pak řekne, že nic neodešlo', async () => {
  let undone = false;
  const { screen, read, undone: undos } = await openLog(
    () => ({ status: 200, body: page([undone ? queuedReply({ status: 'undone', undo_until: null }) : queuedReply()]) }),
    () => {
      undone = true;

      return { status: 200, body: { id: 'm-1', status: 'undone', undo_until: null } };
    },
  );

  await tap(buttonNamed(screen, UNDO));
  await settle();

  expect(undos().map(({ method, headers }) => [method, headers.has(IDEMPOTENCY_HEADER)])).toEqual([['POST', true]]);
  expect(read()).toHaveLength(2);
  expect(nativeSystem.announcements).toContain('Vráceno, nic neodešlo.');
  expect(rows(screen)).toEqual(['15:07, Odpověď Horákové, vrátil jsi, nic neodešlo']);
  expect(buttonNamed(screen, UNDO)).toBeUndefined();
});

it('„Vrátit“ nového pokusu po neznámém doručení: krok zůstane „nevím, jestli došla“ a hláška netvrdí, že nic neodešlo', async () => {
  let returned = false;
  const { screen, read } = await openLog(
    () => ({ status: 200, body: page([returned ? queuedReply({ status: 'unknown', undo_until: null }) : queuedReply()]) }),
    () => {
      returned = true;

      return { status: 200, body: { id: 'm-1', status: 'unknown', undo_until: null } };
    },
  );

  await tap(buttonNamed(screen, UNDO));
  await settle();

  expect(read()).toHaveLength(2);
  expect(nativeSystem.announcements).toContain('Vráceno, nový pokus neodejde. Nevím ale, jestli zpráva došla.');
  expect(nativeSystem.announcements.join(' ')).not.toContain('nic neodešlo');
  expect(rows(screen)).toEqual(['15:07, Odpověď Horákové, poslala, nevím, jestli došla']);
  expect(buttonNamed(screen, UNDO)).toBeUndefined();
});

it('zpráva, která už odchází, skončí lidskou větou pod krokem; věta po obnovení deníku zůstane', async () => {
  let dispatched = false;
  const { screen, read } = await openLog(
    () => ({ status: 200, body: page([dispatched ? queuedReply({ status: 'dispatching', undo_until: null }) : queuedReply()]) }),
    () => {
      dispatched = true;

      return { status: 422, body: { code: 'already_dispatched', message: 'Zpráva už odešla nebo se odesílá, vrátit ji nejde.' } };
    },
  );

  await tap(buttonNamed(screen, UNDO));
  await settle();

  expect(read()).toHaveLength(2);
  expect(textsOf(screen)).toContain('Už je na cestě k zákazníkovi, vrátit ji nejde.');
  expect(nativeSystem.announcements).toContain('Už je na cestě k zákazníkovi, vrátit ji nejde.');
  expect(rows(screen)).toEqual(['15:07, Odpověď Horákové, právě odchází']);
  expect(buttonNamed(screen, UNDO)).toBeUndefined();
});

it('zpráva, která už nečeká, řekne to větou; jiné odmítnutí větou ze serveru', async () => {
  const refusing = (code: string) => openLog(serving([queuedReply()]), () => ({ status: 422, body: { code, message: 'Text ze serveru.' } }));

  const notQueued = await refusing('not_queued');
  await tap(buttonNamed(notQueued.screen, UNDO));
  await settle();
  expect(textsOf(notQueued.screen)).toContain('Tahle zpráva už nečeká na odeslání, vrátit ji nejde.');

  await unmountAll();
  const other = await refusing('something_else');
  await tap(buttonNamed(other.screen, UNDO));
  await settle();
  expect(textsOf(other.screen)).toContain('Text ze serveru.');
});

it('bez sítě vrácení řekne proč a další ťuknutí pošle stejný klíč, deník nečte znovu', async () => {
  const { screen, read, undone } = await openLog(serving([queuedReply()]), () => 'network');

  await tap(buttonNamed(screen, UNDO));
  await settle();
  expect(textsOf(screen)).toContain(networkFailure.message);

  await tap(buttonNamed(screen, UNDO));
  await settle();

  const [first, again] = undone().map(({ headers }) => headers.get(IDEMPOTENCY_HEADER));
  expect(again).toBe(first);
  expect(read()).toHaveLength(1);
});

it('čtečka čte nadpis dne, krok jako odkaz a „Vrátit“ jako samostatné tlačítko, v pořadí jako oko', async () => {
  const { screen } = await openLog(serving([queuedReply()]));
  const reader = visibleToReaderOf(screen).filter((node) => node.props.accessibilityRole === 'header' || node.props.accessibilityLabel);
  const day = reader.findIndex((node) => node.props.accessibilityRole === 'header' && node.children.join('') === 'Dnes · 1 krok');

  expect(reader.slice(day, day + 3).map((node) => [node.props.accessibilityRole, node.props.accessibilityLabel ?? node.children.join('')])).toEqual([
    ['header', 'Dnes · 1 krok'],
    ['link', '15:07, Odpověď Horákové, čeká na odeslání'],
    ['button', 'Vrátit: Odpověď Horákové'],
  ]);
});

it('velké písmo nic nezkracuje: žádný text kroku nemá omezený počet řádků', async () => {
  const { screen } = await openLog(serving([queuedReply()]));

  expect(byType(screen, 'Text').filter((node) => node.props.numberOfLines !== undefined)).toEqual([]);
});

it('ťuknutí na krok otevře místnost zákazníka; krok bez zákazníka vede zpátky do rozhovoru', async () => {
  const { screen } = await openLog(serving([queuedReply(), step({ id: 's-2', at: '2026-11-09T09:00:00+01:00', command: 'set_weekend_reminders' })]));

  await tap(byLabel(screen, '15:07, Odpověď Horákové, čeká na odeslání'));
  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/rooms/[room]', params: { company: COMPANY, room: 'room-1' } } }]);

  await unmountAll();
  const plain = await openLog(serving([step({ command: 'set_weekend_reminders' })]));
  await tap(byLabel(plain.screen, '15:07, Připomínky termínů o víkendu, udělala sama'));

  expect(nativeSystem.navigations.slice(-1)).toEqual([{ method: 'dismissTo', href: '/' }]);
});

it.each([
  [0, 'zatím žádný'],
  [1, '1 krok'],
  [3, '3 kroky'],
  [12, '12 kroků'],
])('dlaždice v celém šuplíku řekne počet kroků ze serveru (%i) slovy „%s“, i čtečce', async (count, words) => {
  const { services } = fakeServices(() => ({ status: 200, body: { today: '2026-11-09', recent_days: [], sections: [{ name: 'step_log', count }] } }));
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <WholeDrawerScreen companyId={COMPANY} />
    </QueryClientProvider>,
  );
  await settle();

  expect(buttonNamed(screen, `Co udělala Bára, ${words}`)).toBeDefined();
});

it('čtečka pojmenuje i vypnutý druh, který Účet nezná, a neznámý druh nové verze serveru nechá bez názvu', async () => {
  const { screen } = await openLog(
    serving([step({ id: 's-3', change: 'access_revoked', access: 'call_forwarding' }), step({ id: 's-2', change: 'access_revoked', access: 'notifications' }), step({ id: 's-1', change: 'access_revoked', access: 'mailbox' })]),
  );
  expect(rows(screen)).toEqual(['15:07, Vypnutí přístupu · Přesměrování hovorů, udělala sama', '15:07, Vypnutí přístupu · Oznámení, udělala sama', '15:07, Vypnutí přístupu, udělala sama']);
});

it('čtečka pojmenuje vypnutý přístup i na starším serveru bez druhu', async () => {
  const { screen } = await openLog(serving([step({ id: 's-2', change: 'access_revoked', access: 'calendar' }), step({ id: 's-1', change: 'access_revoked' })]));
  expect(rows(screen)).toEqual(['15:07, Vypnutí přístupu · Kalendář, udělala sama', '15:07, Vypnutí přístupu, udělala sama']);
});
