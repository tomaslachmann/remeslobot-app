import { onlineManager } from '@tanstack/react-query';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { entry, open, page, said, settle, typeAndSend } from '@/testSupport/conversationScreen';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { byType, textsOf, unmountAll } from '@/testSupport/renderNative';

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

type Reply = { status: number; body?: unknown } | 'network' | Promise<{ status: number; body?: unknown }>;

const FAILURE = networkFailure.message;
const today = { status: 200, body: page([entry(1, 'assistant', 'Dnešní věta.')]) };
const setOnline = async (online: boolean) => {
  await act(async () => onlineManager.setOnline(online));
  await settle();
};

/** Rozhovor s načteným dneškem; další čtení dne odpoví podle `reply`. */
async function opened(reply: () => Reply) {
  let first = true;
  const conversation = await open((request) => {
    if (request.method !== 'GET' || !first) return request.method === 'GET' ? reply() : 'network';
    first = false;

    return today;
  });
  const refetch = async () => {
    await act(async () => void conversation.client.invalidateQueries({ queryKey: ['conversation'] }));
    await settle();
  };

  return { ...conversation, refetch };
}

it('bez signálu síťová chyba nad načteným rozhovorem mlčí, řekne to lišta', async () => {
  const { screen, refetch } = await opened(() => 'network');
  await setOnline(false);

  await refetch();

  expect(textsOf(screen)).not.toContain(FAILURE);
  expect(textsOf(screen)).toContain('Dnešní věta.');
});

it('po připojení chyba z výpadku neproblikne, ani když obnovení ještě běží', async () => {
  let release: (reply: { status: number; body?: unknown }) => void = () => undefined;
  let answer: Reply = 'network';
  const { screen, refetch } = await opened(() => answer);
  await setOnline(false);
  await refetch();

  answer = new Promise((resolve) => (release = resolve));
  await setOnline(true);

  expect(textsOf(screen)).not.toContain(FAILURE);

  await act(async () => release({ status: 200, body: page([entry(2, 'assistant', 'Už to došlo.')]) }));
  await settle();

  expect(said(screen)).toContain('Už to došlo.');
  expect(textsOf(screen)).not.toContain(FAILURE);
});

it('když selže i načtení po připojení, proužek řekne proč: lišta už nesvítí', async () => {
  const { screen, refetch } = await opened(() => 'network');
  await setOnline(false);
  await refetch();

  await setOnline(true);

  expect(textsOf(screen)).toContain(FAILURE);
});

it('telefon je online a server nedostupný: proužek řekne proč', async () => {
  const { screen, refetch } = await opened(() => 'network');

  await refetch();

  expect(textsOf(screen)).toContain(FAILURE);
});

it('bez signálu a bez načteného rozhovoru chyba zůstane, je tu „Zkusit znovu“', async () => {
  onlineManager.setOnline(false);
  const { screen } = await open(() => 'network');

  expect(textsOf(screen)).toContain(FAILURE);
  expect(textsOf(screen)).toContain('Zkusit znovu');
});

it('neodeslaná zpráva se řekne i bez signálu: to je akce řemeslníka, ne obnovení dat', async () => {
  const { screen } = await opened(() => today);
  await setOnline(false);

  await typeAndSend(screen, 'Pošli to');

  expect(textsOf(screen)).toContain(FAILURE);
  expect(byType(screen, 'TextInput')[0]?.props.value).toBe('Pošli to');
});
