import { onlineManager } from '@tanstack/react-query';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { RETRY_WINDOW_MS, SIGNAL_SETTLE_MS } from '@/api/interruptedWrites/interruptedWriteRetry';
import { networkFailure } from '@/api/rejection';
import { tap, textsOf } from '@/testSupport/renderNative';
import { heardMessages, later, layOut, openRoom as open, settle, setUpRoomScreen } from '@/testSupport/roomScreen';
import { keyOf, listOf, queued, type Reply, sendButton as send, serveWriting as serve, type, typed, writes } from '@/testSupport/roomWriting';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

setUpRoomScreen();
beforeEach(() => vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] }));
afterEach(() => onlineManager.setOnline(true));

const TEXT = 'Budu tam v 8.';
const elapse = (ms: number) => act(async () => vi.advanceTimersByTimeAsync(ms));
const setOnline = (online: boolean) => act(async () => onlineManager.setOnline(online));

/** Místnost, kde první odeslání přeruší výpadek; každá další odpověď je podle `replies`. */
async function interruptedSend(...replies: Reply[]) {
  const first = later<Reply>();
  const answers: (Reply | Promise<Reply>)[] = [first.promise, ...replies];
  const server = serve({ write: () => answers.shift() ?? 'network', list: listOf(), retryInterruptedWrites: true });
  const screen = await open();
  await type(screen, TEXT);
  await tap(send(screen));
  await settle();
  await setOnline(false);
  await act(async () => first.release('network'));
  await settle();

  return { server, screen };
}

it('po připojení se zpráva odešle se stejným klíčem jednou a řemeslník celou dobu vidí odesílání', async () => {
  const { server, screen } = await interruptedSend({ status: 201, body: queued(TEXT) });
  await elapse(SIGNAL_SETTLE_MS + 5_000);

  expect(send(screen)?.props.accessibilityState).toMatchObject({ disabled: true });
  expect(typed(screen)).toBe(TEXT);
  expect(textsOf(screen)).not.toContain(networkFailure.message);

  await setOnline(true);
  await settle();
  await layOut(screen);

  expect(writes(server)).toHaveLength(2);
  expect(keyOf(writes(server)[1])).toBe(keyOf(writes(server)[0]));
  expect(typed(screen)).toBe('');
  expect(heardMessages(screen).filter((heard) => heard.includes(TEXT))).toHaveLength(1);
});

it('když signál nepřijde včas, řemeslník dostane chybu jako dnes a text zůstane v poli', async () => {
  const { server, screen } = await interruptedSend();

  await elapse(RETRY_WINDOW_MS);
  await settle();

  expect(writes(server)).toHaveLength(1);
  expect(typed(screen)).toBe(TEXT);
  expect(textsOf(screen)).toContain(networkFailure.message);
});

it('definitivní odmítnutí po připojení se ukáže jako dnes', async () => {
  const { screen } = await interruptedSend({ status: 422, body: { code: 'unreachable_channel', message: 'Kanál není dostupný.' } });
  await elapse(SIGNAL_SETTLE_MS);

  await setOnline(true);
  await settle();

  expect(textsOf(screen)).toContain('Kanál není dostupný.');
  expect(typed(screen)).toBe(TEXT);
});
