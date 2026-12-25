import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { open, page, PROPOSALS_PATH, requests, settle } from '@/testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import type { ConversationDay } from './conversationSource';
import { proposalTexts } from './proposals/proposalTexts';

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

/** Jak den popíše otázku, kterou server už vyřídil s danou volbou. */
const decidedWith = (option: string): ConversationDay['decided_proposals'] => [
  { proposal_id: 'p-limit', answer: { option }, answered_via: 'card', outcome: 'answered', document_id: null, document_kind: null, document_number: null },
];

/** Rozhovor nad serverem s výpisem `shown()` a dnem s vyřízenými `decided`; odpovědi na zápisy po řadě z `replies`, pak úspěch. */
function conversation(shown: () => unknown[], replies: readonly Reply[] = [], decided: ConversationDay['decided_proposals'] = []) {
  const queue = [...replies];

  return open(
    (request) => (request.method === 'POST' ? (queue.shift() ?? answered) : { status: 200, body: page([], { changes: null, decided_proposals: decided }) }),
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
])('po výpadku a změně volby ukáže stopa volbu %s, kterou server uložil', async (option, firstChoice, changedChoice) => {
  const { screen, server } = await conversation(() => [limit], ['network', decidedElsewhere], decidedWith(option));

  await press(screen, firstChoice);
  await press(screen, changedChoice);

  const [first, second] = keysOf(server);
  expect(second).not.toBe(first);
  expect(textsOf(screen)).toContain(`Tvoje odpověď: ${firstChoice}`);
  expect(textsOf(screen)).not.toContain(`Tvoje odpověď: ${changedChoice}`);
  expect(textsOf(screen)).not.toContain('Už vyřízeno.');
  expect(buttonNamed(screen, firstChoice)).toBeUndefined();
  expect(buttonNamed(screen, changedChoice)).toBeUndefined();
});

it.each([
  ['jen odpověď bez volby i slov', [{ ...decidedWith('send_anyway')[0]!, answer: {} }]],
  ['nic', []],
])('když den o kartě řekne %s, stopa říká jen „Už vyřízeno.“', async (_, decided) => {
  const { screen } = await conversation(() => [limit], [decidedElsewhere], decided);

  await press(screen, 'Poslat i tak');

  expect(textsOf(screen)).toContain('Už vyřízeno.');
  expect(buttonNamed(screen, 'Poslat i tak')).toBeUndefined();
});

it('nahrazená otázka řekne, že ji nahradila novější, i když den nese volbu', async () => {
  const replaced = { ...decidedElsewhere, body: { ...decidedElsewhere.body, successor_id: 'p-new' } };
  const { screen } = await conversation(() => [limit], [replaced], decidedWith('send_anyway'));

  await press(screen, 'Poslat i tak');

  expect(textsOf(screen)).toContain(proposalTexts.replaced);
  expect(textsOf(screen)).not.toContain('Tvoje odpověď: Poslat i tak');
});

it('když se den po odmítnutí nepodaří načíst, karta nic netvrdí a stopu doplní další obnova výpisu', async () => {
  const world = { list: [limit] as unknown[], dayFails: false };
  const { screen, client } = await open(
    (request) => {
      if (request.method === 'POST') {
        Object.assign(world, { list: [], dayFails: true });

        return decidedElsewhere;
      }

      return world.dayFails ? { status: 500 } : { status: 200, body: page([], { changes: null, decided_proposals: decidedWith('send_anyway') }) };
    },
    () => ({ status: 200, body: { proposals: world.list } }),
  );

  await press(screen, 'Neposílat');

  expect(textsOf(screen)).toContain(SENTENCE);
  expect(textsOf(screen)).not.toContain('Už vyřízeno.');
  expect(textsOf(screen).some((text) => text.startsWith('Tvoje odpověď'))).toBe(false);
  expect(buttonNamed(screen, 'Neposílat')?.props.disabled).toBeFalsy();

  world.dayFails = false;
  await act(async () => client.invalidateQueries({ queryKey: ['proposals'] }));
  await settle();

  expect(textsOf(screen)).toContain('Tvoje odpověď: Poslat i tak');
  expect(buttonNamed(screen, 'Neposílat')).toBeUndefined();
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
