import { onlineManager } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { blockSamples } from '@/conversation/blocks/stories/blockSamples';
import { COMPANY, entry, open, page, settle } from '@/testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, tap, textsOf, unmountAll } from '@/testSupport/renderNative';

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

it('z rozhovoru se ťuknutím pod kartou protokolu otevře jeho podpis', async () => {
  const entries = [entry(1, 'assistant', 'Protokol je připravený.', 'turn-1'), { ...entry(2, 'assistant', null, 'turn-1'), block: handoverProtocol }];
  const { screen } = await open(() => ({ status: 200, body: page(entries, { changes: null }) }));
  await settle();

  expect(textsOf(screen)).toContain(handoverProtocol.slots.job);
  await tap(buttonNamed(screen, 'Podepsat předávací protokol'));

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/drawer/handover-protocols/[protocol]', params: { company: COMPANY, protocol: handoverProtocol.slots.protocol_id } } }]);
});
