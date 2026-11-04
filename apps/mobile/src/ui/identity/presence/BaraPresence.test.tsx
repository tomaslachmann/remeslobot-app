import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '../../../testSupport/nativeMock';
import { byType, renderNative, textsOf, unmountAll } from '../../../testSupport/renderNative';
import { orbStateNames, orbStates } from '../orb/orbStates';
import { BaraPresence } from './BaraPresence';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('../../../testSupport/nativeMock')).svgMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

it.each(orbStateNames)('Bára ve stavu %s ukáže jméno a slovo stavu; čtečka je přečte jednou', async (state) => {
  const presence = await renderNative(<BaraPresence state={state} />);
  const word = orbStates[state].word;

  const [row] = presence.children as TestInstance[];

  expect(textsOf(presence)).toEqual(['Bára', word]);
  expect(row.props).toMatchObject({ accessible: true, accessibilityLabel: `Bára, ${word}` });
});

it('koule uvnitř je pro čtečku skrytá, aby „Bára, mluví“ nezaznělo dvakrát', async () => {
  const presence = await renderNative(<BaraPresence state="speaking" />);
  const orb = byType(presence, 'Animated.View')[0];
  const hiding = orb.parent;

  expect(hiding?.props).toMatchObject({ accessibilityElementsHidden: true, importantForAccessibility: 'no-hide-descendants' });
});
