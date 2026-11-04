import { afterEach, expect, it, vi } from 'vitest';
import { byType, renderNative, unmountAll, visibleToReaderOf } from '../../../testSupport/renderNative';
import { CategoryTile } from './CategoryTile';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);
vi.mock('../../icon/Icon', async () => (await import('../../../testSupport/nativeMock')).iconMock);

afterEach(unmountAll);

it('dlaždice může nést jinou ikonu v barvě kategorie (banka v systému)', async () => {
  const tile = await renderNative(<CategoryTile category="system" icon="bank" />);

  expect(byType(tile, 'Icon').map((icon) => icon.props.name)).toEqual(['bank']);
});

it('dlaždice je ozdoba vedle názvu řádku, čtečka ji přeskočí', async () => {
  expect(visibleToReaderOf(await renderNative(<CategoryTile category="job" />))).toEqual([]);
});
