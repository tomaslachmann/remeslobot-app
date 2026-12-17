import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { readableOf, renderNative, textsOf, unmountAll } from '@/testSupport/renderNative';
import { orbStateNames, orbStates } from '@/ui/identity/orb/orbStates';
import { BaraPresence } from './BaraPresence';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

it.each(orbStateNames)('Bára ve stavu %s ukáže jméno a slovo stavu', async (state) => {
  expect(textsOf(await renderNative(<BaraPresence state={state} />))).toEqual(['Bára', orbStates[state].word]);
});

it.each(orbStateNames)('čtečka přečte Báru ve stavu %s jednou, koule uvnitř nezazní zvlášť', async (state) => {
  const presence = await renderNative(<BaraPresence state={state} />);

  expect(readableOf(presence).map((node) => node.props.accessibilityLabel)).toEqual([`Bára, ${orbStates[state].word}`]);
});

it('Bára, která mlčí, může místo slova stavu říct podtitul; čtečka přečte i ten', async () => {
  const presence = await renderNative(<BaraPresence state="silent" restingWord="jsi pryč do pátku" />);

  expect(textsOf(presence)).toEqual(['Bára', 'jsi pryč do pátku']);
  expect(readableOf(presence).map((node) => node.props.accessibilityLabel)).toEqual(['Bára, jsi pryč do pátku']);
});

it('když Bára mluví, podtitul ustoupí: stav má vždy své slovo', async () => {
  const presence = await renderNative(<BaraPresence state="speaking" restingWord="jsi pryč do pátku" />);

  expect(textsOf(presence)).toEqual(['Bára', orbStates.speaking.word]);
});
