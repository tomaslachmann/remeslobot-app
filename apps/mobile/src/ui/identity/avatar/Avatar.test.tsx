import { afterEach, expect, it, vi } from 'vitest';
import { accessibleOf, renderNative, textsOf, unmountAll } from '../../../testSupport/renderNative';
import { Avatar } from './Avatar';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);

afterEach(unmountAll);

it('avatar člověka ukáže jeho iniciály a čtečka přečte celé jméno jako obrázek', async () => {
  const avatar = await renderNative(<Avatar kind="person" personId="0192f0c1-7a3e-7000-8000-000000000003" initials="JH" name="Jana Horáková" size="small" />);

  expect(textsOf(avatar)).toEqual(['JH']);
  expect(accessibleOf(avatar).map((node) => node.props)).toEqual([expect.objectContaining({ accessibilityRole: 'image', accessibilityLabel: 'Jana Horáková' })]);
});

it('vlastní avatar ukáže iniciály bez ID člověka', async () => {
  const avatar = await renderNative(<Avatar kind="self" initials="FH" name="František Hájek (ty)" size="medium" />);

  expect(textsOf(avatar)).toEqual(['FH']);
  expect(accessibleOf(avatar)[0].props.accessibilityLabel).toBe('František Hájek (ty)');
});
