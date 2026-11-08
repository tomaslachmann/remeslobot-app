import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { nativeSystem, resetNativeSystem, setReduceMotion } from '@/testSupport/nativeMock';
import { byType, readableOf, renderNative, rerenderNative, textsOf, unmountAll } from '@/testSupport/renderNative';
import { motion } from '@/ui/theme';
import { AssistantSentence } from './AssistantSentence';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);

const { firstAfter, step, afterClause, afterSentence, tail } = motion.sentenceWord;

beforeEach(() => {
  resetNativeSystem();
  vi.useFakeTimers();
});
afterEach(async () => {
  await unmountAll();
  vi.useRealTimers();
});

const say = (text: string, complete = true, onDone?: () => void) => (
  <AssistantSentence assistantName="Bára" text={text} spoken={{ complete, onDone }} />
);

const open = async (element: Parameters<typeof renderNative>[0]) => {
  const screen = await renderNative(element);
  await act(async () => vi.advanceTimersByTime(0));

  return screen;
};

const pass = (ms: number) => act(async () => vi.advanceTimersByTime(ms));

/** Kolik přechodů slov se spustilo: co ho nemá, je zatím neviditelné. */
const started = () => nativeSystem.timings;

/** Průhlednost slov, jak je právě kreslí nativní strana. */
const looks = (screen: TestInstance) => byType(screen, 'Animated.View').map((node) => node.props.style.opacity.value);

it('slova přicházejí v tempu návrhu a po čárce i tečce se čeká déle', async () => {
  await open(say('Dnes, zítra. Pak'));

  expect(started()).toBe(0);
  await pass(firstAfter);
  expect(started()).toBe(1);
  await pass(step + afterClause - 1);
  expect(started()).toBe(1);
  await pass(1);
  expect(started()).toBe(2);
  await pass(step + afterSentence - 1);
  expect(started()).toBe(2);
  await pass(1);
  expect(started()).toBe(3);
});

it('všechna známá slova stojí na místě od začátku, jen ještě nejsou vidět', async () => {
  const screen = await open(say('Dnes máš volno'));

  expect(textsOf(screen)).toEqual(['Dnes', 'máš', 'volno']);
  expect(looks(screen)).toEqual([0, 0, 0]);
});

it('rozepsané slovo ze streamu se neukáže, dokud není celé', async () => {
  const screen = await open(say('Dnes má', false));
  expect(textsOf(screen)).toEqual(['Dnes']);

  await rerenderNative(say('Dnes máš ', false));
  expect(textsOf(screen)).toEqual(['Dnes', 'máš']);
});

it('kousky ze streamu tempo nezrychlí ani nezdrží', async () => {
  await open(say('Dnes ', false));

  await pass(firstAfter - 1);
  await rerenderNative(say('Dnes máš ', false));
  await pass(1);
  expect(started()).toBe(1);
  for (const text of ['Dnes máš volno ', 'Dnes máš volno a ', 'Dnes máš volno a nic ']) await rerenderNative(say(text, false));
  await pass(step);
  expect(started()).toBe(2);
});

it('zalomení řádku v textu zůstává a čtečka slyší celou větu najednou', async () => {
  const screen = await open(say('Zítra:\n\n13:00 obhlídka'));

  expect(textsOf(screen)).toEqual(['Zítra:', '13:00', 'obhlídka']);
  expect(screen.queryAll((node) => node.props.accessibilityLabel === 'Bára: Zítra:\n\n13:00 obhlídka')).toHaveLength(1);
});

it('hlásí konec až po doběhnutí hotového textu, rozepsaný text konec nemá', async () => {
  const onDone = vi.fn();
  await open(say('Dnes ', false, onDone));

  await pass(10_000);
  expect(onDone).not.toHaveBeenCalled();

  await rerenderNative(say('Dnes volno', true, onDone));
  await pass(step);
  expect(started()).toBe(2);
  await pass(step + tail - 1);
  expect(onDone).not.toHaveBeenCalled();
  await pass(1);
  expect(onDone).toHaveBeenCalledTimes(1);
});

it('s Omezit pohyb je věta vidět hned a nic se nehýbe', async () => {
  nativeSystem.reduceMotion = true;
  const onDone = vi.fn();
  const screen = await open(say('Dnes máš volno', true, onDone));
  await pass(0);

  expect(started()).toBe(0);
  expect(looks(screen)).toEqual([1, 1, 1]);
  expect(onDone).toHaveBeenCalledTimes(1);
});

it('zapnutí Omezit pohyb za běhu dokončí větu v klidu', async () => {
  const screen = await open(say('Dnes máš volno'));
  await pass(firstAfter);

  await act(async () => setReduceMotion(true));

  expect(looks(screen)).toEqual([1, 1, 1]);
});

it('věta bez `spoken` stojí celá v jednom textu a bez animace', async () => {
  const screen = await open(<AssistantSentence assistantName="Bára" text="Dnes máš volno" />);
  await pass(10_000);

  expect(textsOf(screen)).toEqual(['Dnes máš volno']);
  expect(started()).toBe(0);
});

it('doběhnutá věta se po ztrátě `spoken` nepřeskládá a nespustí se znovu', async () => {
  const screen = await open(say('Dnes volno'));
  await pass(firstAfter);
  await pass(step);

  await rerenderNative(<AssistantSentence assistantName="Bára" text="Dnes volno" />);
  await pass(10_000);

  expect(textsOf(screen)).toEqual(['Dnes', 'volno']);
  expect(started()).toBe(2);
});

it('když se text změní jinak než doplněním, nová slova přijdou znovu v tempu a konec se ohlásí', async () => {
  const onDone = vi.fn();
  const screen = await open(say('Podívám se.', true, onDone));
  await pass(firstAfter);
  await pass(step + afterSentence);
  expect(looks(screen)).toHaveLength(2);
  await pass(step + afterSentence + tail);
  expect(onDone).toHaveBeenCalledTimes(1);

  await rerenderNative(say('Podívám ještě', true, onDone));
  expect(textsOf(screen)).toEqual(['Podívám', 'ještě']);
  expect(looks(screen)[1]).toBe(0);

  await pass(step);
  await pass(step + tail);
  expect(onDone).toHaveBeenCalledTimes(2);
});

it('věta, která se objevila celá a pak se na ni čeká, je dořečená hned', async () => {
  const onDone = vi.fn();
  await open(<AssistantSentence assistantName="Bára" text="Hotová věta." />);

  await rerenderNative(say('Hotová věta.', false, onDone));
  expect(onDone).not.toHaveBeenCalled();

  await rerenderNative(say('Hotová věta.', true, onDone));
  expect(onDone).toHaveBeenCalledTimes(1);
});

const noMarks = (screen: TestInstance) => expect(textsOf(screen).join(' ')).not.toMatch(/\*|^- /);

const list = 'Zítra:\n\n- **Pátek 6. 11.**: obhlídka\n1. **Metr**';
const heardList = 'Bára: Zítra:\n\nPátek 6. 11.: obhlídka\n1. Metr';

it('hotová zpráva ukáže tučné a seznam bez hvězdiček a čtečka přečte text bez značek', async () => {
  const screen = await open(<AssistantSentence assistantName="Bára" text={list} />);

  noMarks(screen);
  expect(textsOf(screen)).toEqual(['Zítra:', '•', 'Pátek 6. 11.', ': obhlídka', '1.', 'Metr']);
  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual([heardList]);
});

it('věta po slovech ukáže tučné a seznam stejně, čtečka slyší totéž co u hotové', async () => {
  const screen = await open(say(list));

  noMarks(screen);
  expect(textsOf(screen)).toEqual(['Zítra:', '•', 'Pátek', '6.', '11.', ':', 'obhlídka', '1.', 'Metr']);
  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual([heardList]);
});

it('rozepsaná značka ze streamu se neukáže', async () => {
  const screen = await open(say('Máš **Pátek', false));
  expect(textsOf(screen)).toEqual(['Máš']);

  await rerenderNative(say('Máš **Pátek 6. ', false));
  noMarks(screen);
  expect(textsOf(screen)).toEqual(['Máš', 'Pátek', '6.']);

  await rerenderNative(say('Máš **Pátek 6.** volno ', false));
  noMarks(screen);
  expect(textsOf(screen)).toEqual(['Máš', 'Pátek', '6.', 'volno']);
});

it('rozepsaná odrážka nemá pomlčku ani puntík, puntík přijde s prvním slovem', async () => {
  const screen = await open(say('Zítra:\n-', false));
  expect(textsOf(screen)).toEqual(['Zítra:']);

  await rerenderNative(say('Zítra:\n- ', false));
  expect(textsOf(screen)).toEqual(['Zítra:']);

  await rerenderNative(say('Zítra:\n- **Pátek ', false));
  expect(textsOf(screen)).toEqual(['Zítra:', '•', 'Pátek']);
  await pass(firstAfter);
  expect(looks(screen)).toEqual([expect.anything(), 0, 0]);
  await pass(step + afterClause);
  expect(started()).toBe(3);
});

it('uzavření značky nerozhodí tempo ani už viditelná slova', async () => {
  const screen = await open(say('**Pátek 6. ', false));
  await pass(firstAfter);
  expect(started()).toBe(1);

  await rerenderNative(say('**Pátek 6.** volno ', false));
  expect(started()).toBe(1);
  expect(looks(screen)[0]).not.toBe(0);
});

it('tempo se řídí slovem bez značek: tečka za zavřeným tučným počká jako po větě', async () => {
  await open(say('**Hotovo.** Dnes'));
  await pass(firstAfter);
  await pass(step + afterSentence - 1);
  expect(started()).toBe(1);
  await pass(1);
  expect(started()).toBe(2);
});

it('velké písmo nic nezkracuje: žádný text nemá strop řádků', async () => {
  const screen = await open(<AssistantSentence assistantName="Bára" text={list} />);

  expect(byType(screen, 'Text').filter((node) => node.props.numberOfLines !== undefined)).toEqual([]);
});
