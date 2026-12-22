import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { nativeSystem, reactNativeMock, resetNativeSystem, setReduceMotion } from '@/testSupport/nativeMock';
import { readableOf, renderNative, unmountAll } from '@/testSupport/renderNative';
import { tomasAssistant } from '@/testSupport/fakeServer';
import { AssistantContext } from '@/ui/identity/assistant/assistantIdentity';
import { Orb } from './Orb';
import { orbStateNames, orbStates, type OrbState } from './orbStates';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);

beforeEach(resetNativeSystem);
afterEach(async () => {
  vi.restoreAllMocks();
  await unmountAll();
});

const renderOrb = (state: OrbState) => renderNative(<Orb size="large" state={state} />);

it('s „Omezit pohyb“ se koule, která mluví, nehýbe: neotáčí se, nedýchá a velikost neanimuje', async () => {
  nativeSystem.reduceMotion = true;
  await renderOrb('speaking');

  expect(nativeSystem.loops.size).toBe(0);
  expect(nativeSystem.timings).toBe(0);
});

it.each<OrbState>(['speaking', 'hearing', 'holding', 'thinking'])('bez „Omezit pohyb“ se koule ve stavu %s otáčí a dýchá', async (state) => {
  await renderOrb(state);

  expect(nativeSystem.loops.size).toBe(2);
});

it.each<OrbState>(['silent', 'listening', 'awaitingConsent'])('koule ve stavu %s se neotáčí ani nedýchá', async (state) => {
  await renderOrb(state);

  expect(nativeSystem.loops.size).toBe(0);
});

const breathRanges = (state: OrbState) => {
  const interpolate = vi.spyOn(reactNativeMock.Animated.Value.prototype, 'interpolate');

  return renderOrb(state).then(() => interpolate.mock.calls.map(([config]) => config.outputRange).filter(([from]) => typeof from === 'number'));
};

it.each<OrbState>(['speaking', 'hearing', 'holding'])('stav %s dýchá dál z klidu o 7 % a hned', async (state) => {
  const delay = vi.spyOn(reactNativeMock.Animated, 'delay');

  expect(await breathRanges(state)).toContainEqual([1, 1.07]);
  expect(delay).not.toHaveBeenCalled();
});

it('přemýšlející koule dýchá 0,92–1,08 a začne až po půl vteřině', async () => {
  const delay = vi.spyOn(reactNativeMock.Animated, 'delay');

  expect(await breathRanges('thinking')).toContainEqual([0.92, 1.08]);
  expect(delay).toHaveBeenCalledWith(500);
});

it('koule, která nedýchá, stojí na své velikosti i ve stavu, který dýchá pod ní', async () => {
  nativeSystem.reduceMotion = true;

  expect(await breathRanges('thinking')).toEqual([[1, 1]]);
});

it('zapnutí „Omezit pohyb“ za běhu kouli zastaví', async () => {
  await renderOrb('speaking');
  await act(async () => setReduceMotion(true));

  expect(nativeSystem.loops.size).toBe(0);
});

it.each(orbStateNames)('čtečka přečte kouli ve stavu %s jako obrázek „Bára“ se slovem stavu', async (state) => {
  const [orb] = readableOf(await renderOrb(state));

  expect(orb.props).toMatchObject({ accessibilityRole: 'image', accessibilityLabel: `Bára, ${orbStates[state].word}` });
});

it('čtečka přečte jméno parťáka firmy i u koule mimo hlavičku (#457)', async () => {
  const screen = await renderNative(
    <AssistantContext.Provider value={tomasAssistant}>
      <Orb size="signature" />
    </AssistantContext.Provider>,
  );

  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toContain('Tomáš, mlčí');
});
