import { QueryClientProvider } from '@tanstack/react-query';
import { Linking } from 'react-native';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { ConversationBlock } from '@/conversation/blocks/blockModule';
import { BlockView } from '@/conversation/blocks/conversationBlocks';
import { useQuickReplies } from '@/conversation/quickReplies/useQuickReplies';
import { blockSamples, sampleToday } from '@/conversation/blocks/stories/blockSamples';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem, setPlatform } from '@/testSupport/nativeMock';
import { buttonNamed, byType, labelledOf, renderNative, tap, textsOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { CalendarDetailScreen } from './CalendarDetailScreen';
import { detailHref, requestOf } from './detailKinds';
import type { AppointmentData } from './kinds/appointment/appointmentContent';
import type { WindowData } from './kinds/window/windowContent';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(resetNativeSystem);
afterEach(async () => {
  await unmountAll();
  vi.restoreAllMocks();
});

const APPOINTMENT = '0192f0c1-7a3e-7000-8000-0000000000a1';
const PERSON = '0192f0c1-7a3e-7000-8000-000000000003';
const APPOINTMENT_PATH = `/companies/${COMPANY}/calendar/appointments/${APPOINTMENT}`;
const WINDOW_PATH = `/companies/${COMPANY}/calendar/window`;
const NAVIGATE = 'Navigovat';
const CALL = 'Zavolat';

/** Domluvený termín s adresou a telefonem (návrh 7f, „Potvrzený termín“). */
const agreed: AppointmentData = {
  id: APPOINTMENT,
  kind: 'work',
  state: 'agreed',
  parts: [{ starts_at: '2026-11-03T13:00:00+01:00', ends_at: '2026-11-03T14:00:00+01:00' }],
  proposed_by: 'tradesman',
  hold_expires_at: null,
  replaces_appointment_id: null,
  job: { address: 'jobs/j-1', title: 'Podlaha 2026', source: 'manual', job_site_address: 'Na Ořechovce 14, Praha 6' },
  customer: { address: `people/${PERSON}`, name: 'Jana Horáková', initial: 'H', identifiers: [{ type: 'email', value: 'jana@example.cz' }, { type: 'phone', value: '+420 777 123 456' }] },
  enquiry_note: 'Chce šedý vinyl.',
  company_note: null,
  materials: [{ list: 'Podlaha 2026', text: 'Vinyl šedý, 11 balení', amount: null }],
  quote: null,
  visit: null,
};

const withCustomer = (customer: Partial<NonNullable<AppointmentData['customer']>>): AppointmentData => ({ ...agreed, customer: { ...agreed.customer!, ...customer } });

const freeWindow: WindowData = {
  starts_at: '2026-11-03T11:00:00+01:00',
  ends_at: '2026-11-03T17:00:00+01:00',
  available: true,
  offered_to_customers: true,
  proposals: [{ appointment_id: 'p-1', state: 'awaiting_tradesman', job: 'Podlaha 2026', customer: 'Jana Horáková', start: '2026-11-03T13:00:00+01:00', end: '2026-11-03T14:00:00+01:00' }],
};

type Reply = { status: number; body?: unknown } | 'network';

/** Otevře detail `kind` s parametry `params` nad falešným serverem. */
async function open(kind: string, params: Record<string, string>, reply: (request: Recorded) => Reply) {
  const { server, services } = fakeServices(reply);
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <CalendarDetailScreen companyId={COMPANY} kind={kind} params={params} />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, server };
}

const openAppointment = (data: AppointmentData) => open('appointment', { id: APPOINTMENT }, (request) => (request.path === APPOINTMENT_PATH ? { status: 200, body: data } : { status: 404 }));
/** Parametry trasy okna tak, jak je zapíše `detailHref` (bez firmy a druhu). */
const windowParams = (starts_at: string, ends_at: string) => {
  const { company: _company, kind: _kind, ...params } = (detailHref(COMPANY, { kind: 'window', starts_at, ends_at }) as { params: Record<string, string> }).params;

  return params;
};
const openWindow = (data: WindowData) => open('window', windowParams(data.starts_at, data.ends_at), (request) => (request.path === WINDOW_PATH ? { status: 200, body: data } : { status: 404 }));
const buttons = (screen: Awaited<ReturnType<typeof openAppointment>>['screen']) => labelledOf(screen).filter((node) => node.props.accessibilityRole === 'button' && node.props.accessibilityLabel !== 'Zavřít').map((node) => node.props.accessibilityLabel);

it('domluvený termín: nadpis zákazník, štítek, kdy, adresa, telefon, poznámka a materiál; čtečka čte v pořadí očí', async () => {
  const { screen } = await openAppointment(agreed);
  const headers = visibleToReaderOf(screen).filter((node) => node.props.accessibilityRole === 'header');

  expect(headers.flatMap((node) => node.children)).toEqual(['Jana Horáková']);
  expect(textsOf(screen)).toEqual([
    'Jana Horáková',
    'potvrzeno',
    'út 3. 11. · 13:00–14:00',
    'Podlaha 2026',
    'práce',
    'Na Ořechovce 14, Praha 6',
    'H',
    'Jana Horáková',
    '+420 777 123 456',
    'Chce šedý vinyl.',
    'Zákazník napsal',
    'Vinyl šedý, 11 balení',
    'Materiál · Podlaha 2026',
    NAVIGATE,
    CALL,
    'Posunout nebo zrušit? Řekni to Báře.',
  ]);
  expect(labelledOf(screen).map((node) => node.props.accessibilityLabel)).toContain('úterý 3. listopadu, od 13:00 do 14:00');
  expect(buttons(screen)).toEqual([NAVIGATE, CALL]);
});

it('„Navigovat“ otevře mapy s adresou (iPhone Apple Mapy, Android geo), „Zavolat“ první telefon zákazníka', async () => {
  const openURL = vi.spyOn(Linking, 'openURL').mockResolvedValue(undefined);
  const { screen } = await openAppointment(agreed);

  await tap(buttonNamed(screen, NAVIGATE));
  await tap(buttonNamed(screen, CALL));
  expect(openURL.mock.calls).toEqual([['https://maps.apple.com/?q=Na%20O%C5%99echovce%2014%2C%20Praha%206'], ['tel:+420777123456']]);

  await unmountAll();
  setPlatform('android');
  openURL.mockClear();
  await tap(buttonNamed((await openAppointment(agreed)).screen, NAVIGATE));
  expect(openURL.mock.calls).toEqual([['geo:0,0?q=Na%20O%C5%99echovce%2014%2C%20Praha%206']]);
});

it('bez adresy tlačítko „Navigovat“ chybí, bez telefonu „Zavolat“, bez obojího žádné; e-mail volat nejde', async () => {
  const noAddress = { ...agreed, job: { ...agreed.job, job_site_address: null } };

  expect(buttons((await openAppointment(noAddress)).screen)).toEqual([CALL]);
  await unmountAll();
  expect(buttons((await openAppointment(withCustomer({ identifiers: [{ type: 'email', value: 'jana@example.cz' }] }))).screen)).toEqual([NAVIGATE]);
  await unmountAll();
  const nothing = await openAppointment({ ...noAddress, customer: null });
  expect(buttons(nothing.screen)).toEqual([]);
  expect(textsOf(nothing.screen)).toContain('Podlaha 2026');
});

it('prázdná adresa z kalendáře se bere jako žádná', async () => {
  expect(buttons((await openAppointment({ ...agreed, job: { ...agreed.job, job_site_address: '  ' } })).screen)).toEqual([CALL]);
});

it('zrušený termín se ukáže se štítkem „zrušeno“, bez navigace a bez věty o posunu; volat jde dál', async () => {
  const { screen } = await openAppointment({ ...agreed, state: 'cancelled' });

  expect(textsOf(screen)).toContain('zrušeno');
  expect(textsOf(screen)).not.toContain('Posunout nebo zrušit? Řekni to Báře.');
  expect(buttons(screen)).toEqual([CALL]);
});

it('stav, který aplikace nezná, nemá štítek ani větu a netvrdí o termínu nic; volat jde', async () => {
  const { screen } = await openAppointment({ ...agreed, state: 'archived' as never });

  expect(textsOf(screen)).not.toEqual(expect.arrayContaining(['návrh · čeká na tebe']));
  expect(textsOf(screen)).not.toContain('potvrzeno');
  expect(textsOf(screen)[1]).toBe('út 3. 11. · 13:00–14:00');
  expect(buttons(screen)).toEqual([CALL]);
});

it('časy okna s posunem pásma přežijí trasu, i když ji dekóduje i naivní čtení adresy, kde `+` je mezera', () => {
  const window = { starts_at: '2026-11-03T11:00:00+01:00', ends_at: '2026-11-03T17:00:00+01:00' };
  const params = windowParams(window.starts_at, window.ends_at);
  // Nejhorší dekódování: hodnoty bez kódování v adrese, `URLSearchParams` z `+` udělá mezeru.
  const decoded = Object.fromEntries(new URLSearchParams(Object.entries(params).map(([name, value]) => `${name}=${value}`).join('&')));

  expect(Object.values(params).some((value) => value.includes('+'))).toBe(false);
  expect(decoded).toEqual(params);
  expect(requestOf('window', decoded)).toEqual({ kind: 'window', ...window });
  expect(requestOf('window', Object.fromEntries(new URLSearchParams(new URLSearchParams(params).toString())))).toEqual({ kind: 'window', ...window });
});

it('návrh čeká na tebe: kdo ho navrhl a do kdy platí podržení; čekající na zákazníka má vlastní štítek a větu', async () => {
  const waiting = { ...agreed, state: 'awaiting_tradesman' as const, proposed_by: 'customer' as const, hold_expires_at: '2026-11-02T12:00:00+01:00' };
  const mine = await openAppointment(waiting);
  expect(textsOf(mine.screen)).toEqual(expect.arrayContaining(['návrh · čeká na tebe', 'Navrhl zákazník', 'Podržíme do 2. 11. 12:00', 'Řekni Báře, co jí má napsat.']));
  // Tlačítka k potvrzení patří dílčím ticketům (#607, #608), tady nejsou ani vypnutá.
  expect(buttons(mine.screen)).toEqual([NAVIGATE, CALL]);

  await unmountAll();
  const theirs = await openAppointment({ ...agreed, state: 'awaiting_customer', proposed_by: 'assistant' });
  expect(textsOf(theirs.screen)).toEqual(expect.arrayContaining(['návrh · čeká na zákazníka', 'Navrhla Bára', 'Mám ho popohnat? Řekni Báře.']));
});

it('proběhlá návštěva: fotky zakázky a faktury s dnem zaplacení', async () => {
  const { screen } = await openAppointment({
    ...agreed,
    visit: { photo_count: 3, invoices: [{ address: 'invoices/i-1', number: '2026-041', payable: '2 375 Kč', paid: true, paid_on: '2026-10-22' }, { address: 'invoices/i-2', number: '2026-042', payable: '900 Kč', paid: false, paid_on: null }] },
  });

  expect(textsOf(screen)).toEqual(expect.arrayContaining(['3 fotky', 'Faktura 2026-041 · 2 375 Kč · zaplaceno 22. 10.', 'Faktura 2026-042 · 900 Kč']));
});

it('volné okno: štítek „volno“, kdy, nabízí ho výloha, čekající návrh; žádná tlačítka (#609, #610), věta pro Báru', async () => {
  const { screen, server } = await openWindow(freeWindow);

  expect(textsOf(screen)).toEqual(['Volno', 'volno', 'út 3. 11. · 11:00–17:00', 'Výloha tenhle čas zákazníkům nabízí', 'Jana Horáková · 13:00–14:00 · čeká na tebe', 'Podlaha 2026', 'Řekni Báře, co s tímhle časem.']);
  expect(buttons(screen)).toEqual([]);
  // Posun pásma `+01:00` projde serverem tak, jak je (zakódovaný `%2B`, ne mezera).
  expect(server.requests.map((request) => request.query)).toEqual([{ starts_at: '2026-11-03T11:00:00+01:00', ends_at: '2026-11-03T17:00:00+01:00' }]);
});

it('okno, které už není celé volné, to řekne místo „volno“; neznámá nabídka výlohy se neukáže', async () => {
  const { screen } = await openWindow({ ...freeWindow, available: false, offered_to_customers: null });

  expect(textsOf(screen)).toContain('už není celé volné');
  expect(textsOf(screen)).not.toContain('volno');
  expect(textsOf(screen).some((text) => text.startsWith('Výloha'))).toBe(false);
});

it('chyba načtení se řekne větou a „Zkusit znovu“ načte detail; nad ním zatím nic není', async () => {
  let fail = true;
  const { screen } = await open('appointment', { id: APPOINTMENT }, () => (fail ? 'network' : { status: 200, body: agreed }));

  expect(byType(screen, 'ActivityIndicator')).toEqual([]);
  expect(textsOf(screen)).toContain('Zkusit znovu');
  expect(textsOf(screen)).not.toContain('potvrzeno');
  expect(buttons(screen)).toEqual(['Zkusit znovu']);

  fail = false;
  await tap(buttonNamed(screen, 'Zkusit znovu'));
  await settle();

  expect(textsOf(screen)).toContain('potvrzeno');
  expect(textsOf(screen)).not.toContain('Zkusit znovu');
});

it('termín, který server nezná (404), nenabízí opakování, které by nepomohlo', async () => {
  const { screen } = await open('appointment', { id: APPOINTMENT }, () => ({ status: 404, body: { message: 'Not found.' } }));

  expect(textsOf(screen)).not.toContain('Zkusit znovu');
});

it('křížek i ztmavený rozhovor kartu zavřou, a to jen jednou; čtečka zůstane v kartě', async () => {
  const { screen } = await openAppointment(agreed);

  expect(visibleToReaderOf(screen).some((node) => node.props.accessibilityViewIsModal === true)).toBe(true);
  await tap(buttonNamed(screen, 'Zavřít'));
  await tap(byType(screen, 'Pressable')[0]);

  expect(nativeSystem.navigations).toEqual([{ method: 'back' }]);
});

it('adresa bez údajů nebo s druhem, který aplikace nezná, ukáže větu a jde zavřít', async () => {
  const unknown = await open('invoice', { id: 'x' }, () => ({ status: 404 }));
  expect(textsOf(unknown.screen)).toContain('Tenhle detail aplikace neumí otevřít.');
  expect(unknown.server.requests).toEqual([]);
  await tap(buttonNamed(unknown.screen, 'Zavřít'));
  expect(nativeSystem.navigations).toEqual([{ method: 'back' }]);

  expect(requestOf('window', { starts_at: '2026-11-03T11:00:00+01:00' })).toBeNull();
  expect(requestOf('appointment', { id: '' })).toBeNull();
  expect(requestOf('window', { starts_at: 'a', ends_at: 'b' })).toEqual({ kind: 'window', starts_at: 'a', ends_at: 'b' });
});

it('cesta k detailu nese druh v adrese a údaje v parametrech', () => {
  expect(detailHref(COMPANY, { kind: 'appointment', id: 'a-1' })).toEqual({ pathname: '/(app)/companies/[company]/calendar/[kind]', params: { company: COMPANY, kind: 'appointment', id: 'a-1' } });
  expect(detailHref(COMPANY, { kind: 'window', starts_at: 's', ends_at: 'e' })).toEqual({
    pathname: '/(app)/companies/[company]/calendar/[kind]',
    params: { company: COMPANY, kind: 'window', starts_at: 's', ends_at: 'e' },
  });
});

/** Blok se řádky, na které jde ťuknout, a ťuknutí na řádek podle popisku. */
async function tapped(block: ConversationBlock, label: string | RegExp, { busy = false }: { busy?: boolean } = {}) {
  const openDetail = vi.fn();
  const sendText = vi.fn(() => Promise.resolve(true));
  const screen = await renderNative(<BlockView block={block} today={sampleToday} openSection={vi.fn()} openPerson={vi.fn()} sendText={sendText} busy={busy} openDetail={openDetail} />);
  await tap(buttonNamed(screen, label));

  return { openDetail, sendText, screen };
}

const svoboda = blockSamples.day.slots.appointments[0];

it('den: ťuknutí na termín otevře jeho detail, na mezeru mezi termíny detail okna', async () => {
  expect((await tapped(blockSamples.day, /^od 7:30 do 14:00, Svoboda/)).openDetail).toHaveBeenCalledExactlyOnceWith({ kind: 'appointment', id: svoboda.appointment_id });
  expect((await tapped(blockSamples.day, 'od 14:00, Volno do 15:00')).openDetail).toHaveBeenCalledExactlyOnceWith({
    kind: 'window',
    starts_at: '2026-10-30T14:00:00+01:00',
    ends_at: '2026-10-30T15:00:00+01:00',
  });
});

const twoInMonth: ConversationBlock = {
  type: 'schedule_month',
  slots: { ...blockSamples.month.slots, appointments: [...blockSamples.month.slots.appointments, { ...blockSamples.month.slots.appointments[0], appointment_id: 'druhy', start: '2026-11-02T17:00:00+01:00', end: '2026-11-02T18:00:00+01:00' }] },
};

it('týden a měsíc: den s jedním termínem otevře rovnou detail, den s víc termíny požádá Báru o den (detail až z denního bloku)', async () => {
  const single = await tapped(blockSamples.week, /^úterý 27\. října/);
  expect(single.openDetail).toHaveBeenCalledExactlyOnceWith({ kind: 'appointment', id: blockSamples.week.slots.appointments[0].appointment_id });
  expect(single.sendText).not.toHaveBeenCalled();

  const week = await tapped(blockSamples.week, /^čtvrtek 29\. října/);
  expect(week.openDetail).not.toHaveBeenCalled();
  expect(week.sendText).toHaveBeenCalledExactlyOnceWith('Ukaž mi den: čtvrtek 29. října');

  const month = await tapped(twoInMonth, /^pondělí 2\. listopadu/);
  expect(month.openDetail).not.toHaveBeenCalled();
  expect(month.sendText).toHaveBeenCalledExactlyOnceWith('Ukaž mi den: pondělí 2. listopadu');
  expect(buttonNamed(month.screen, /^pondělí 2\. listopadu/)?.props.accessibilityHint).toBe('Ukáže ten den po hodinách');

  const oneInMonth = await tapped(blockSamples.month, /^úterý 3\. listopadu/);
  expect(oneInMonth.openDetail).toHaveBeenCalledExactlyOnceWith({ kind: 'appointment', id: blockSamples.month.slots.appointments[1]?.appointment_id });
});

it('měsíc: den bez termínu není tlačítko', async () => {
  const screen = await renderNative(<BlockView block={blockSamples.month} today={sampleToday} openSection={vi.fn()} openPerson={vi.fn()} sendText={vi.fn()} busy={false} openDetail={vi.fn()} />);
  const empty = labelledOf(screen).filter((node) => String(node.props.accessibilityLabel).includes('nic v kalendáři'));

  expect(empty.length).toBeGreaterThan(0);
  expect(empty.filter((node) => node.props.accessibilityRole === 'button' || node.props.onPress !== undefined)).toEqual([]);
});

/** Rozhovor v malém: blok kalendáře s `sendText` přes skutečné `useQuickReplies`, jako v `ConversationScreen`. */
function Conversation({ send }: { send: (text: string) => Promise<boolean> }) {
  const replies = useQuickReplies(send, false);

  return <BlockView block={twoInMonth} today={sampleToday} openSection={vi.fn()} openPerson={vi.fn()} sendText={replies.onReply} busy={replies.busy} openDetail={vi.fn()} />;
}

it('dvě rychlá ťuknutí na den s víc termíny pošlou Báře jednu větu, ne dvě', async () => {
  const send = vi.fn(() => new Promise<boolean>(() => undefined));
  const screen = await renderNative(<Conversation send={send} />);
  await tap(buttonNamed(screen, /^pondělí 2\. listopadu/));
  await tap(buttonNamed(screen, /^pondělí 2\. listopadu/));

  expect(send).toHaveBeenCalledExactlyOnceWith('Ukaž mi den: pondělí 2. listopadu');
});

it('volno: řádek okna otevře jeho detail s časy z bloku; návštěvy: řádek návštěvy detail termínu', async () => {
  expect((await tapped(blockSamples.freeTime, /^úterý 3\. listopadu, Od 11:00/)).openDetail).toHaveBeenCalledExactlyOnceWith({
    kind: 'window',
    starts_at: '2026-11-03T11:00:00+01:00',
    ends_at: '2026-11-03T17:00:00+01:00',
  });
  expect((await tapped(blockSamples.visits, /^středa 14\. října/)).openDetail).toHaveBeenCalledExactlyOnceWith({ kind: 'appointment', id: blockSamples.visits.slots.visits[0].appointment_id });
});

it('bez `openDetail` (Storybook) se řádky kalendáře jen čtou, nejsou to tlačítka', async () => {
  const screen = await renderNative(<BlockView block={blockSamples.day} today={sampleToday} openSection={vi.fn()} openPerson={vi.fn()} sendText={vi.fn()} busy={false} />);

  expect(labelledOf(screen).filter((node) => node.props.accessibilityRole === 'button')).toEqual([]);
});
