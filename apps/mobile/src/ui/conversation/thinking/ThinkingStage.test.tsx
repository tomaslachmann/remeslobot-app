import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { nativeSystem, reactNativeMock, resetNativeSystem } from '@/testSupport/nativeMock';
import { readableOf, renderNative, textsOf, unmountAll } from '@/testSupport/renderNative';
import { ThinkingStage } from './ThinkingStage';
import { thoughtWords } from './thoughtWords';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);

const LABEL = 'Bára přemýšlí';
const THOUGHT = 'Mrknu do kalendáře, jestli tam něco je.';
const render = (thought: string, moving = true) => renderNative(<ThinkingStage label={LABEL} thought={thought} words={thoughtWords(thought, Date.now(), 0, moving)} />);
const wait = (ms: number) => act(async () => vi.advanceTimersByTimeAsync(ms));
/** Po jednom slově: každé čeká na vykreslení předchozího. */
const playToEnd = async () => {
  for (let step = 0; step < 40; step++) await wait(250);
};
const shownWords = (screen: Awaited<ReturnType<typeof render>>) => textsOf(screen).filter((text) => text !== LABEL);

beforeEach(() => {
  vi.useFakeTimers();
  vi.setSystemTime(new Date('2026-11-09T09:00:00Z'));
  resetNativeSystem();
});
afterEach(async () => {
  await unmountAll();
  vi.useRealTimers();
});

it('bez textu ukáže kouli s popiskem a čtečka přečte jen popisek', async () => {
  const screen = await render('');

  expect(textsOf(screen)).toEqual([LABEL]);
  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual([LABEL]);
});

it('text přibývá slovo po slovu, ne najednou', async () => {
  const screen = await render(THOUGHT);

  expect(shownWords(screen)).toEqual(['Mrknu']);
  await wait(250);
  expect(shownWords(screen)).toEqual(['Mrknu', 'do']);
  await wait(250);
  expect(shownWords(screen)).toEqual(['Mrknu', 'do', 'kalendáře,']);
});

it('nová část vystřídá předchozí: starý řádek odjíždí a starší už vidět není', async () => {
  const screen = await render('Jedna dva tři, čtyři pět šest, sedm osm');

  await playToEnd();

  expect(shownWords(screen)).toEqual(['čtyři', 'pět', 'šest,', 'sedm', 'osm']);
  expect(shownWords(screen)).not.toContain('Jedna');
});

it('při výměně řádku je předchozí řádek vidět od prvního vykreslení, neproblikne', async () => {
  const screen = await render('Jedna dva tři, čtyři pět');
  await wait(250);
  await wait(250);
  const created = vi.spyOn(reactNativeMock.Animated, 'Value');

  await wait(700);

  expect(shownWords(screen)).toEqual(['Jedna', 'dva', 'tři,', 'čtyři']);
  expect(created.mock.calls.filter(([start]) => start === 1)).toHaveLength(3);
  created.mockRestore();
});

it('čtečka přečte celé přemýšlení jednou, ne po slovech, a o začátku ji uvědomí jednou', async () => {
  const screen = await render(THOUGHT);
  await playToEnd();

  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual([`${LABEL}: ${THOUGHT}`]);
  expect(nativeSystem.announcements).toEqual([LABEL]);
});

it('s „Omezit pohyb“ je text hned a nic se nehýbe', async () => {
  nativeSystem.reduceMotion = true;
  const screen = await render('Krátká věta tady', false);

  expect(shownWords(screen)).toEqual(['Krátká', 'věta', 'tady']);
  expect(nativeSystem.loops.size).toBe(0);
  expect(nativeSystem.timings).toBe(0);
});

it('s „Omezit pohyb“ dvě stejná slova v řádku nevadí: klíč je pozice', async () => {
  const error = vi.spyOn(console, 'error');
  nativeSystem.reduceMotion = true;
  const screen = await render('do do do', false);

  expect(shownWords(screen)).toEqual(['do', 'do', 'do']);
  expect(error).not.toHaveBeenCalled();
  error.mockRestore();
});

it('po odpojení nezůstane žádný běžící časovač ani animace', async () => {
  await render(THOUGHT);
  await unmountAll();

  expect(vi.getTimerCount()).toBe(0);
  expect(nativeSystem.loops.size).toBe(0);
  expect(nativeSystem.transitions.size).toBe(0);
});
