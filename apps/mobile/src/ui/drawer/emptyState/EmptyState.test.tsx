import { afterEach, expect, it, vi } from 'vitest';
import { readableOf, renderNative, textsOf, unmountAll } from '../../../testSupport/renderNative';
import { EmptyState } from './EmptyState';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);

afterEach(unmountAll);

it('prázdná část ukáže, co chybí, a Bářinu větu, jak se naplní; čtečka je přečte spolu', async () => {
  const empty = await renderNative(<EmptyState title="Ceník je zatím prázdný" message="Řekni mi cenu, až ji budeš potřebovat." />);

  expect(textsOf(empty)).toEqual(['Ceník je zatím prázdný', 'Řekni mi cenu, až ji budeš potřebovat.']);
  expect(readableOf(empty).map((node) => node.props.accessibilityLabel)).toEqual(['Ceník je zatím prázdný. Řekni mi cenu, až ji budeš potřebovat.']);
});
