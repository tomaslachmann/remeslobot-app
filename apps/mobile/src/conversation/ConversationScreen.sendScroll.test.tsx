import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { entry, open, page, settle, typeAndSend } from '@/testSupport/conversationScreen';
import { listGeometry, scrollEventAt } from '@/testSupport/flatListMock';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, tap, unmountAll } from '@/testSupport/renderNative';
import type { ConversationEntry } from './conversationSource';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  await unmountAll();
});

const OPTION = 'Napiš mu dnes.';
const question: ConversationEntry = { ...entry(2, 'assistant', 'Mám mu napsat dnes, nebo až zítra?'), quick_replies: [OPTION] };

async function midHistory() {
  const { screen, server } = await open((call) =>
    call.method === 'PUT' ? { status: 200, body: entry(9, 'tradesman', OPTION) } : { status: 200, body: call.path.endsWith('/entries') ? { entries: [] } : page([entry(1, 'tradesman', 'Co s Dvořákem?'), question], { changes: null }) },
  );
  const list = () => byType(screen, 'FlatList')[0];
  await act(async () => list()?.props.onContentSizeChange?.(listGeometry.width, listGeometry.content));
  // Čtenář odjel nahoru do historie a nic ho už ke konci nestrhne.
  await act(async () => list()?.props.onScroll?.(scrollEventAt(1000)));

  return { screen, server, list };
}

it('odeslání z lišty uprostřed historie seznam sveze k odpovědi', async () => {
  const { screen, list } = await midHistory();
  const before = nativeSystem.scrollsToEnd;

  await typeAndSend(screen, 'Ahoj');
  await act(async () => list()?.props.onContentSizeChange?.(listGeometry.width, listGeometry.content + 200));

  expect(nativeSystem.scrollsToEnd).toBeGreaterThan(before);
});

it('odeslání ťuknutím (rychlá odpověď, „Shrň mi den“) sveze seznam i do 700 ms po ťuknutí, okno po ťuknutí ho neblokuje', async () => {
  const { screen, list } = await midHistory();
  const before = nativeSystem.scrollsToEnd;

  await act(async () => list()?.props.onTouchStart?.());
  await tap(buttonNamed(screen, OPTION));
  await settle();
  expect(nativeSystem.scrollsToEnd).toBeGreaterThan(before);
  // Odpověď, která seznam prodlouží ještě v okně po ťuknutí, ho sveze znovu.
  const afterSend = nativeSystem.scrollsToEnd;
  await act(async () => list()?.props.onContentSizeChange?.(listGeometry.width, listGeometry.content + 200));

  expect(nativeSystem.scrollsToEnd).toBeGreaterThan(afterSend);
});

it('obsah, který po ťuknutí jen vyroste bez odeslání (rozbalení dne), čtenáře uprostřed historie neposune', async () => {
  const { list } = await midHistory();
  const before = nativeSystem.scrollsToEnd;

  await act(async () => list()?.props.onTouchStart?.());
  await act(async () => list()?.props.onContentSizeChange?.(listGeometry.width, listGeometry.content + 200));

  expect(nativeSystem.scrollsToEnd).toBe(before);
});
