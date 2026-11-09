import { onlineManager } from '@tanstack/react-query';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { RETRY_WINDOW_MS, SIGNAL_SETTLE_MS } from '@/api/interruptedWrites/interruptedWriteRetry';
import { networkFailure } from '@/api/rejection';
import { conversationTexts } from '@/conversation/conversationTexts';
import { entry, MESSAGES_PATH, open, page, PROPOSALS_PATH, requests } from '@/testSupport/conversationScreen';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, byType, tap, textsOf, unmountAll } from '@/testSupport/renderNative';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/** `disabled` lišty při každém vykreslení: jediné vypnutí bere poli focus a shazuje klávesnici. */
const barDisabled = vi.hoisted(() => [] as (boolean | undefined)[]);
vi.mock('@/ui/bar/AskBar', async (original) => {
  const actual = await original<typeof import('@/ui/bar/AskBar')>();

  return {
    AskBar: (props: Parameters<typeof actual.AskBar>[0]) => {
      barDisabled.push(props.disabled);

      return actual.AskBar(props);
    },
  };
});

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  vi.useRealTimers();
  await unmountAll();
  onlineManager.setOnline(true);
});

type Reply = { status: number; body?: unknown } | 'network';

const TEXT = 'Zavolej Horákové.';
/** Tělo požadavku se čte mimo řízený čas: skutečné kolo smyčky před posunem hodin i po něm. */
const yieldToRuntime = async () => {
  for (let round = 0; round < 6; round++) await act(async () => new Promise((resolve) => setImmediate(resolve)));
};
const flush = async (ms = 0) => {
  await yieldToRuntime();
  await act(async () => vi.advanceTimersByTimeAsync(ms));
  await yieldToRuntime();
};
const setOnline = async (online: boolean) => {
  await act(async () => onlineManager.setOnline(online));
  await flush();
};
const approval = {
  status: 'pending',
  free_text_field: null,
  requires_signature: false,
  created_at: '2026-11-06T09:00:00Z',
  room_id: null,
  turn_id: null,
  appointments: [],
  id: 'p-reply',
  type: 'approval',
  payload: { text: 'Poslat Novákovi odpověď?', command: { type: 'customer_reply', input: { reply: { text: 'Můžu v pátek v 8:00.', claims: [] } } } },
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
};
const today = { status: 200, body: page([entry(1, 'assistant', 'Dnešní věta.')], { changes: null }) };

/** Rozhovor nad serverem, jehož zápisy odpovídají ze seznamu; časovače jsou od otevření v rukou testu. */
async function conversation(replies: Reply[], proposals: unknown[] = []) {
  const opened = await open((request) => (request.method === 'GET' ? today : (replies.shift() ?? 'network')), () => ({ status: 200, body: { proposals } }), { retryInterruptedWrites: true });
  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] });

  return opened;
}

const send = async (screen: Awaited<ReturnType<typeof open>>['screen'], text: string) => {
  await act(async () => byType(screen, 'TextInput')[0]?.props.onChangeText(text));
  await tap(byLabel(screen, 'Odeslat'));
  await flush();
};
const input = (screen: Awaited<ReturnType<typeof open>>['screen']) => byType(screen, 'TextInput')[0]?.props.value;

const sendBar = (screen: Awaited<ReturnType<typeof open>>['screen']) => byLabel(screen, 'Odeslat');

it('zpráva Báře přerušená výpadkem zůstane vidět, odejde po připojení se stejným ID a pole se vyprázdní', async () => {
  const { screen, server } = await conversation(['network', { status: 200, body: entry(2, 'tradesman', TEXT) }]);
  await send(screen, TEXT);
  await setOnline(false);
  await flush(SIGNAL_SETTLE_MS + 5_000);

  expect(input(screen)).toBe(TEXT);
  expect(byType(screen, 'TextInput')[0]?.props.editable).toBe(false);
  expect(sendBar(screen)?.props.disabled).toBe(true);
  expect(textsOf(screen)).not.toContain(networkFailure.message);

  await setOnline(true);
  await flush();

  const puts = requests(server, 'PUT', MESSAGES_PATH);
  expect(puts).toHaveLength(2);
  expect(puts[1]?.path).toBe(puts[0]?.path);
  expect(input(screen)).toBe('');
});

it('když signál nepřijde včas, text se vrátí do pole a chyba se ukáže jako dnes', async () => {
  const { screen, server } = await conversation(['network']);
  await send(screen, TEXT);
  await setOnline(false);

  await flush(RETRY_WINDOW_MS);
  await flush();

  expect(requests(server, 'PUT', MESSAGES_PATH)).toHaveLength(1);
  expect(input(screen)).toBe(TEXT);
  expect(textsOf(screen)).toContain(networkFailure.message);
});

it('druhé odeslání téhož textu během opakování nic nepošle, řekne proč a text zůstane v poli', async () => {
  const { screen, server } = await conversation(['network', { status: 200, body: entry(2, 'tradesman', TEXT) }]);
  await send(screen, TEXT);
  await send(screen, TEXT);

  expect(textsOf(screen)).toContain(conversationTexts.stillSending);
  expect(byType(screen, 'TextInput')[0]?.props.editable).toBe(true);

  await act(async () => byType(screen, 'TextInput')[0]?.props.onSubmitEditing());
  await flush(SIGNAL_SETTLE_MS);
  await flush();

  const puts = requests(server, 'PUT', MESSAGES_PATH);
  expect(puts).toHaveLength(2);
  expect(new Set(puts.map(({ path }) => path)).size).toBe(1);
  expect(input(screen)).toBe(TEXT);
  expect(textsOf(screen)).not.toContain(conversationTexts.stillSending);
});

it('když se odesílání po opakování nepovede, hlášku o odesílání nahradí důvod', async () => {
  const { screen } = await conversation(['network']);
  await send(screen, TEXT);
  await send(screen, TEXT);

  await flush(SIGNAL_SETTLE_MS * 2 + 1_000);

  expect(textsOf(screen)).not.toContain(conversationTexts.stillSending);
  expect(textsOf(screen)).toContain(networkFailure.message);
});

it('během běžného odesílání zůstává pole aktivní a prázdné, psát jde dál', async () => {
  const { screen } = await conversation(['network']);

  await send(screen, TEXT);

  expect(input(screen)).toBe('');
  expect(byType(screen, 'TextInput')[0]?.props.editable).toBe(true);
});

it('bez signálu se zpráva nezařadí: text je hned zpátky v poli a po připojení nic neodejde', async () => {
  const { screen, server } = await conversation([{ status: 200, body: entry(2, 'tradesman', TEXT) }]);
  await setOnline(false);
  barDisabled.length = 0;
  const typed = `${TEXT}  `;

  await send(screen, typed);

  expect(barDisabled.some(Boolean)).toBe(false);
  // Beze změny i s mezerami: text z pole vůbec neodešel, jinak by se vrátil oříznutý.
  expect(input(screen)).toBe(typed);
  expect(byType(screen, 'TextInput')[0]?.props.editable).toBe(true);
  expect(textsOf(screen)).toContain(networkFailure.message);

  await setOnline(true);
  await flush(RETRY_WINDOW_MS);

  expect(requests(server, 'PUT', MESSAGES_PATH)).toHaveLength(0);
});

it('schválení přerušené výpadkem se po připojení dokončí se stejným klíčem a jednou', async () => {
  const ANSWER = `${PROPOSALS_PATH}/p-reply/answer`;
  const { screen, server } = await conversation(['network', { status: 200, body: { proposal_id: 'p-reply', status: 'answered' } }], [approval]);

  await tap(buttonNamed(screen, 'Schválit'));
  await flush();
  await setOnline(false);
  await flush(SIGNAL_SETTLE_MS + 5_000);

  expect(textsOf(screen)).not.toContain(networkFailure.message);

  await setOnline(true);
  await flush();

  const answers = requests(server, 'POST', ANSWER);
  expect(answers).toHaveLength(2);
  expect(answers[1]?.headers.get('Idempotency-Key')).toBe(answers[0]?.headers.get('Idempotency-Key'));
});
