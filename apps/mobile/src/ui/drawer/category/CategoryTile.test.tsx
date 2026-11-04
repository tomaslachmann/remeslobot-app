import { afterEach, expect, it, vi } from 'vitest';
import { byType, renderNative, unmountAll, visibleToReaderOf } from '../../../testSupport/renderNative';
import { CategoryTile } from './CategoryTile';
import { categoryKinds, type CategoryName } from './categoryKinds';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);
vi.mock('../../icon/Icon', async () => (await import('../../../testSupport/nativeMock')).iconMock);

afterEach(unmountAll);

/** Ikony kategorií z návrhu „Dlaždice · kategorie“. */
const designIcons: Record<CategoryName, string> = {
  job: 'hammer',
  document: 'receipt',
  money: 'coins',
  appointment: 'calendar',
  people: 'users',
  reminder: 'bell',
  system: 'gear',
};

it('každá kategorie z registru má ikonu z návrhu', () => {
  expect(Object.keys(categoryKinds).sort()).toEqual(Object.keys(designIcons).sort());
});

it.each(Object.entries(designIcons) as [CategoryName, string][])('dlaždice kategorie %s ukáže ikonu %s', async (category, icon) => {
  const tile = await renderNative(<CategoryTile category={category} />);

  expect(byType(tile, 'Icon').map((each) => each.props.name)).toEqual([icon]);
});

it('dlaždice může nést jinou ikonu v barvě kategorie (banka v systému)', async () => {
  const tile = await renderNative(<CategoryTile category="system" icon="bank" />);

  expect(byType(tile, 'Icon').map((icon) => icon.props.name)).toEqual(['bank']);
});

it('dlaždice je ozdoba vedle názvu řádku, čtečka ji přeskočí', async () => {
  expect(visibleToReaderOf(await renderNative(<CategoryTile category="job" />))).toEqual([]);
});
