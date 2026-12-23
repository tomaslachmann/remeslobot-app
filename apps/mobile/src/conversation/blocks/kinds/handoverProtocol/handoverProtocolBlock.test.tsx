import { onlineManager } from '@tanstack/react-query';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { blockSamples } from '@/conversation/blocks/stories/blockSamples';
import { COMPANY, entry, open, page, settle } from '@/testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, tap, textsOf, unmountAll } from '@/testSupport/renderNative';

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

const { handoverProtocol } = blockSamples;
const PROTOCOL = handoverProtocol.slots.protocol_id;
const UNSIGNED = 'Podepsat předávací protokol';
const NEUTRAL = 'Předávací protokol';
const href = { pathname: '/(app)/companies/[company]/drawer/handover-protocols/[protocol]', params: { company: COMPANY, protocol: PROTOCOL, from: 'conversation' } };

type Served = { status: number; body?: unknown } | 'network';

/** Rozhovor s kartou protokolu; `protocol` je, co na čtení protokolu právě vrací server. */
async function showing(protocol: () => Served) {
  const entries = [entry(1, 'assistant', 'Protokol je připravený.', 'turn-1'), { ...entry(2, 'assistant', null, 'turn-1'), block: handoverProtocol }];
  const opened = await open((request) => (request.path.endsWith(`/handover-protocols/${PROTOCOL}`) ? protocol() : { status: 200, body: page(entries, { changes: null }) }));
  await settle();

  return opened;
}

const read = (signedAt: string | null): Served => ({ status: 200, body: { id: PROTOCOL, signed_at: signedAt } });

it('z rozhovoru se ťuknutím pod kartou protokolu otevře jeho podpis', async () => {
  const { screen } = await showing(() => read(null));

  expect(textsOf(screen)).toContain(handoverProtocol.slots.job);
  await tap(buttonNamed(screen, UNSIGNED));

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href }]);
});

it('po podpisu tatáž karta neříká „Podepsat“ a protokol dál otevře', async () => {
  let signedAt: string | null = null;
  const { screen, client } = await showing(() => read(signedAt));
  expect(buttonNamed(screen, UNSIGNED)).toBeDefined();

  signedAt = '2026-11-06T10:00:00Z';
  await act(async () => client.invalidateQueries());
  await settle();

  expect(byLabel(screen, UNSIGNED)).toBeUndefined();
  expect(textsOf(screen)).not.toContain(UNSIGNED);
  await tap(buttonNamed(screen, NEUTRAL));
  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href }]);
});

it('dokud stav protokolu není známý, odkaz je neutrální', async () => {
  const { screen } = await showing(() => 'network');

  expect(textsOf(screen)).not.toContain(UNSIGNED);
  await tap(buttonNamed(screen, NEUTRAL));
  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href }]);
});

it('protokol, který už není, pod kartou odkaz nemá', async () => {
  const { screen } = await showing(() => ({ status: 404, body: { code: 'not_found', message: 'Záznam nebyl nalezen.' } }));

  expect(textsOf(screen)).toContain(handoverProtocol.slots.job);
  expect(buttonNamed(screen, UNSIGNED)).toBeUndefined();
  expect(buttonNamed(screen, NEUTRAL)).toBeUndefined();
});
