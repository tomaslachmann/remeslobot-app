import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { nativeSystem, resetNativeSystem, setReduceMotion } from '../../../testSupport/nativeMock';
import { readableOf, renderNative, unmountAll } from '../../../testSupport/renderNative';
import { Orb } from './Orb';
import { orbStateNames, orbStates, type OrbState } from './orbStates';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('../../../testSupport/nativeMock')).svgMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const renderOrb = (state: OrbState) => renderNative(<Orb size="large" state={state} />);

it('s „Omezit pohyb“ se koule, která mluví, nehýbe: neotáčí se, nedýchá a velikost neanimuje', async () => {
  nativeSystem.reduceMotion = true;
  await renderOrb('speaking');

  expect(nativeSystem.loops.size).toBe(0);
  expect(nativeSystem.timings).toBe(0);
});

it.each<OrbState>(['speaking', 'hearing', 'holding'])('bez „Omezit pohyb“ se koule ve stavu %s otáčí a dýchá', async (state) => {
  await renderOrb(state);

  expect(nativeSystem.loops.size).toBe(2);
});

it.each<OrbState>(['silent', 'listening', 'awaitingConsent'])('koule ve stavu %s se neotáčí ani nedýchá', async (state) => {
  await renderOrb(state);

  expect(nativeSystem.loops.size).toBe(0);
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
