import type { TestInstance } from 'test-renderer';
import { expect, it, vi } from 'vitest';
import { IDEMPOTENCY_HEADER } from '@/api/idempotency/idempotencyMiddleware';
import { networkFailure } from '@/api/rejection';
import { nativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, textsOf, unmountAll } from '@/testSupport/renderNative';
import { stripKinds } from '@/ui/status/strip/stripKinds';
import { agreedAppointment } from '../../appointmentFixtures';
import { ALREADY, ANSWERED, CONFIRM, names, open, OTHER, pass, press, PROPOSALS, request, setUpDecisions, world, type Reply } from '../decisionsHarness';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* „Jiný čas“ (#608) v detailu kalendáře: odpověď se předá Báře, detail zůstane otevřený a řekne to. */

setUpDecisions();

const HANDED_OVER = 'Předáno Báře. Jiný čas ti dá v rozhovoru k potvrzení.';
const UNSEEN = 'Prosba o jiný čas možná odešla, jisté to není. Jak to je teď, uvidíš v rozhovoru.';
const REJECTED = 'Prosba o jiný čas neprošla: žádost o termín už je vyřízená nebo stažená. Jak to je teď, uvidíš v rozhovoru.';

const iconsOf = (screen: TestInstance) => byType(screen, 'Icon').map(({ props }) => props.name);

it('„Jiný čas“ odešle možnost karty, detail zůstane otevřený a místo tlačítek klidně řekne, že pokračuje Bára', async () => {
  let release: (reply: Reply) => void = () => undefined;
  const state = world({ answer: () => new Promise<Reply>((resolve) => (release = resolve)) });
  const { screen, answers, lists, reads } = await open(state);
  expect(names(screen).indexOf(OTHER)).toBe(names(screen).indexOf(CONFIRM) + 1);
  const listed = lists();

  await press(screen, OTHER);

  // Dokud odpověď neodešla, detail zůstává a nejde ťuknout ani na potvrzení.
  expect(nativeSystem.navigations).toEqual([]);
  expect(buttonNamed(screen, OTHER)?.props.accessibilityState).toMatchObject({ busy: true, disabled: true });
  expect(buttonNamed(screen, CONFIRM)?.props.accessibilityState).toMatchObject({ busy: false, disabled: true });
  await press(screen, OTHER);
  await press(screen, CONFIRM);
  expect(answers().map(({ path, body }) => [path, body])).toEqual([[`${PROPOSALS}/p-1/answer`, { answer: { option: 'propose' } }]]);

  state.cards = [];
  release(ANSWERED);
  await pass();

  expect(lists()).toBeGreaterThan(listed);
  const read = reads();
  // I po době, po které by detail vzdal čekání na potvrzení: termín se nemění, není na co čekat.
  await pass(16_000);
  expect(textsOf(screen)).toContain(HANDED_OVER);
  expect(iconsOf(screen)).not.toContain(stripKinds.warning.icon);
  expect(nativeSystem.announcements).toEqual([HANDED_OVER]);
  expect(buttonNamed(screen, OTHER)).toBeUndefined();
  expect(buttonNamed(screen, CONFIRM)).toBeUndefined();
  expect(names(screen)).toEqual(expect.arrayContaining(['Navigovat', 'Zavolat']));
  expect(textsOf(screen)).toContain('návrh · čeká na tebe');
  expect(reads()).toBe(read);
  expect(nativeSystem.navigations).toEqual([]);
});

it('po předání zůstala stará karta ještě ve výpisu: znovu ťuknout nejde; na novou žádost ano', async () => {
  const state = world();
  const { screen, refreshCards } = await open(state);

  await press(screen, OTHER);
  expect(textsOf(screen)).toContain(HANDED_OVER);
  expect(buttonNamed(screen, OTHER)).toBeUndefined();
  expect(buttonNamed(screen, CONFIRM)).toBeUndefined();

  state.cards = [request('p-2')];
  await refreshCards();
  expect(textsOf(screen)).not.toContain(HANDED_OVER);
  expect(buttonNamed(screen, OTHER)?.props.accessibilityState).toMatchObject({ busy: false, disabled: false });
});

it('„Jiný čas“ po výpadku sítě: detail zůstane otevřený, řekne proč a opakování nese stejný klíč', async () => {
  const replies: Reply[] = ['network', ANSWERED];
  const { screen, answers } = await open(world({ answer: () => replies.shift() ?? 'network' }));

  await press(screen, OTHER);
  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(nativeSystem.navigations).toEqual([]);
  expect(nativeSystem.announcements).not.toContain(HANDED_OVER);

  await press(screen, OTHER);
  const keys = answers().map(({ headers }) => headers.get(IDEMPOTENCY_HEADER));
  expect(keys).toHaveLength(2);
  expect(keys[0]).toBe(keys[1]);
  expect(textsOf(screen)).toContain(HANDED_OVER);
  expect(textsOf(screen)).not.toContain(networkFailure.message);
});

it('po výpadku u „Jiný čas“ řemeslník radši potvrdí: je to nová akce s novým klíčem', async () => {
  const { screen, answers } = await open(world({ answer: () => 'network' }));

  await press(screen, OTHER);
  await press(screen, CONFIRM);

  expect(answers().map(({ body }) => body)).toEqual([{ answer: { option: 'propose' } }, { answer: { option: 'confirm' } }]);
  expect(answers()[0]?.headers.get(IDEMPOTENCY_HEADER)).not.toBe(answers()[1]?.headers.get(IDEMPOTENCY_HEADER));
});

it('„Jiný čas“ na kartu, kterou mezitím potvrdil jiný telefon: detail zůstane a ukáže nový stav', async () => {
  const state = world({
    answer: () => {
      state.cards = [];
      state.appointment = { ...agreedAppointment, proposed_by: 'customer' };

      return ALREADY;
    },
  });
  const { screen } = await open(state);

  await press(screen, OTHER);
  await pass(1_100);

  expect(nativeSystem.navigations).toEqual([]);
  expect(nativeSystem.announcements).not.toContain(HANDED_OVER);
  expect(textsOf(screen)).toContain('potvrzeno');
});

it.each<[string, Reply, string]>([
  ['kartu mezitím vyřídil někdo jiný', ALREADY, REJECTED],
  ['po výpadku karta zmizela, odpověď mohla dorazit', 'network', UNSEEN],
  ['po chybě serveru karta zmizela, odpověď mohla projít', { status: 500, body: { message: 'Server Error' } }, UNSEEN],
])('„Jiný čas“, %s a termín čeká dál: detail to hned řekne, zůstane a na termín nečeká', async (_case, reply, sentence) => {
  const state = world({
    answer: () => {
      state.cards = [];

      return reply;
    },
  });
  const { screen, reads } = await open(state);
  const before = reads();

  await press(screen, OTHER);

  expect(textsOf(screen)).toContain(sentence);
  expect(iconsOf(screen)).toContain(stripKinds.warning.icon);
  // Jednou: otevřený detail větu ukáže a ohlásí proužek.
  expect(nativeSystem.announcements.filter((said) => said === sentence)).toHaveLength(1);
  expect(buttonNamed(screen, OTHER)).toBeUndefined();
  await pass(16_000);
  expect(reads()).toBe(before + 1);
  expect(textsOf(screen)).toContain(sentence);
  expect(nativeSystem.navigations).toEqual([]);
});

it('„Jiný čas“ odešel až po ručním zavření detailu: čtečka to řekne a nic dalšího se nezavírá', async () => {
  let release: (reply: Reply) => void = () => undefined;
  const { screen } = await open(world({ answer: () => new Promise<Reply>((resolve) => (release = resolve)) }));
  await press(screen, OTHER);

  await unmountAll();
  release(ANSWERED);
  await pass();

  expect(nativeSystem.navigations).toEqual([]);
  expect(nativeSystem.announcements).toContain(HANDED_OVER);
});

it.each<[string, Reply, string]>([
  ['výpadek sítě', 'network', UNSEEN],
  ['chyba serveru', { status: 500, body: { message: 'Server Error' } }, UNSEEN],
  ['karta mezitím vyřízená', ALREADY, REJECTED],
])('„Jiný čas“, %s až po ručním zavření detailu: čtečka to řekne a karty se načtou znovu', async (_case, reply, sentence) => {
  let release: (reply: Reply) => void = () => undefined;
  const { screen, listInvalidated } = await open(world({ answer: () => new Promise<Reply>((resolve) => (release = resolve)) }));
  await press(screen, OTHER);

  await unmountAll();
  release(reply);
  await pass();

  expect(nativeSystem.queuedAnnouncements).toEqual([sentence]);
  expect(nativeSystem.navigations).toEqual([]);
  expect(listInvalidated()).toBe(true);
});
