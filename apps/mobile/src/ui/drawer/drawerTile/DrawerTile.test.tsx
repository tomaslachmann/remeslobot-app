import { afterEach, expect, it, vi } from 'vitest';
import { byLabel, byType, readableOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { DrawerTile } from './DrawerTile';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

afterEach(unmountAll);

it('ťuknutí na dlaždici otevře část Šuplíku', async () => {
  const onPress = vi.fn();
  const tile = await renderNative(<DrawerTile icon="usersLine" title="Lidé" count="24 lidí" onPress={onPress} />);

  await tap(byLabel(tile, 'Lidé, 24 lidí'));

  expect(onPress).toHaveBeenCalledOnce();
});

it('dlaždice ukáže ikonu části, název a počet; čtečka ji přečte jako tlačítko', async () => {
  const tile = await renderNative(<DrawerTile icon="coinsLine" title="Peníze" count="dluží 2 375" onPress={vi.fn()} />);

  expect(textsOf(tile)).toEqual(['Peníze', 'dluží 2 375']);
  expect(byType(tile, 'Icon').map((icon) => icon.props.name)).toEqual(['coinsLine']);
  expect(readableOf(tile).map((node) => [node.props.accessibilityRole, node.props.accessibilityLabel])).toEqual([['button', 'Peníze, dluží 2 375']]);
});

it('značka „něco se děje“ je jen u části, kde se něco děje', async () => {
  const marked = await renderNative(<DrawerTile icon="coinsLine" title="Peníze" count="dluží 2 375" attention onPress={vi.fn()} />);
  const calm = await renderNative(<DrawerTile icon="tagLine" title="Ceník" count="14 položek" onPress={vi.fn()} />);

  expect(marked.queryAll((node) => node.props.testID === 'attentionMarker')).toHaveLength(1);
  expect(calm.queryAll((node) => node.props.testID === 'attentionMarker')).toHaveLength(0);
});

it('dlaždice bez ťuknutí není tlačítko, čtečka ji jen přečte', async () => {
  const tile = await renderNative(<DrawerTile icon="usersLine" title="Lidé" />);

  expect(readableOf(tile).map((node) => [node.type, node.props.accessibilityRole, node.props.accessibilityLabel])).toEqual([['View', undefined, 'Lidé']]);
  expect(byType(tile, 'Pressable')).toEqual([]);
});
