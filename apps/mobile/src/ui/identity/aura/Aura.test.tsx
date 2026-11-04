import { afterEach, expect, it, vi } from 'vitest';
import { renderNative, touchableOf, unmountAll, visibleToReaderOf } from '../../../testSupport/renderNative';
import { Aura } from './Aura';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);

afterEach(unmountAll);

const renderAura = () => renderNative(<Aura at={new Date('2026-02-21T07:12:00+01:00')} />);

it('aura je jen ozdoba: čtečka ji přeskočí', async () => {
  expect(visibleToReaderOf(await renderAura())).toEqual([]);
});

it('dotyk aurou projde k obsahu pod ní', async () => {
  expect(touchableOf(await renderAura())).toEqual([]);
});
