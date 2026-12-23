import type { ConversationTurnEvent } from '@remeslobot/contracts';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { ENTRIES_PATH, entry, open, page, said } from '@/testSupport/conversationScreen';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { textsOf, unmountAll } from '@/testSupport/renderNative';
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

/*
 * Jádro tahu vrátí modelu odpověď, jejíž text už odtekl proudem (výtka za písmo, nález kontroly částek):
 * stream pošle `text_retracted` a aplikace text odpovědi smaže (#1727). Tah tím běží dál: Bára pracuje na
 * opravené odpovědi a karta tahu na ni čeká. Opravená odpověď přijde dalším textem téhož tahu, platí záznam.
 */

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  vi.useRealTimers();
  await unmountAll();
});

const TURN = 'turn-1';
// Odpověď s cyrilicí uprostřed latinky: tu jádro vrátí jako výtku za písmo.
const MIXED = 'Zítra máš вoльно.';
const FIXED = 'Zítra máš volno.';
const CARD = 'Pátek 30. října';
const question = entry(1, 'tradesman', 'Co mám zítra?');
const card = { ...entry(2, 'assistant', null, TURN), kind: 'block', block: blockSamples.day } as ConversationEntry;
const answer = entry(3, 'assistant', FIXED, TURN);

const elapse = async (ms: number, steps = Math.max(1, Math.ceil(ms / 250))) => {
  for (let step = 0; step < steps; step++) await act(async () => vi.advanceTimersByTimeAsync(ms / steps));
};

/** Rozhovor s otázkou řemeslníka (a `earlier` před ní); server má navíc záznamy, jak přibývají (`added`). */
async function asked(earlier: readonly ConversationEntry[] = []) {
  let stored: readonly ConversationEntry[] = [];
  const { screen, socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: stored.filter((row) => row.seq > Number(request.query.after_seq)) } }
      : { status: 200, body: page([...earlier, question], { changes: null }) },
  );
  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] });
  const turn = async (event: ConversationTurnEvent, turnId = TURN) => {
    await act(async () => socket.emit({ type: 'turn_event', turn_id: turnId, event }));
    await elapse(50);
  };
  const added = async (...rows: readonly ConversationEntry[]) => {
    stored = [...stored, ...rows];
    await act(async () => socket.emit({ type: 'entry_added', seq: rows.at(-1)?.seq ?? 0 }));
    await elapse(50);
  };
  const shown = (text: string) => said(screen).some((line) => line.includes(text));
  const working = () => textsOf(screen).includes(conversationTexts.thinking.now(defaultAssistant));

  return { screen, turn, added, shown, working };
}

it('stažený text odpovědi zmizí, i když ho už uzavřel konec volání', async () => {
  const { turn, shown } = await asked();
  await turn({ type: 'text_delta', text: 'Zítra máš ' });
  await turn({ type: 'text_delta', text: 'вoльно.' });
  await turn({ type: 'done', stop_reason: 'end_turn' });
  expect(shown(MIXED)).toBe(true);

  await turn({ type: 'text_retracted' });

  expect(shown('вoльно')).toBe(false);
});

it('opravená odpověď po stažení začíná znovu a nelepí se ke stažené; záznam ji nahradí', async () => {
  const { screen, turn, added, shown } = await asked();
  await turn({ type: 'text_delta', text: MIXED });
  await turn({ type: 'text_retracted' });
  await turn({ type: 'text_delta', text: 'Zítra máš ' });
  await turn({ type: 'text_delta', text: 'volno.' });
  expect(shown(FIXED)).toBe(true);
  expect(shown('вoльно')).toBe(false);

  await added(answer);
  expect(said(screen).filter((text) => text === FIXED)).toHaveLength(1);
});

it('po stažení Bára zase pracuje, dokud nepřijde opravená odpověď', async () => {
  const { turn, working } = await asked();
  await turn({ type: 'text_delta', text: MIXED });
  await turn({ type: 'done', stop_reason: 'end_turn' });
  await elapse(1_000);
  expect(working()).toBe(false);

  await turn({ type: 'text_retracted' });
  await elapse(motion.thinking.appearAfter);
  expect(working()).toBe(true);

  await turn({ type: 'text_delta', text: FIXED });
  expect(working()).toBe(false);
});

// Kartu tu drží kolo přemýšlení, které stažení vrátí; že stažení vrátí i konec tahu (`resumeTurn`), hlídá
// `streamHandlers.test.ts`. Počkat přes ticho nejde: po něm kartu ukáže i pojistka v `useCardReveal`.
it('karta tahu po stažení čeká, dokud Bára pracuje, a ukáže se s opravenou odpovědí', async () => {
  const { screen, turn, added } = await asked();
  const cardShown = async () => (await elapse(5_000), textsOf(screen).includes(CARD));
  await turn({ type: 'text_delta', text: MIXED });
  await added(card);
  await turn({ type: 'done', stop_reason: 'end_turn' });
  await turn({ type: 'text_retracted' });
  expect(await cardShown()).toBe(false);

  await turn({ type: 'text_delta', text: FIXED });
  await turn({ type: 'done', stop_reason: 'end_turn' });
  await added(answer);
  expect(await cardShown()).toBe(true);
});

it('dvojí stažení i stažení bez rozepsaného textu nic nerozbije: opravená odpověď přijde normálně', async () => {
  const { turn, shown } = await asked();
  await turn({ type: 'text_retracted' });
  await turn({ type: 'text_delta', text: MIXED });
  await turn({ type: 'text_retracted' });
  await turn({ type: 'text_retracted' });
  expect(shown('вoльно')).toBe(false);

  await turn({ type: 'text_delta', text: FIXED });
  expect(shown(FIXED)).toBe(true);
});

it('stažení se nedotkne uložené zprávy ani rozepsané odpovědi jiného tahu', async () => {
  const { turn, shown } = await asked([entry(0, 'assistant', 'Dobré ráno.', 'turn-0')]);
  await turn({ type: 'text_delta', text: 'Zítra máš ' });

  await turn({ type: 'text_retracted' }, 'turn-0');
  await turn({ type: 'text_retracted' }, 'turn-2');

  expect(shown('Dobré ráno.')).toBe(true);
  expect(shown('Zítra máš')).toBe(true);
});

it('stažení po uložené odpovědi tahu nic nevrací: platí záznam a Bára nepracuje', async () => {
  const { turn, added, shown, working } = await asked();
  await turn({ type: 'text_delta', text: FIXED });
  await turn({ type: 'done', stop_reason: 'end_turn' });
  await added(answer);

  await turn({ type: 'text_retracted' });
  await elapse(motion.thinking.appearAfter + 100);

  expect(shown(FIXED)).toBe(true);
  expect(working()).toBe(false);
});
