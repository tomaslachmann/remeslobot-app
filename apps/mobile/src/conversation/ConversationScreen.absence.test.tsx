import type { ConversationStreamMessage } from '@remeslobot/contracts';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { DAY_PATH, ENTRIES_PATH, entry, MESSAGES_PATH, open, page, requests, settle } from '@/testSupport/conversationScreen';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, byType, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import type { ConversationDay } from './conversationSource';
import { absenceTexts } from './absence/absenceTexts';
import { defaultAssistant } from '@/ui/identity/assistant/assistantIdentity';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

// Den návratu je den po posledním dnu: návrat v sobotu 7. 11. znamená „pryč do pátku 6. 11.“.
const away: NonNullable<ConversationDay['absence']> = { id: 'absence-1', first_day: '2026-11-04', return_date: '2026-11-07' };
const STRIP = 'Jsi pryč do pátku 6. 11.';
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
  expect(textsOf(screen)).toContain('jsi pryč do pátku 6. 11.');
  expect(byLabel(screen, 'Bára, jsi pryč do pátku 6. 11.')).toBeDefined();
  expect(buttonNamed(screen, END)?.props.accessibilityHint).toBe(absenceTexts.endHint(defaultAssistant));
});

const turnDone = (turn: string) => ({ type: 'turn_event', turn_id: turn, event: { type: 'done', stop_reason: 'end_turn' } }) as const;
const turnFailed = (turn: string) => ({ type: 'turn_event', turn_id: turn, event: { type: 'error' } }) as unknown as ConversationStreamMessage;

it('„Ukončit“ pošle jednu zprávu a do konce tahu Báry je tlačítko vypnuté', async () => {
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

it('dvě ťuknutí v jednom snímku pošlou jednu zprávu a žádnou chybu', async () => {
  const { screen, server } = await conversation();
  const button = buttonNamed(screen, END);

  await act(async () => {
    button?.props.onPress?.();
    button?.props.onPress?.();
  });
  await settle();

  expect(requests(server, 'PUT', MESSAGES_PATH)).toHaveLength(1);
  expect(textsOf(screen).some((text) => text.includes('ještě odesílám') || text.includes('odchází'))).toBe(false);
  expect(buttonNamed(screen, END)?.props.accessibilityState).toEqual({ disabled: true });
});

it('po konci tahu Báry se dnešek načte znovu a ukončená nepřítomnost pruh smaže', async () => {
  const { screen, socket, server, back } = await conversation();

  await tap(buttonNamed(screen, END));
  await settle();
  back();
  await act(async () => socket.emit(turnDone('turn-1')));
  await settle();

  expect(requests(server, 'GET', DAY_PATH).length).toBeGreaterThan(1);
  expect(textsOf(screen)).not.toContain(STRIP);
  expect(buttonNamed(screen, END)).toBeUndefined();
});

it('když Bára nepřítomnost po konci tahu neukončila (doptala se), pruh zůstane a tlačítko jde znovu', async () => {
  const { screen, socket } = await conversation();

  await tap(buttonNamed(screen, END));
  await settle();
  await act(async () => socket.emit(turnDone('turn-1')));
  await settle();

  expect(textsOf(screen)).toContain(STRIP);
  expect(buttonNamed(screen, END)?.props.accessibilityState).toEqual({ disabled: false });
});

it('chyba tahu tlačítko také pustí, i když Bára neodpověděla', async () => {
  const { screen, socket } = await conversation();

  await tap(buttonNamed(screen, END));
  await settle();
  await act(async () => socket.emit(turnFailed('turn-1')));
  await settle();

  expect(textsOf(screen)).toContain(STRIP);
  expect(buttonNamed(screen, END)?.props.accessibilityState).toEqual({ disabled: false });
});

it('nesouvisející záznam Báry ani konec tahu, který běžel už při klepnutí, tlačítko nepustí', async () => {
  const { screen, socket } = await conversation();

  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'old', event: { type: 'text_delta', text: 'Dobré' } }));
  await tap(buttonNamed(screen, END));
  await settle();
  await act(async () => socket.emit({ type: 'entry_added', seq: 3 }));
  await act(async () => socket.emit(turnDone('old')));
  await settle();

  expect(buttonNamed(screen, END)?.props.accessibilityState).toEqual({ disabled: true });
});

it('zpráva, která neodešla, tlačítko pustí zpátky', async () => {
  const { screen } = await open((call) => (call.method === 'PUT' ? { status: 500 } : { status: 200, body: page([entry(1, 'assistant', 'Dobré ráno.')], { absence: away }) }));

  await tap(buttonNamed(screen, END));
  await settle();

  expect(buttonNamed(screen, END)?.props.accessibilityState).toEqual({ disabled: false });
  expect(byType(screen, 'TextInput')).toHaveLength(1);
});

it('zpráva z lišty právě letí: ťuknutí na „Ukončit“ nic nepošle a tlačítko zůstane pustené', async () => {
  let release: () => void = () => undefined;
  const hold = new Promise<void>((resolve) => (release = resolve));
  const { screen, server } = await open(async (call) => {
    if (call.method === 'PUT') {
      await hold;

      return { status: 200, body: entry(2, 'tradesman', 'Ahoj') };
    }

    return { status: 200, body: page([entry(1, 'assistant', 'Dobré ráno.')], { absence: away }) };
  });

  await act(async () => byType(screen, 'TextInput')[0]?.props.onChangeText('Ahoj'));
  await act(async () => byLabel(screen, 'Odeslat')?.props.onPress());
  await tap(buttonNamed(screen, END));
  await act(async () => release());
  await settle();

  expect(requests(server, 'PUT', MESSAGES_PATH)).toHaveLength(1);
  expect(buttonNamed(screen, END)?.props.accessibilityState).toEqual({ disabled: false });
});

it('nepřítomnost, kterou Bára ukončila po napsané větě, pruh po konci tahu smaže; bez tlačítka', async () => {
  const { screen, socket, back, server } = await conversation();
  expect(textsOf(screen)).toContain(STRIP);

  back();
  await act(async () => socket.emit(turnDone('turn-9')));
  await settle();

  expect(requests(server, 'PUT', MESSAGES_PATH)).toHaveLength(0);
  expect(textsOf(screen)).not.toContain(STRIP);
});

it('pruh se po konci tahu načte znovu, ale bez pruhu se nic nenačítá', async () => {
  const { socket, server } = await open(() => ({ status: 200, body: page([entry(1, 'assistant', 'Dobré ráno.')]) }));
  const before = requests(server, 'GET', DAY_PATH).length;

  await act(async () => socket.emit(turnDone('turn-9')));
  await settle();

  expect(requests(server, 'GET', DAY_PATH)).toHaveLength(before);
});
