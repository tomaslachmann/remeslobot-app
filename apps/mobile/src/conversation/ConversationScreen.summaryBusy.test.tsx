import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { ENTRIES_PATH, entry, open, page, settle } from '@/testSupport/conversationScreen';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { motion } from '@/ui/theme';
import { blockSamples } from './blocks/stories/blockSamples';
import type { ConversationEntry } from './conversationSource';
import { conversationTexts } from './conversationTexts';
import { defaultAssistant } from '@/ui/identity/assistant/assistantIdentity';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  await unmountAll();
  vi.useRealTimers();
});

const TURN = 'turn-1';
const THURSDAY = /^čtvrtek 29\. října/;
const SUMMARY = 'Shrň mi den, čtvrtek 29. října';
const week = { ...entry(1, 'assistant', null), kind: 'block', block: blockSamples.week } as ConversationEntry;
const question = entry(2, 'tradesman', 'Co mám zítra?');

it('„Shrň mi den“ z rozbaleného dne je neaktivní, dokud Bára přemýšlí', async () => {
  const { screen, socket } = await open((request) =>
    request.path === ENTRIES_PATH ? { status: 200, body: { entries: [question].filter((row) => row.seq > Number(request.query.after_seq)) } } : { status: 200, body: page([week], { changes: null }) },
  );
  await tap(buttonNamed(screen, THURSDAY));
  expect(buttonNamed(screen, SUMMARY)?.props.accessibilityState).toEqual(expect.objectContaining({ disabled: false }));

  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'], shouldAdvanceTime: true });
  await act(async () => socket.emit({ type: 'entry_added', seq: question.seq }));
  // Věta se dočte dřív než první myšlenka: přemýšlení se pak ukáže až za chvíli, hodiny posune test.
  await settle();
  await act(async () => socket.emit({ type: 'turn_event', turn_id: TURN, event: { type: 'thinking_delta', text: 'Mrknu do kalendáře.' } as never }));
  await act(async () => vi.advanceTimersByTimeAsync(motion.thinking.appearAfter));

  expect(textsOf(screen)).toContain(conversationTexts.thinking.now(defaultAssistant));
  expect(buttonNamed(screen, SUMMARY)?.props.accessibilityState).toEqual(expect.objectContaining({ disabled: true }));
});
