import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '../../../testSupport/nativeMock';
import { readableOf, renderNative, textsOf, unmountAll } from '../../../testSupport/renderNative';
import { orbStateNames, orbStates } from '../orb/orbStates';
import { BaraPresence } from './BaraPresence';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('../../../testSupport/nativeMock')).svgMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

it.each(orbStateNames)('Bára ve stavu %s ukáže jméno a slovo stavu', async (state) => {
  expect(textsOf(await renderNative(<BaraPresence state={state} />))).toEqual(['Bára', orbStates[state].word]);
});

it.each(orbStateNames)('čtečka přečte Báru ve stavu %s jednou, koule uvnitř nezazní zvlášť', async (state) => {
  const presence = await renderNative(<BaraPresence state={state} />);

  expect(readableOf(presence).map((node) => node.props.accessibilityLabel)).toEqual([`Bára, ${orbStates[state].word}`]);
});
