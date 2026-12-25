import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { open, page, PROPOSALS_PATH, requests, settle } from '@/testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, tap, textsOf, unmountAll } from '@/testSupport/renderNative';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const SENTENCE = 'Strop zpráv zákazníkovi (3 za den) byl 6. listopadu plný, další jsem neposlala. Poslat ji i tak?';
const ANSWER = `${PROPOSALS_PATH}/p-limit/answer`;

/** Otázka stropu tak, jak ji po #682 vrací výpis. */
const limit = {
  id: 'p-limit',
  type: 'question',
  status: 'pending',
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-06T09:00:00Z',
  room_id: 'r-1',
  turn_id: null,
  appointments: [],
  payload: { kind: 'initiated_limit', local_date: '2026-11-06', limit: 3, withdrawal: { message_id: 'm-1', attempt: 1 } },
  answer_options: [{ option: 'send_anyway' }, { option: 'do_not_send' }],
};

type Reply = { status: number; body?: unknown } | 'network';

const answered = { status: 200, body: { proposal_id: 'p-limit', status: 'answered' } };
const decidedElsewhere = { status: 422, body: { code: 'already_decided', message: 'Už vyřízeno.' } };

/** Rozhovor nad serverem s výpisem `shown()`; odpovědi na zápisy po řadě z `replies`, pak úspěch. */
function conversation(shown: () => unknown[], replies: readonly Reply[] = []) {
  const queue = [...replies];

  return open(
    (request) => (request.method === 'POST' ? (queue.shift() ?? answered) : { status: 200, body: page([], { changes: null }) }),
    () => ({ status: 200, body: { proposals: shown() } }),
  );
}

const press = async (screen: TestInstance, label: string) => {
  await tap(buttonNamed(screen, label));
  await settle();
};

const keysOf = (server: Parameters<typeof requests>[0]) => requests(server, 'POST', ANSWER).map(({ headers }) => headers.get('Idempotency-Key'));

it.each([
  ['Poslat i tak', 'send_anyway'],
  ['Neposílat', 'do_not_send'],
])('„%s“ odešle jednou možnost %s a po kartě zůstane stopa s tou volbou', async (label, option) => {
  let shown: unknown[] = [limit];
  const { screen, server } = await conversation(() => shown);
  expect(textsOf(screen)).toContain(SENTENCE);

  shown = [];
  await press(screen, label);

  expect(requests(server, 'POST', ANSWER).map(({ body }) => body)).toEqual([{ answer: { option } }]);
  expect(keysOf(server)[0]).toMatch(/^uuid-/);
  expect(textsOf(screen)).toContain(`Tvoje odpověď: ${label}`);
  expect(textsOf(screen)).not.toContain(SENTENCE);
  expect(buttonNamed(screen, 'Poslat i tak')).toBeUndefined();
  expect(buttonNamed(screen, 'Neposílat')).toBeUndefined();
  expect(nativeSystem.announcements).toContain(`Tvoje odpověď: ${label}`);
});

it('dvojité ťuknutí na „Poslat i tak“ odešle odpověď jen jednou', async () => {
  const { screen, server } = await conversation(() => [limit]);
  const button = buttonNamed(screen, 'Poslat i tak');

  await act(async () => {
    button?.props.onPress();
    button?.props.onPress();
  });
  await settle();

  expect(requests(server, 'POST', ANSWER)).toHaveLength(1);
});

it('po výpadku sítě karta zůstane a další ťuknutí nese stejný klíč, odpověď se nezdvojí', async () => {
  const { screen, server } = await conversation(() => [limit], ['network']);

  await press(screen, 'Poslat i tak');

  expect(buttonNamed(screen, 'Poslat i tak')?.props.disabled).toBeFalsy();
  expect(textsOf(screen)).not.toContain('Tvoje odpověď: Poslat i tak');

  await press(screen, 'Poslat i tak');

  const [first, second, ...others] = keysOf(server);
  expect(others).toEqual([]);
  expect(first).toMatch(/^uuid-/);
  expect(second).toBe(first);
  expect(requests(server, 'POST', ANSWER).map(({ body }) => body)).toEqual([{ answer: { option: 'send_anyway' } }, { answer: { option: 'send_anyway' } }]);
  expect(textsOf(screen)).toContain('Tvoje odpověď: Poslat i tak');
});

it.each([
  ['send_anyway', 'Poslat i tak', 'Neposílat'],
  ['do_not_send', 'Neposílat', 'Poslat i tak'],
])('po výpadku a změně volby ukáže původní rozhodnutí %s', async (option, firstChoice, changedChoice) => {
  const decided = { ...decidedElsewhere, body: { ...decidedElsewhere.body, decided_option: option } };
  const { screen, server } = await conversation(() => [limit], ['network', decided]);

  await press(screen, firstChoice);
  await press(screen, changedChoice);

  const keys = keysOf(server);
  expect(keys).toHaveLength(2);
  expect(keys[1]).not.toBe(keys[0]);
  expect(textsOf(screen)).toContain(`Platí volba: ${firstChoice}`);
  expect(textsOf(screen)).not.toContain(`Tvoje odpověď: ${changedChoice}`);
});

it('neznámý kód volby v odmítnutí nezobrazí jako odpověď', async () => {
  const decided = { ...decidedElsewhere, body: { ...decidedElsewhere.body, decided_option: 'unknown_choice' } };
  const { screen } = await conversation(() => [limit], [decided]);

  await press(screen, 'Poslat i tak');

  expect(textsOf(screen)).toContain('Už vyřízeno.');
});

it('kartu vyřízenou z jiného telefonu server odmítne a karta to řekne, ne že je poslané', async () => {
  const { screen } = await conversation(() => [limit], [decidedElsewhere]);

  await press(screen, 'Poslat i tak');

  expect(textsOf(screen)).toContain('Už vyřízeno.');
  expect(textsOf(screen)).not.toContain('Tvoje odpověď: Poslat i tak');
});

it('nová karta v otevřeném rozhovoru je pro čtečku otázka a jde na ni rovnou odpovědět', async () => {
  let shown: unknown[] = [];
  const { screen, socket } = await conversation(() => shown);

  shown = [limit];
  await act(async () => socket.emit({ type: 'proposal_raised' }));
  await settle();

  expect(nativeSystem.announcements).toContain('Mám na tebe otázku.');
  expect(buttonNamed(screen, 'Poslat i tak')?.props.accessibilityRole).toBe('button');
});
