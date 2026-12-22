import { onlineManager } from '@tanstack/react-query';
import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { expect, it, vi } from 'vitest';
import { IDEMPOTENCY_HEADER } from '@/api/idempotency/idempotencyMiddleware';
import { networkFailure } from '@/api/rejection';
import { offlineMessage } from '@/connectivity/offlineTexts';
import type { ProposalOf } from '@/conversation/proposals/proposalModule';
import { nativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, textsOf, unmountAll } from '@/testSupport/renderNative';
import { colors } from '@/ui/theme';
import type { AppointmentData } from '../appointmentContent';
import { agreedAppointment, waitingAppointment } from '../appointmentFixtures';
import { ALREADY, ANSWERED, CONFIRM, names, open, OTHER, pass, press, PROPOSALS, request, setUpDecisions, world, type Reply } from './decisionsHarness';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* „Potvrdit termín“ (#607) v detailu kalendáře a co mají obě rozhodnutí společné: odpověď na kartu žádosti o termín, stejná jako ťuknutí v rozhovoru. */

setUpDecisions();

const LATE = 'Potvrzení se tu zatím neukázalo. Jak to dopadlo, uvidíš v rozhovoru.';
const REJECTED = 'Potvrzení neprošlo: žádost o termín už je vyřízená nebo stažená. Jak to je teď, uvidíš v rozhovoru.';
const OTHER_UNSEEN = 'Prosba o jiný čas možná odešla, jisté to není. Jak to je teď, uvidíš v rozhovoru.';

/** Otázka o témže termínu, která ho nepotvrzuje (nový čas od Báry). */
const otherTime: ProposalOf<'question'> = {
  ...request('p-time'),
  payload: { kind: 'appointment_time', appointment_id: 'a-1', version: 3, parts: [{ starts_at: '2026-11-04T09:00:00+01:00', ends_at: '2026-11-04T10:00:00+01:00' }] , held_parts: waitingAppointment.parts },
  answer_options: [{ option: 'confirm' }],
};

const look = (screen: TestInstance, label: string) => Object.assign({}, ...[buttonNamed(screen, label)?.props.style].flat(Infinity)) as object;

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
  expect(textsOf(screen)).toContain('Nebo řekni Báře, co má zákazníkovi napsat.');
  const listed = lists();

  await press(screen);

  expect(answers().map(({ path, body }) => [path, body])).toEqual([[`${PROPOSALS}/p-1/answer`, { answer: { option: 'confirm' } }]]);
  // Výpis je společný s rozhovorem: obnovený z něj kartu složí do stopy.
  expect(lists()).toBeGreaterThan(listed);
  // Příkaz běží na serveru na pozadí: tlačítko pracuje a druhé ťuknutí nic nepošle.
  expect(buttonNamed(screen, CONFIRM)?.props.accessibilityState).toMatchObject({ busy: true, disabled: true });
  // „Jiný čas“ zůstává na místě, i když karta z výpisu už zmizela, a taky nic nepošle.
  expect(buttonNamed(screen, OTHER)?.props.accessibilityState).toMatchObject({ busy: false, disabled: true });
  await press(screen);
  await press(screen, OTHER);
  expect(answers()).toHaveLength(1);

  state.appointment = { ...agreedAppointment, proposed_by: 'customer' };
  await pass(1_100);

  expect(textsOf(screen)).toContain('potvrzeno');
  expect(buttonNamed(screen, CONFIRM)).toBeUndefined();
  expect(nativeSystem.announcements).toContain('potvrzeno');
  expect(nativeSystem.navigations).toEqual([]);
});

it('ťuknuté tlačítko pracuje v klidovém vzhledu, jiné rozhodnutí je zatím vypnuté', async () => {
  const { screen } = await open(world());
  await press(screen);

  expect(look(screen, CONFIRM)).toMatchObject({ backgroundColor: colors.fill.ink });
  expect(look(screen, OTHER)).toMatchObject({ borderColor: colors.disabled.line });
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
  ['termín už je domluvený', world({ appointment: agreedAppointment })],
  ['termín čeká na zákazníka', world({ appointment: { ...waitingAppointment, state: 'awaiting_customer' } })],
  ['termín je zrušený', world({ appointment: { ...waitingAppointment, state: 'cancelled' } })],
])('%s: rozhodnutí v detailu nejsou', async (_case, state) => {
  const { screen } = await open(state);

  expect(buttonNamed(screen, CONFIRM)).toBeUndefined();
  expect(buttonNamed(screen, OTHER)).toBeUndefined();
  expect(textsOf(screen)).not.toContain('Nebo řekni Báře, co má zákazníkovi napsat.');
});

it.each([
  [OTHER, CONFIRM, ['propose', 'decline']],
  [CONFIRM, OTHER, ['confirm', 'decline']],
])('karta nabízí jen „%s“: „%s“ v detailu není', async (offered, missing, options) => {
  const { screen } = await open(world({ cards: [request('p-1', 'a-1', options)] }));

  expect(buttonNamed(screen, offered)).toBeDefined();
  expect(buttonNamed(screen, missing)).toBeUndefined();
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

  for (const label of [CONFIRM, OTHER]) expect(buttonNamed(screen, label)?.props).toMatchObject({ accessibilityHint: offlineMessage, accessibilityState: { disabled: true } });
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

it('potvrzení neprojde až po ručním zavření detailu: čtečka to řekne', async () => {
  let release: (reply: Reply) => void = () => undefined;
  const { screen } = await open(world({ answer: () => new Promise<Reply>((resolve) => (release = resolve)) }));
  await press(screen);

  await unmountAll();
  release(ALREADY);
  await pass();

  expect(nativeSystem.queuedAnnouncements).toEqual([REJECTED]);
});

it.each([
  [CONFIRM, OTHER, 'confirm', LATE],
  [OTHER, CONFIRM, 'propose', OTHER_UNSEEN],
])('„%s“ a hned vedle „%s“ dřív, než se tlačítka vypnou: platí první volba a věta mluví o ní', async (first, second, option, sentence) => {
  let release: (reply: Reply) => void = () => undefined;
  const state = world({ answer: () => new Promise<Reply>((resolve) => (release = resolve)) });
  const { screen, answers } = await open(state);
  const [tapFirst, tapSecond] = [first, second].map((label) => buttonNamed(screen, label)?.props.onPress as () => void);

  await act(async () => {
    tapFirst?.();
    tapSecond?.();
  });
  await pass();

  expect(answers().map(({ body }) => body)).toEqual([{ answer: { option } }]);
  expect(buttonNamed(screen, first)?.props.accessibilityState).toMatchObject({ busy: true });
  expect(buttonNamed(screen, second)?.props.accessibilityState).toMatchObject({ busy: false, disabled: true });

  state.cards = [];
  release('network');
  await pass(16_000);
  expect(textsOf(screen)).toContain(sentence);
});

it('po výpadku a druhém ťuknutí vedle nese opakování první volby stejný klíč', async () => {
  const { screen, answers } = await open(world({ answer: () => 'network' }));
  const [confirm, other] = [CONFIRM, OTHER].map((label) => buttonNamed(screen, label)?.props.onPress as () => void);

  await act(async () => {
    confirm?.();
    other?.();
  });
  await pass();
  await press(screen);

  const keys = answers().map(({ headers }) => headers.get(IDEMPOTENCY_HEADER));
  expect(keys).toHaveLength(2);
  expect(keys[0]).toBe(keys[1]);
});
