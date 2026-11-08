import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { entry, open, page, settle } from '../testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem } from '../testSupport/nativeMock';
import { buttonNamed, tap, textsOf, unmountAll } from '../testSupport/renderNative';
import type { ConversationEntry } from './conversationSource';

vi.mock('react-native', async () => (await import('../testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('../testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('../testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('../testSupport/nativeMock')).routerMock);
vi.mock('../ui/icon/Icon', async () => (await import('../testSupport/nativeMock')).iconMock);
vi.mock('../services/ServicesContext', async () => (await import('../testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const approval = (id: string, text: string, createdAt = '2026-11-05T09:00:00Z') => ({
  id,
  type: 'approval',
  status: 'pending',
  free_text_field: null,
  requires_signature: false,
  created_at: createdAt,
  room_id: null,
  turn_id: null,
  appointments: [],
  payload: { text, command: { type: 'customer_reply', input: { reply: { text: `Odpověď ${id}`, claims: [] } } } },
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
});

const QUESTION = 'Poslat Novákovi odpověď?';
const TRACE = 'Tvoje odpověď: Schválit';
const YESTERDAY = 'Včera večer';
const TODAY = 'Dnes ráno';
const waiting = approval('p-a', QUESTION);

const reference = { ...entry(1, 'assistant', null), date: '2026-11-05', kind: 'proposal_ref', proposal_id: waiting.id } satisfies ConversationEntry;

type Reply = { status: number; body?: unknown };

/** Rozhovor s jednou dnešní zprávou a starší stránkou, kde je záznam návrhu nad zprávou z večera. */
async function conversation(shown: () => unknown[], today: () => string = () => '2026-11-06', write: () => Reply | Promise<Reply> = () => ({ status: 200, body: { proposal_id: waiting.id, status: 'answered' } })) {
  const { screen, client } = await open(
    (request) => {
      if (request.method === 'POST') return write();
      if (request.query.date) return { status: 200, body: page([reference, entry(2, 'tradesman', YESTERDAY)], { date: '2026-11-05', changes: null }) };

      return { status: 200, body: page([entry(3, 'tradesman', TODAY)], { date: today(), changes: null, previous_day: { date: '2026-11-05', line: 'Včera' } as never }) };
    },
    () => ({ status: 200, body: { proposals: shown() } }),
  );

  const refresh = async () => {
    await act(async () => void client.refetchQueries());
    await settle();
  };

  return { screen, refresh };
}

const loadOlder = async (screen: TestInstance) => {
  await act(async () => {
    screen
      .queryAll((node) => node.props.accessibilityRole === 'button' && typeof node.props.onPress === 'function')
      .find((node) => textsOf(node).includes('Včera'))
      ?.props.onPress();
  });
  await settle();
};

const press = async (screen: TestInstance, label: string) => {
  await tap(buttonNamed(screen, label));
  await settle();
};

const place = (screen: TestInstance, text: string) => textsOf(screen).indexOf(text);

it('dvě karty ze stejné sekundy se po ťuknutí neprohodí', async () => {
  const { screen } = await conversation(() => [approval('p-a', QUESTION, '2026-11-06T08:00:00Z'), approval('p-b', 'Druhý návrh?', '2026-11-06T08:00:00Z')]);

  expect(place(screen, QUESTION)).toBeLessThan(place(screen, 'Druhý návrh?'));

  await press(screen, 'Schválit');

  expect(place(screen, TRACE)).toBeGreaterThanOrEqual(0);
  expect(place(screen, TRACE)).toBeLessThan(place(screen, 'Druhý návrh?'));
});

it('čekající karta se záznamem ze starší stránky zůstane po načtení historie na začátku dneška', async () => {
  const { screen } = await conversation(() => [waiting]);

  await loadOlder(screen);

  expect(place(screen, YESTERDAY)).toBeGreaterThanOrEqual(0);
  expect(place(screen, YESTERDAY)).toBeLessThan(place(screen, QUESTION));
  expect(place(screen, QUESTION)).toBeLessThan(place(screen, TODAY));
});

it('karta vyřízená před načtením historie se po něm nepřesune', async () => {
  let shown: unknown[] = [waiting];
  const { screen, refresh } = await conversation(() => shown);

  await press(screen, 'Schválit');
  shown = [];
  await refresh();
  await loadOlder(screen);

  expect(place(screen, YESTERDAY)).toBeGreaterThanOrEqual(0);
  expect(place(screen, YESTERDAY)).toBeLessThan(place(screen, TRACE));
  expect(place(screen, TRACE)).toBeLessThan(place(screen, TODAY));
});

it('karta vyřízená po načtení historie zůstane, kde byla', async () => {
  let shown: unknown[] = [waiting];
  const { screen, refresh } = await conversation(() => shown);

  await loadOlder(screen);
  await press(screen, 'Schválit');
  shown = [];
  await refresh();

  expect(place(screen, YESTERDAY)).toBeLessThan(place(screen, TRACE));
  expect(place(screen, TRACE)).toBeLessThan(place(screen, TODAY));
});

it('změna dne vyřízenou kartu zahodí, čekající zůstane', async () => {
  let shown: unknown[] = [waiting, approval('p-b', 'Druhý návrh?')];
  let today = '2026-11-06';
  const { screen, refresh } = await conversation(
    () => shown,
    () => today,
  );

  await press(screen, 'Schválit');
  shown = [approval('p-b', 'Druhý návrh?')];
  await refresh();
  expect(textsOf(screen)).toContain(TRACE);

  today = '2026-11-07';
  await refresh();

  expect(textsOf(screen)).not.toContain(TRACE);
  expect(textsOf(screen)).toContain('Druhý návrh?');
});

it('karta, kterou seznam po změně dne ještě vrací, se nevrátí jako čekající a nic falešně neohlásí', async () => {
  let shown: unknown[] = [waiting];
  let today = '2026-11-06';
  const { screen, refresh } = await conversation(
    () => shown,
    () => today,
  );

  await press(screen, 'Schválit');
  today = '2026-11-07';
  await refresh();

  expect(textsOf(screen)).toContain(TRACE);

  shown = [];
  await refresh();

  expect(nativeSystem.announcements).not.toContain('Už vyřízeno.');
});

it('změna dne nezahodí kartu s rozběhlou odpovědí: když neprojde, je to na kartě vidět', async () => {
  let finish: (reply: Reply) => void = () => undefined;
  let shown: unknown[] = [waiting];
  let today = '2026-11-06';
  const { screen, refresh } = await conversation(
    () => shown,
    () => today,
    () => new Promise((resolve) => (finish = resolve)),
  );

  await press(screen, 'Schválit');
  shown = [];
  await refresh();
  today = '2026-11-07';
  await refresh();
  await act(async () => finish({ status: 503, body: { message: 'Probíhá údržba.' } }));
  await settle();

  expect(textsOf(screen)).toContain('Probíhá údržba.');
});

it('načtení dne se stejným datem vyřízenou kartu nezahodí', async () => {
  let shown: unknown[] = [waiting];
  const { screen, refresh } = await conversation(() => shown);

  await press(screen, 'Schválit');
  shown = [];
  await refresh();
  await refresh();

  expect(textsOf(screen)).toContain(TRACE);
});
