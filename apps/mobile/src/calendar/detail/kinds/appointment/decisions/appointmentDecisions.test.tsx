import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { IDEMPOTENCY_HEADER } from '@/api/idempotency/idempotencyMiddleware';
import { networkFailure } from '@/api/rejection';
import { CalendarDetailScreen } from '@/calendar/detail/CalendarDetailScreen';
import { offlineMessage } from '@/connectivity/offlineTexts';
import type { OpenProposal, ProposalOf } from '@/conversation/proposals/proposalModule';
import { proposalsKey } from '@/conversation/proposals/proposalSource';
import { createQueryClient } from '@/query/createQueryClient';
import { me, type Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { colors } from '@/ui/theme';
import { buttonNamed, renderNative, tap, textsOf, touchableOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import type { AppointmentData } from '../appointmentContent';
import { agreedAppointment, waitingAppointment } from '../appointmentFixtures';
import type { AppointmentDecision } from './appointmentDecision';
import { appointmentDecisions } from './appointmentDecisions';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* „Potvrdit termín“ v detailu kalendáře (#607): odpověď na kartu žádosti o termín, stejná jako ťuknutí v rozhovoru. */

beforeEach(() => {
  resetNativeSystem();
  vi.useFakeTimers();
});
afterEach(async () => {
  await unmountAll();
  onlineManager.setOnline(true);
  vi.useRealTimers();
});

const COMPANY = me.companies[0]!.id;
const PROPOSALS = `/companies/${COMPANY}/proposals`;
const CONFIRM = 'Potvrdit termín';
const LATE = 'Potvrzení se tu zatím neukázalo. Jak to dopadlo, uvidíš v rozhovoru.';
const REJECTED = 'Potvrzení neprošlo: žádost o termín už je vyřízená nebo stažená. Jak to je teď, uvidíš v rozhovoru.';
const ALREADY = { status: 422, body: { code: 'already_decided', message: 'Už vyřízeno.' } };
const ANSWERED = { status: 200, body: { proposal_id: 'p-1', status: 'answered' } };

const request = (id: string, appointmentId = 'a-1', options = ['confirm', 'propose', 'decline']): ProposalOf<'question'> => ({
  id,
  type: 'question',
  status: 'pending',
  payload: { kind: 'appointment_request', appointment_id: appointmentId, version: 3 },
  answer_options: options.map((option) => ({ option })),
  free_text_field: 'text',
  requires_signature: false,
  appointments: [],
  created_at: '2026-11-01T09:00:00Z',
  room_id: null,
  turn_id: null,
});

/** Otázka o témže termínu, která ho nepotvrzuje (nový čas od Báry). */
const otherTime: ProposalOf<'question'> = {
  ...request('p-time'),
  payload: { kind: 'appointment_time', appointment_id: 'a-1', version: 3, parts: [{ starts_at: '2026-11-04T09:00:00+01:00', ends_at: '2026-11-04T10:00:00+01:00' }] , held_parts: waitingAppointment.parts },
  answer_options: [{ option: 'confirm' }],
};

type Reply = { status: number; body?: unknown } | 'network';

/** Co server právě drží: termín, otevřené karty a jak odpoví na rozhodnutí. */
type World = { appointment: AppointmentData; cards: OpenProposal[]; answer: (request: Recorded) => Reply | Promise<Reply> };

const pass = (ms = 20) => act(async () => void (await vi.advanceTimersByTimeAsync(ms)));

async function open(world: World) {
  const { server, services } = fakeServices((sent) => {
    if (sent.path === '/me') return { status: 200, body: me };
    if (sent.path === PROPOSALS) return { status: 200, body: { proposals: world.cards } };
    if (sent.method === 'POST' && sent.path.startsWith(PROPOSALS)) return world.answer(sent);

    return { status: 200, body: world.appointment };
  });
  provideServices(services);
  await services.session.signedIn('t-1');
  const client = createQueryClient();
  const screen = await renderNative(
    <QueryClientProvider client={client}>
      <CalendarDetailScreen companyId={COMPANY} kind="appointment" params={{ id: 'a-1' }} />
    </QueryClientProvider>,
  );
  await pass();

  const answers = () => server.requests.filter(({ method }) => method === 'POST');
  const reads = () => server.requests.filter(({ path }) => path.includes('/calendar/appointments/')).length;

  const listInvalidated = () => client.getQueryState(proposalsKey(me.id, COMPANY))?.isInvalidated;

  return { screen, answers, reads, listInvalidated, lists: () => server.requests.filter(({ path }) => path === PROPOSALS).length };
}

const world = (changes: Partial<World> = {}): World => ({ appointment: waitingAppointment, cards: [request('p-1')], answer: () => ANSWERED, ...changes });
const names = (screen: TestInstance) => touchableOf(screen).filter(({ props }) => props.accessibilityRole === 'button').map(({ props }) => props.accessibilityLabel);
const look = (screen: TestInstance, label: string) => Object.assign({}, ...[buttonNamed(screen, label)?.props.style].flat(Infinity)) as object;
const press = async (screen: TestInstance) => {
  await tap(buttonNamed(screen, CONFIRM));
  await pass();
};

it('potvrzení odešle možnost karty tak, jak přišla, a detail ukáže „potvrzeno“, jakmile ho server provede', async () => {
  const state = world({
    answer: () => {
      state.cards = [];

      return ANSWERED;
    },
  });
  const { screen, answers, lists } = await open(state);
  expect(names(screen)).toEqual(expect.arrayContaining([CONFIRM, 'Navigovat', 'Zavolat']));
  expect(names(screen).indexOf(CONFIRM)).toBeLessThan(names(screen).indexOf('Navigovat'));
  expect(textsOf(screen)).toContain('Nebo řekni Báře, co jí má napsat.');
  const listed = lists();

  await press(screen);

  expect(answers().map(({ path, body }) => [path, body])).toEqual([[`${PROPOSALS}/p-1/answer`, { answer: { option: 'confirm' } }]]);
  // Výpis je společný s rozhovorem: obnovený z něj kartu složí do stopy.
  expect(lists()).toBeGreaterThan(listed);
  // Příkaz běží na serveru na pozadí: tlačítko pracuje a druhé ťuknutí nic nepošle.
  expect(buttonNamed(screen, CONFIRM)?.props.accessibilityState).toMatchObject({ busy: true, disabled: true });
  await press(screen);
  expect(answers()).toHaveLength(1);

  state.appointment = { ...agreedAppointment, proposed_by: 'customer' };
  await pass(1_100);

  expect(textsOf(screen)).toContain('potvrzeno');
  expect(buttonNamed(screen, CONFIRM)).toBeUndefined();
  expect(nativeSystem.announcements).toContain('potvrzeno');
  expect(nativeSystem.navigations).toEqual([]);
});

it('ťuknuté tlačítko pracuje v klidovém vzhledu, jiné rozhodnutí je zatím vypnuté', async () => {
  const registry = appointmentDecisions as AppointmentDecision[];
  registry.push({ option: 'decline', label: 'Odmítnout', hint: '', icon: 'close', variant: 'primary' });
  try {
    const { screen, answers } = await open(world());
    await press(screen);

    expect(look(screen, CONFIRM)).toMatchObject({ backgroundColor: colors.fill.ink });
    expect(look(screen, 'Odmítnout')).toMatchObject({ backgroundColor: colors.disabled.fill });
    expect(buttonNamed(screen, 'Odmítnout')?.props.accessibilityState).toMatchObject({ disabled: true });
    expect(answers()).toHaveLength(1);
  } finally {
    registry.pop();
  }
});

it('ID termínu na kartě velkými písmeny je tentýž termín', async () => {
  const { screen } = await open(world({ cards: [request('p-1', 'A-1')] }));

  expect(buttonNamed(screen, CONFIRM)).toBeDefined();
});

it('otevření už domluveného termínu čtečce žádný výsledek neohlásí', async () => {
  await open(world({ appointment: agreedAppointment, cards: [] }));

  expect(nativeSystem.announcements).not.toContain('potvrzeno');
});

it.each([
  ['žádná karta nečeká', world({ cards: [] })],
  ['čeká karta jiného termínu', world({ cards: [request('p-2', 'a-2')] })],
  ['čeká jiná otázka o témže termínu', world({ cards: [otherTime] })],
  ['karta potvrzení nenabízí', world({ cards: [request('p-1', 'a-1', ['propose', 'decline'])] })],
  ['termín už je domluvený', world({ appointment: agreedAppointment })],
  ['termín čeká na zákazníka', world({ appointment: { ...waitingAppointment, state: 'awaiting_customer' } })],
  ['termín je zrušený', world({ appointment: { ...waitingAppointment, state: 'cancelled' } })],
])('%s: „Potvrdit termín“ v detailu není', async (_case, state) => {
  const { screen } = await open(state);

  expect(buttonNamed(screen, CONFIRM)).toBeUndefined();
  expect(textsOf(screen)).not.toContain('Nebo řekni Báře, co jí má napsat.');
});

it('po výpadku sítě řekne proč a další ťuknutí pošle tutéž akci se stejným klíčem', async () => {
  const replies: Reply[] = ['network', ANSWERED];
  const { screen, answers } = await open(world({ answer: () => replies.shift() ?? 'network' }));

  await press(screen);
  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(buttonNamed(screen, CONFIRM)?.props.accessibilityState).toMatchObject({ disabled: false });

  await press(screen);
  const keys = answers().map(({ headers }) => headers.get(IDEMPOTENCY_HEADER));
  expect(keys).toHaveLength(2);
  expect(keys[0]).toBe(keys[1]);
  expect(textsOf(screen)).not.toContain(networkFailure.message);
});

it('nahrazená karta: detail to řekne a další ťuknutí odpoví na novou kartu s novým klíčem', async () => {
  const state = world({
    answer: ({ path }) => {
      if (path.includes('p-2')) return ANSWERED;
      state.cards = [request('p-2')];

      return { ...ALREADY, body: { ...ALREADY.body, successor_id: 'p-2' } };
    },
  });
  const { screen, answers } = await open(state);

  await press(screen);
  expect(textsOf(screen)).toContain('Staženo, nahrazeno novější verzí.');

  await press(screen);
  expect(answers().map(({ path }) => path)).toEqual([`${PROPOSALS}/p-1/answer`, `${PROPOSALS}/p-2/answer`]);
  expect(answers()[0]?.headers.get(IDEMPOTENCY_HEADER)).not.toBe(answers()[1]?.headers.get(IDEMPOTENCY_HEADER));
});

it('po výpadku přišla místo karty nová: ťuknutí je nová akce, klíč té staré nenese', async () => {
  const state = world({
    answer: ({ path }) => {
      if (path.includes('p-2')) return ANSWERED;
      state.cards = [request('p-2')];

      return 'network';
    },
  });
  const { screen, answers } = await open(state);

  await press(screen);
  await press(screen);

  expect(answers().map(({ path }) => path)).toEqual([`${PROPOSALS}/p-1/answer`, `${PROPOSALS}/p-2/answer`]);
  expect(answers()[0]?.headers.get(IDEMPOTENCY_HEADER)).not.toBe(answers()[1]?.headers.get(IDEMPOTENCY_HEADER));
});

it('kartu mezitím vyřídil jiný telefon: detail se přečte znovu a ukáže nový stav', async () => {
  const state = world({
    answer: () => {
      state.cards = [];
      state.appointment = { ...waitingAppointment, state: 'cancelled' };

      return ALREADY;
    },
  });
  const { screen } = await open(state);

  await press(screen);
  await pass(1_100);

  expect(textsOf(screen)).toContain('zrušeno');
  expect(buttonNamed(screen, CONFIRM)).toBeUndefined();
});

/** Zákazník termín v portálu přesunul: totéž ID, nový čas, dál čeká na řemeslníka. */
const moved: AppointmentData = { ...waitingAppointment, parts: [{ starts_at: '2026-11-05T08:00:00+01:00', ends_at: '2026-11-05T09:00:00+01:00' }] };

it.each([
  ['zákazník termín v portálu přesunul', moved, 'čt 5. 11.'],
  ['jinde mezitím odpověděl „Jiný čas“', waitingAppointment, 'út 3. 11.'],
])('%s a termín čeká dál: detail hned řekne, že potvrzení neprošlo, a termín přečte jednou znovu', async (_case, appointment, day) => {
  const state = world({
    answer: () => {
      state.cards = [];
      state.appointment = appointment;

      return ALREADY;
    },
  });
  const { screen, reads } = await open(state);
  const before = reads();

  await press(screen);
  expect(textsOf(screen)).toContain(REJECTED);
  expect(nativeSystem.announcements).toContain(REJECTED);
  expect(textsOf(screen).join(' ')).toContain(day);
  expect(textsOf(screen)).toContain('návrh · čeká na tebe');
  expect(buttonNamed(screen, CONFIRM)).toBeUndefined();

  await pass(16_000);
  expect(reads()).toBe(before + 1);
  expect(textsOf(screen)).toContain(REJECTED);
  expect(textsOf(screen)).not.toContain(LATE);
});

it('jiné odmítnutí serveru: detail hned řekne jeho důvod, i když karta zmizela', async () => {
  const state = world({
    answer: () => {
      state.cards = [];

      return { status: 422, body: { code: 'invalid_answer', message: 'Tuhle odpověď návrh nezná.' } };
    },
  });
  const { screen } = await open(state);

  await press(screen);
  expect(textsOf(screen)).toContain('Tuhle odpověď návrh nezná.');
  expect(buttonNamed(screen, CONFIRM)).toBeUndefined();
});

it('po odpovědi přišla o termínu nová žádost: tlačítko na nic nečeká a odpoví na ni', async () => {
  const state = world({
    answer: () => {
      state.cards = [request('p-2')];

      return ANSWERED;
    },
  });
  const { screen, answers } = await open(state);

  await press(screen);
  expect(buttonNamed(screen, CONFIRM)?.props.accessibilityState).toMatchObject({ busy: false, disabled: false });
  await press(screen);
  expect(answers().map(({ path }) => path)).toEqual([`${PROPOSALS}/p-1/answer`, `${PROPOSALS}/p-2/answer`]);
});

it('výpadek, po kterém karta zmizela: odpověď mohla dorazit, detail na výsledek počká', async () => {
  const state = world({
    answer: () => {
      state.cards = [];

      return 'network';
    },
  });
  const { screen } = await open(state);

  await press(screen);
  expect(buttonNamed(screen, CONFIRM)?.props.accessibilityState).toMatchObject({ busy: true });

  state.appointment = { ...agreedAppointment, proposed_by: 'customer' };
  await pass(1_100);
  expect(textsOf(screen)).toContain('potvrzeno');
});

it('termín se ani po chvíli nezměnil: detail přestane číst a řekne, kde to řemeslník uvidí', async () => {
  const state = world({
    answer: () => {
      state.cards = [];

      return ANSWERED;
    },
  });
  const { screen, reads } = await open(state);

  await press(screen);
  await pass(15_500);
  expect(textsOf(screen)).toContain(LATE);
  expect(nativeSystem.announcements).toContain(LATE);
  expect(buttonNamed(screen, CONFIRM)).toBeUndefined();

  const before = reads();
  await pass(10_000);
  expect(reads()).toBe(before);
});

it('bez signálu je tlačítko neaktivní, čtečka řekne proč a nic se neodešle; po připojení jde potvrdit', async () => {
  const { screen, answers } = await open(world());
  await act(async () => onlineManager.setOnline(false));

  expect(buttonNamed(screen, CONFIRM)?.props).toMatchObject({ accessibilityHint: offlineMessage, accessibilityState: { disabled: true } });
  await press(screen);
  expect(answers()).toEqual([]);

  await act(async () => onlineManager.setOnline(true));
  await press(screen);
  expect(answers()).toHaveLength(1);
});

it('zavření detailu během odesílání odpověď nezruší a karta v rozhovoru se načte znovu', async () => {
  let release: (reply: Reply) => void = () => undefined;
  const { screen, answers, listInvalidated } = await open(world({ answer: () => new Promise<Reply>((resolve) => (release = resolve)) }));
  await press(screen);
  expect(listInvalidated()).toBe(false);

  await unmountAll();
  release(ANSWERED);
  await pass();

  expect(answers()).toHaveLength(1);
  expect(listInvalidated()).toBe(true);
});
