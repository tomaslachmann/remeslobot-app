import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { ENTRIES_PATH, entry, open, page, said } from '@/testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem, setScreenFocused } from '@/testSupport/nativeMock';
import { byType, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { orbStates } from '@/ui/identity/orb/orbStates';
import { motion } from '@/ui/theme';
import { blockSamples } from './blocks/stories/blockSamples';
import type { ConversationEntry } from './conversationSource';
import { conversationTexts } from './conversationTexts';
import { defaultAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { DRAFT_SILENCE_MS } from './useConversation';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  vi.useRealTimers();
  await unmountAll();
});

/** Texty přemýšlení výchozího parťáka (Bára); jiné jméno a rod hlídá `assistantName.test.tsx`. */
const texts = { now: conversationTexts.thinking.now(defaultAssistant), took: (durationMs: number) => conversationTexts.thinking.took(durationMs, defaultAssistant) };
const { appearAfter, firstWordAfter, settle: settleMs, word } = motion.thinking;
const TURN = 'turn-1';
const THOUGHT = 'Mrknu do kalendáře.';
const SENTENCE = 'Zítra máš volno.';
const CARD = 'Pátek 30. října';
/** Od první myšlenky po sbalení, když odpověď přišla dřív: tři slova a 1,5 s. */
const PLAYED = firstWordAfter + 2 * word.step + settleMs;

const greeting = entry(1, 'assistant', 'Dobré ráno.');
const question = entry(2, 'tradesman', 'Co mám zítra?');
const sentence = entry(3, 'assistant', SENTENCE, TURN);
const card = { ...entry(3, 'assistant', null, TURN), kind: 'block', block: blockSamples.day } as ConversationEntry;

const elapse = async (ms: number, steps = Math.ceil(ms / 50)) => {
  for (let step = 0; step < steps; step++) await act(async () => vi.advanceTimersByTimeAsync(ms / steps));
};

/** Rozhovor, kde řemeslník právě napsal otázku; `stored()` jsou záznamy po pozdravu, jak přibývají. */
async function asked(initial: readonly ConversationEntry[] = [question]) {
  let stored = initial;
  const { screen, socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: stored.filter((row) => row.seq > Number(request.query.after_seq)) } }
      : { status: 200, body: page([greeting], { changes: null }) },
  );
  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] });
  const added = async (...rows: readonly ConversationEntry[]) => {
    stored = [...stored, ...rows];
    await act(async () => socket.emit({ type: 'entry_added', seq: rows.at(-1)?.seq ?? 0 }));
    await elapse(50);
  };
  const event = async (type: 'thinking_delta' | 'text_delta' | 'done' | 'error', fields: object = {}, turn = TURN) =>
    act(async () => socket.emit({ type: 'turn_event', turn_id: turn, event: { type, ...fields } as never }));
  await act(async () => socket.emit({ type: 'entry_added', seq: question.seq }));
  await elapse(50);
  const thought = (text = THOUGHT) => event('thinking_delta', { text });
  const trace = () => byType(screen, 'Pressable').filter((node) => node.props.accessibilityLabel?.startsWith('Přemýšlela'));
  const thinkingNow = () => textsOf(screen).includes(texts.now);

  return { screen, socket, added, event, thought, trace, thinkingNow };
}

it('koule přijde až po 0,4 s od věty; pak dýchá do první myšlenky', async () => {
  const { thinkingNow } = await asked();

  await elapse(appearAfter - 100);
  expect(thinkingNow()).toBe(false);

  await elapse(100);
  expect(thinkingNow()).toBe(true);
});

it('rychlá odpověď kouli ani neukáže a nic po ní nezůstane', async () => {
  const { screen, event, thinkingNow, trace } = await asked();

  await elapse(100);
  await event('text_delta', { text: SENTENCE });
  await elapse(1_000);

  expect(thinkingNow()).toBe(false);
  expect(trace()).toEqual([]);
  expect(said(screen)).toContain(SENTENCE);
});

it('myšlenka jde nad odpovědí slovo po slovu, celá najednou ji nikdo neuvidí', async () => {
  const { screen, thought } = await asked();
  await elapse(appearAfter);

  await thought();
  await elapse(firstWordAfter + 50);
  expect(textsOf(screen)).toContain('Mrknu');
  expect(textsOf(screen)).not.toContain('do');

  await elapse(word.step);
  expect(textsOf(screen)).toContain('do');
  expect(textsOf(screen)).not.toContain('kalendáře.');
});

it('odpověď počká do posledního slova a 1,5 s, potom přemýšlení uvolní místo', async () => {
  const { screen, event, thought, thinkingNow, trace } = await asked();
  await elapse(appearAfter);
  await thought();
  await elapse(100);
  await event('text_delta', { text: SENTENCE });

  await elapse(PLAYED - 300);
  expect(said(screen)).toEqual(['Dobré ráno.']);
  expect(thinkingNow()).toBe(true);

  await elapse(300);
  expect(thinkingNow()).toBe(false);
  expect(said(screen)).toContain(SENTENCE);
  expect(trace()).toHaveLength(1);
});

it('přechod živý → uložený je tentýž řádek, jen s přesným časem', async () => {
  const { added, event, thought, trace } = await asked();
  await elapse(2_000);
  await thought();
  await event('text_delta', { text: SENTENCE });
  await event('done', { stop_reason: 'end_turn' });
  await elapse(PLAYED);
  const before = trace()[0];
  expect(before?.props.accessibilityLabel).toBe(texts.took(2_050));

  await added({ ...sentence, thinking: { text: THOUGHT, duration_ms: 4_000 } });

  expect(trace()).toHaveLength(1);
  expect(trace()[0]).toBe(before);
  expect(trace()[0]?.props.accessibilityLabel).toBe(texts.took(4_000));
});

it('karta tahu počká a blok přišlý živě má čas z telefonu, dokud se den nenačte znovu', async () => {
  const { screen, added, event, thought, trace } = await asked();
  await elapse(2_000);
  await thought();
  await added(card);
  await event('done', { stop_reason: 'end_turn' });
  expect(textsOf(screen)).not.toContain(CARD);

  await elapse(PLAYED);

  expect(trace()[0]?.props.accessibilityLabel).toBe(texts.took(2_050));
  const shown = textsOf(screen);
  expect(shown.indexOf(texts.took(2_050))).toBeLessThan(shown.indexOf(CARD));
});

it('víc přemýšlení v tahu se přehraje za sebou a sbalí do jednoho řádku', async () => {
  const { screen, event, thought, thinkingNow, trace } = await asked();
  await thought();
  await event('done', { stop_reason: 'tool_call' });
  await elapse(500);
  await thought('Ještě faktury.');
  await event('text_delta', { text: SENTENCE });

  await elapse(PLAYED - 300);
  expect(thinkingNow()).toBe(true);
  expect(trace()).toEqual([]);

  await elapse(2_500);
  expect(thinkingNow()).toBe(false);
  expect(trace()).toHaveLength(1);

  const [toggle] = trace();
  if (toggle === undefined) throw new Error('chybí sbalený řádek');
  await tap(toggle);
  expect(textsOf(screen).find((text) => text.includes('Ještě faktury.'))).toContain(THOUGHT);
});

it('chyba tahu přemýšlení uklidí hned a sbalený řádek nezůstane', async () => {
  const { event, thought, thinkingNow, trace } = await asked();
  await thought();
  await elapse(1_000);

  await event('error', { message: 'Spadlo to.', retryable: false });
  await elapse(50);

  expect(thinkingNow()).toBe(false);
  expect(trace()).toEqual([]);
});

it('tah, který skončí bez textu i bloku, po doběhnutí nenechá nic', async () => {
  const { event, thought, thinkingNow, trace } = await asked();
  await elapse(appearAfter);
  await thought();
  await event('done', { stop_reason: 'end_turn' });

  await elapse(PLAYED);

  expect(thinkingNow()).toBe(false);
  expect(trace()).toEqual([]);
});

it('když tah zmlkne, přemýšlení nezůstane viset', async () => {
  const { thought, thinkingNow } = await asked();
  await thought();
  await elapse(DRAFT_SILENCE_MS - 100, 40);
  expect(thinkingNow()).toBe(true);

  await elapse(200, 4);
  expect(thinkingNow()).toBe(false);
});

it('po výpadku odpověď ze záznamu kolo ukončí a řádek je jeden', async () => {
  const { screen, socket, added, thought, thinkingNow, trace } = await asked();
  await elapse(appearAfter);
  await thought();
  await elapse(100);
  await act(async () => socket.dropped());
  await act(async () => socket.opened());
  await added({ ...sentence, thinking: { text: THOUGHT, duration_ms: 1_000 } });

  await elapse(PLAYED);

  expect(thinkingNow()).toBe(false);
  expect(said(screen)).toContain(SENTENCE);
  expect(trace()).toHaveLength(1);
});

it('po návratu do rozhovoru je přemýšlení uložené, sbalené a nic nedýchá', async () => {
  const stored = { ...entry(2, 'assistant', SENTENCE, TURN), thinking: { text: THOUGHT, duration_ms: 3_000 } };
  const { screen } = await open(() => ({ status: 200, body: page([stored], { changes: null }) }));

  expect(textsOf(screen)).toContain(texts.took(3_000));
  expect(textsOf(screen)).not.toContain(texts.now);
});

it('rychlá druhá věta: odpověď na první kouli neschová, ukáže se pro druhou', async () => {
  const { added, thinkingNow } = await asked();
  await elapse(appearAfter);
  expect(thinkingNow()).toBe(true);

  await added(entry(3, 'assistant', 'Hned to bude.', 'turn-0'), entry(4, 'tradesman', 'A co pozítří?'));
  await elapse(appearAfter + 100);

  expect(thinkingNow()).toBe(true);
});

it('věta během přehrávání dostane kouli po jeho konci a po tichu se nevrátí', async () => {
  const { added, event, thought, thinkingNow, trace } = await asked();
  await elapse(appearAfter);
  await thought();
  await event('text_delta', { text: SENTENCE });
  await added(entry(3, 'tradesman', 'A co pozítří?'));

  await elapse(PLAYED + appearAfter + 100);
  expect(thinkingNow()).toBe(true);
  expect(trace()).toHaveLength(1);

  await elapse(DRAFT_SILENCE_MS + 1_000, 40);
  expect(thinkingNow()).toBe(false);

  await elapse(1_000, 10);
  expect(thinkingNow()).toBe(false);
});

it('čtečka uslyší „Bára přemýšlí“ jednou, když kolo začne, i když se řádek překreslí', async () => {
  const { thought } = await asked();
  await elapse(appearAfter);
  await thought();
  await elapse(1_500);

  expect(nativeSystem.announcements.filter((said) => said === texts.now)).toHaveLength(1);
});

it('pod místností čtečka o přemýšlení mlčí a po návratu kolo nedohání', async () => {
  const { thought } = await asked();
  await act(async () => setScreenFocused(false));
  await elapse(appearAfter);
  await thought();
  await elapse(100);

  await act(async () => setScreenFocused(true));
  await elapse(100);

  expect(nativeSystem.announcements).not.toContain(texts.now);
});

it('hlavička během přemýšlení řekne „přemýšlí“ a pak zase „mlčí“', async () => {
  const { screen, event, thought } = await asked();
  expect(textsOf(screen)).toContain(orbStates.silent.word);
  await elapse(appearAfter);
  await thought();

  expect(textsOf(screen)).toContain(orbStates.thinkingBelow.word);
  expect(textsOf(screen)).not.toContain(orbStates.silent.word);

  await event('error', { message: 'Spadlo to.', retryable: false });
  await elapse(50);
  expect(textsOf(screen)).toContain(orbStates.silent.word);
});

it('karta počká, i když se přemýšlení přehrává déle než ticho', async () => {
  const long = Array.from({ length: 200 }, () => 'slovo').join(' ');
  const { screen, added, event, thought } = await asked();
  await elapse(appearAfter);
  await thought(long);
  await event('text_delta', { text: SENTENCE });
  await added(card);
  await event('done', { stop_reason: 'end_turn' });

  await elapse(DRAFT_SILENCE_MS + 1_000, 160);
  expect(textsOf(screen)).not.toContain(CARD);

  await elapse(25_000, 130);
  expect(textsOf(screen)).toContain(CARD);
});

it('kolo z dřívějšího tahu + nová věta + konec kola = koule pro novou větu', async () => {
  const { added, event, thought, thinkingNow } = await asked([]);
  await thought();
  await elapse(2_000);
  await added(entry(3, 'tradesman', 'A co pozítří?'));
  await event('text_delta', { text: SENTENCE });

  await elapse(PLAYED + appearAfter + 100);

  expect(thinkingNow()).toBe(true);
});

it('když je nejnovější odpověď, koule pod dřívější větou nezůstane: záznam nemá vazbu na otázku', async () => {
  const { added, thinkingNow } = await asked();
  await elapse(appearAfter);

  await added(entry(3, 'tradesman', 'A co pozítří?'), entry(4, 'assistant', 'Hned to bude.', 'turn-0'));
  await elapse(appearAfter + 100);

  expect(thinkingNow()).toBe(false);
});
