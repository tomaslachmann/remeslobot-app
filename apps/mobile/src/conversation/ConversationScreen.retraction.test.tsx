import type { ConversationTurnEvent } from '@remeslobot/contracts';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { ENTRIES_PATH, entry, open, page, said, settle } from '@/testSupport/conversationScreen';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { unmountAll } from '@/testSupport/renderNative';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/*
 * Jádro tahu vrátí modelu odpověď, jejíž text už odtekl proudem (výtka za písmo, nález kontroly částek):
 * stream pošle `text_retracted` a aplikace text odpovědi smaže (#1727). Opravená odpověď přijde dalším textem
 * téhož tahu, platí záznam.
 */

beforeEach(() => {
  resetNativeSystem();
});
afterEach(async () => {
  await unmountAll();
});

const openWithAnswer = () =>
  open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: [entry(2, 'assistant', 'Zítra máš volno.', 'turn-1')] } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Co mám zítra?')]) },
  );

it('stažený text odpovědi zmizí, i když ho už uzavřel konec volání', async () => {
  const { screen, socket } = await openWithAnswer();
  const turn = async (event: ConversationTurnEvent) => act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event }));

  await turn({ type: 'text_delta', text: 'Zítra máš ' });
  await turn({ type: 'text_delta', text: 'вoльно.' });
  await turn({ type: 'done', stop_reason: 'end_turn' });
  await settle();
  expect(said(screen)).toContain('Zítra máš вoльно.');

  await turn({ type: 'text_retracted' });
  await settle();

  expect(said(screen).some((text) => text.includes('вoльно'))).toBe(false);
});

it('opravená odpověď po stažení začíná znovu a nelepí se ke stažené', async () => {
  const { screen, socket } = await openWithAnswer();
  const turn = async (event: ConversationTurnEvent) => act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event }));

  await turn({ type: 'text_delta', text: 'Zítra máš вoльно.' });
  await turn({ type: 'text_retracted' });
  await turn({ type: 'text_delta', text: 'Zítra máš ' });
  await turn({ type: 'text_delta', text: 'volno.' });
  await settle();
  expect(said(screen)).toContain('Zítra máš volno.');
  expect(said(screen).some((text) => text.includes('вoльно'))).toBe(false);

  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();
  expect(said(screen).filter((text) => text === 'Zítra máš volno.')).toHaveLength(1);
});

it('stažení jiného tahu rozepsanou odpověď nechá', async () => {
  const { screen, socket } = await openWithAnswer();

  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'Zítra máš ' } }));
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-0', event: { type: 'text_retracted' } }));
  await settle();

  expect(said(screen)).toContain('Zítra máš');
});
