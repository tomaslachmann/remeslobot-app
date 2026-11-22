import { onlineManager } from '@tanstack/react-query';
import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { networkFailure } from '@/api/rejection';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { entry, MESSAGES_PATH, open, page, PROPOSALS_PATH, requests, settle, typeAndSend } from '@/testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, tap, textsOf, touchableOf, unmountAll } from '@/testSupport/renderNative';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  await unmountAll();
  onlineManager.setOnline(true);
});

const base = { status: 'pending', free_text_field: 'text', requires_signature: false, created_at: '2026-11-06T09:00:00Z', room_id: null, turn_id: null, appointments: [], type: 'question' };

const part = { starts_at: '2026-11-12T14:00:00+01:00', ends_at: '2026-11-12T14:30:00+01:00' };
const time = { ...base, id: 'p-time', payload: { kind: 'appointment_time', appointment_id: 'a-1', version: 4, parts: [part], held_parts: [part] }, answer_options: [{ option: 'confirm' }] };
const request = { ...base, id: 'p-request', created_at: '2026-11-06T08:00:00Z', payload: { kind: 'appointment_request', appointment_id: 'a-2', version: 3 }, answer_options: [{ option: 'confirm' }, { option: 'propose' }, { option: 'decline' }] };
const closed = { ...time, id: 'p-closed', free_text_field: null };

const ATTACH = 'Připne kartu k tvé odpovědi. Co napíšeš, bude patřit jí.';
const DETACH = 'Pustí kartu z tvé odpovědi.';
const ATTACHED = 'Odpovídáš na připnutou kartu.';
const OFFLINE = networkFailure.message;
const WORDS = 'Radši v pátek v osm ráno.';
const ANSWER = (id: string) => `${PROPOSALS_PATH}/${id}/answer`;

type Reply = { status: number; body?: unknown } | 'network';

const answered = { status: 200, body: { status: 'answered' } };

/** Rozhovor nad serverem s návrhy `shown()`; zápis obslouží `write`. */
const conversation = (shown: () => unknown[], write: (path: string) => Reply | Promise<Reply> = () => answered) =>
  open(
    (call) => {
      if (call.method === 'POST') return write(call.path);
      if (call.method === 'PUT') return { status: 200, body: entry(1, 'tradesman', WORDS) };

      return { status: 200, body: call.path.endsWith('/entries') ? { entries: [] } : page([], { changes: null }) };
    },
    () => ({ status: 200, body: { proposals: shown() } }),
  );

/** Rámy karet, které jdou ťuknutím připnout nebo pustit, v pořadí na obrazovce. */
const frames = (screen: TestInstance) => touchableOf(screen).filter((node) => node.props.accessibilityRole === 'button' && [ATTACH, DETACH].includes(node.props.accessibilityHint));

const pin = async (screen: TestInstance, index = 0) => {
  await tap(frames(screen)[index]);
  await settle();
};

const fieldText = (screen: TestInstance) => byType(screen, 'TextInput')[0]?.props.value;

it('ťuknutí na kartu ji připne k liště: čtečka to ohlásí, rám je vybraný a nad lištou je, na co odpovídáš', async () => {
  const { screen } = await conversation(() => [time]);
  expect(frames(screen)[0]?.props.accessibilityState).toMatchObject({ selected: false, disabled: false });
  expect(textsOf(screen)).not.toContain(ATTACHED);

  await pin(screen);

  expect(frames(screen)[0]?.props).toMatchObject({ accessibilityState: { selected: true, disabled: false }, accessibilityHint: DETACH });
  expect(textsOf(screen)).toContain(ATTACHED);
  expect(nativeSystem.announcements).toContain(ATTACHED);
  expect(buttonNamed(screen, 'Zrušit připnutí')?.props.accessibilityRole).toBe('button');
});

it('text z lišty odejde jako odpověď vlastními slovy na připnutou kartu, ne jako zpráva Báře', async () => {
  let shown: unknown[] = [time];
  const { screen, server } = await conversation(
    () => shown,
    () => {
      shown = [];

      return answered;
    },
  );

  await pin(screen);
  await typeAndSend(screen, WORDS);

  const [answer, ...others] = requests(server, 'POST', ANSWER('p-time'));
  expect(others).toEqual([]);
  expect(answer?.body).toEqual({ answer: { text: WORDS } });
  expect(answer?.headers.get('Idempotency-Key')).toMatch(/^uuid-/);
  expect(requests(server, 'PUT', MESSAGES_PATH)).toEqual([]);
  expect(textsOf(screen)).toContain(`Tvoje odpověď: ${WORDS}`);
  expect(textsOf(screen)).not.toContain(ATTACHED);
  expect(fieldText(screen)).toBe('');
});

it('vlastní slova u žádosti o termín jdou stejnou cestou a druhá karta zůstane netknutá', async () => {
  const { screen, server } = await conversation(() => [request, time]);

  await pin(screen, 0);
  await typeAndSend(screen, WORDS);

  expect(requests(server, 'POST', ANSWER('p-request')).map(({ body }) => body)).toEqual([{ answer: { text: WORDS } }]);
  expect(requests(server, 'POST', ANSWER('p-time'))).toEqual([]);
});

it('připnutá je vždy jen jedna karta: ťuknutí na druhou přepne, ťuknutí na tutéž pustí', async () => {
  const { screen } = await conversation(() => [request, time]);

  await pin(screen, 0);
  await pin(screen, 1);
  expect(frames(screen).map((frame) => frame.props.accessibilityState.selected)).toEqual([false, true]);

  await pin(screen, 1);
  expect(frames(screen).map((frame) => frame.props.accessibilityState.selected)).toEqual([false, false]);
  expect(textsOf(screen)).not.toContain(ATTACHED);
});

it('po zrušení připnutí jde text zase Báře jako zpráva a karta čeká dál', async () => {
  const { screen, server } = await conversation(() => [time]);

  await pin(screen);
  await tap(buttonNamed(screen, 'Zrušit připnutí'));
  await typeAndSend(screen, WORDS);

  expect(textsOf(screen)).not.toContain(ATTACHED);
  expect(requests(server, 'POST', ANSWER('p-time'))).toEqual([]);
  expect(requests(server, 'PUT', MESSAGES_PATH)).toHaveLength(1);
  expect(buttonNamed(screen, 'Potvrdit')).toBeDefined();
});

it('odpověď, která neprošla, se vrátí do lišty, karta řekne proč a další odeslání nese stejný klíč', async () => {
  let reply: Reply = { status: 500, body: { code: 'server_error', message: 'Něco se pokazilo. Zkus to znovu.' } };
  const { screen, server } = await conversation(
    () => [time],
    () => reply,
  );

  await pin(screen);
  await typeAndSend(screen, WORDS);

  expect(fieldText(screen)).toBe(WORDS);
  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Něco se pokazilo. Zkus to znovu.', ATTACHED]));

  reply = answered;
  await tap(buttonNamed(screen, 'Odeslat'));
  await settle();

  const keys = requests(server, 'POST', ANSWER('p-time')).map(({ headers }) => headers.get('Idempotency-Key'));
  expect(keys).toHaveLength(2);
  expect(keys[0]).toBe(keys[1]);
  expect(textsOf(screen)).toContain(`Tvoje odpověď: ${WORDS}`);
});

it('bez signálu se nic neodešle ani nezařadí, text zůstane v liště a karta řekne proč; pustit ji jde dál', async () => {
  const { screen, server } = await conversation(() => [time]);
  await pin(screen);

  await act(async () => onlineManager.setOnline(false));
  await typeAndSend(screen, WORDS);

  expect([...requests(server, 'POST', ''), ...requests(server, 'PUT', '')]).toEqual([]);
  expect(fieldText(screen)).toBe(WORDS);
  expect(textsOf(screen)).toContain(OFFLINE);
  expect(frames(screen)[0]?.props.accessibilityState).toMatchObject({ selected: true, disabled: false });

  await act(async () => onlineManager.setOnline(true));
  await settle();
  expect([...requests(server, 'POST', ''), ...requests(server, 'PUT', '')]).toEqual([]);

  await pin(screen);
  expect(textsOf(screen)).not.toContain(ATTACHED);
});

it('dokud odpověď odchází, kartu nejde pustit ani ťuknout na Potvrdit', async () => {
  let finish: (reply: Reply) => void = () => undefined;
  const { screen, server } = await conversation(
    () => [time],
    () => new Promise<Reply>((resolve) => (finish = resolve)),
  );

  await pin(screen);
  await typeAndSend(screen, WORDS);

  expect(frames(screen)[0]?.props.accessibilityState).toMatchObject({ selected: true, disabled: true });
  await tap(frames(screen)[0]);
  await tap(buttonNamed(screen, 'Potvrdit'));
  expect(textsOf(screen)).toContain(ATTACHED);

  await act(async () => finish(answered));
  await settle();
  expect(requests(server, 'POST', ANSWER('p-time'))).toHaveLength(1);
  expect(textsOf(screen)).toContain(`Tvoje odpověď: ${WORDS}`);
});

it('kartu, kterou mezitím vyřídil někdo jiný, lišta pustí a text zůstane řemeslníkovi', async () => {
  let shown: unknown[] = [time];
  const { screen, server } = await conversation(
    () => shown,
    () => {
      shown = [];

      return { status: 422, body: { code: 'already_decided', message: 'Už vyřízeno.' } };
    },
  );

  await pin(screen);
  await typeAndSend(screen, WORDS);

  expect(textsOf(screen)).toContain('Už vyřízeno.');
  expect(textsOf(screen)).not.toContain(ATTACHED);
  expect(fieldText(screen)).toBe(WORDS);
  expect(requests(server, 'PUT', MESSAGES_PATH)).toEqual([]);
});

it('karta, na kterou server vlastní slova nebere, připnout nejde', async () => {
  const { screen } = await conversation(() => [closed]);

  expect(buttonNamed(screen, 'Potvrdit')).toBeDefined();
  expect(frames(screen)).toEqual([]);
});
