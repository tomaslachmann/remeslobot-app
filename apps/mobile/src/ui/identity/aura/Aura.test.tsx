import { afterEach, expect, it, vi } from 'vitest';
import { renderNative, unmountAll } from '../../../testSupport/renderNative';
import { Aura } from './Aura';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);

afterEach(unmountAll);

it('aura je jen ozdoba: čtečka ji přeskočí a dotyk projde k obsahu pod ní', async () => {
  const [aura] = (await renderNative(<Aura at={new Date('2026-02-21T07:12:00+01:00')} />)).children as { props: object }[];

  expect(aura.props).toMatchObject({ pointerEvents: 'none', accessibilityElementsHidden: true, importantForAccessibility: 'no-hide-descendants' });
});
