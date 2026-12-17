import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { DAY_PATH, ENTRIES_PATH, entry, MESSAGES_PATH, open, page, requests, settle } from '@/testSupport/conversationScreen';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, byType, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import type { ConversationDay } from './conversationSource';
import { absenceTexts } from './absence/absenceTexts';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

// Den návratu je den po posledním dnu: návrat v sobotu 7. 11. znamená „pryč do pátku 6. listopadu“.
const away: NonNullable<ConversationDay['absence']> = { id: 'absence-1', first_day: '2026-11-04', return_date: '2026-11-07' };
const STRIP = 'Jsi pryč do pátku 6. listopadu.';
const SAID = 'Už jsem zpátky';

const END = absenceTexts.endLabel;

/** Rozhovor s nepřítomností; po `back()` ji server už nehlásí (Bára ji ukončila). */
async function conversation() {
  let current: ConversationDay['absence'] = away;
  const back = () => (current = null);
  const opened = await open((call) => {
    if (call.method === 'PUT') return { status: 200, body: entry(2, 'tradesman', SAID) };
    if (call.path === ENTRIES_PATH) return { status: 200, body: { entries: [entry(3, 'assistant', 'Vítej zpátky.')] } };
    if (call.path === DAY_PATH) return { status: 200, body: page([entry(1, 'assistant', 'Dobré ráno.')], { absence: current }) };

    return { status: 404 };
  });

  return { ...opened, back };
}

it('bez nepřítomnosti není pruh ani podtitul hlavičky', async () => {
  const { screen } = await open(() => ({ status: 200, body: page([entry(1, 'assistant', 'Dobré ráno.')]) }));

  expect(buttonNamed(screen, END)).toBeUndefined();
  expect(textsOf(screen).some((text) => text.includes('pryč'))).toBe(false);
});

it('pryč: pruh říká poslední den, hlavička to samé a čtečka přečte pruh i tlačítko', async () => {
  const { screen } = await conversation();

  expect(textsOf(screen)).toContain(STRIP);
  expect(textsOf(screen)).toContain('jsi pryč do pátku 6. listopadu');
  expect(byLabel(screen, 'Bára, jsi pryč do pátku 6. listopadu')).toBeDefined();
  expect(buttonNamed(screen, END)?.props.accessibilityHint).toBe(absenceTexts.endHint);
});

it('„Ukončit“ pošle jednu zprávu a do odpovědi Báry je tlačítko vypnuté', async () => {
  const { screen, server } = await conversation();

  await tap(buttonNamed(screen, END));
  await settle();
  // Druhé ťuknutí (i opožděné volání téhož tlačítka) nic nepošle.
  await act(async () => buttonNamed(screen, END)?.props.onPress?.());
  await settle();

  const sent = requests(server, 'PUT', MESSAGES_PATH);
  expect(sent).toHaveLength(1);
  expect(sent[0]?.body).toEqual({ text: SAID });
  expect(buttonNamed(screen, END)?.props.accessibilityState).toEqual({ disabled: true });
  expect(textsOf(screen)).toContain(STRIP);
});

it('po odpovědi Báry se údaje načtou znovu a ukončená nepřítomnost pruh smaže', async () => {
  const { screen, socket, server, back } = await conversation();

  await tap(buttonNamed(screen, END));
  await settle();
  back();
  await act(async () => socket.emit({ type: 'entry_added', seq: 3 }));
  await settle();

  expect(requests(server, 'GET', DAY_PATH).length).toBeGreaterThan(1);
  expect(textsOf(screen)).not.toContain(STRIP);
  expect(buttonNamed(screen, END)).toBeUndefined();
});

it('když Bára nepřítomnost neukončila (doptala se), pruh zůstane a tlačítko jde znovu', async () => {
  const { screen, socket } = await conversation();

  await tap(buttonNamed(screen, END));
  await settle();
  await act(async () => socket.emit({ type: 'entry_added', seq: 3 }));
  await settle();

  expect(textsOf(screen)).toContain(STRIP);
  expect(buttonNamed(screen, END)?.props.accessibilityState).toEqual({ disabled: false });
});

it('zpráva, která neodešla, tlačítko pustí zpátky', async () => {
  const { screen } = await open((call) => (call.method === 'PUT' ? { status: 500 } : { status: 200, body: page([entry(1, 'assistant', 'Dobré ráno.')], { absence: away }) }));

  await tap(buttonNamed(screen, END));
  await settle();

  expect(buttonNamed(screen, END)?.props.accessibilityState).toEqual({ disabled: false });
  expect(byType(screen, 'TextInput')).toHaveLength(1);
});
