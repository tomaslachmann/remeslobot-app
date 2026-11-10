import { Text } from 'react-native';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, renderNative, rerenderNative, tap, textsOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { BottomSheet } from './BottomSheet';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const renderSheet = (visible: boolean, onClose = vi.fn()) =>
  renderNative(
    <BottomSheet visible={visible} title="Šuplík" onClose={onClose}>
      <></>
    </BottomSheet>,
  );

it('zavřený list nic neukáže; otevřený ukáže nadpis, který čtečka ohlásí jako nadpis', async () => {
  const sheet = await renderSheet(false);
  expect(byType(sheet, 'Modal')).toEqual([]);

  await rerenderNative(<BottomSheet visible title="Šuplík" onClose={vi.fn()} />);
  const header = visibleToReaderOf(sheet).find((node) => node.props.accessibilityRole === 'header');

  expect(textsOf(sheet)).toEqual(['Šuplík']);
  expect(header?.children).toEqual(['Šuplík']);
});

it.each([
  ['tlačítko Zavřít', (sheet: Awaited<ReturnType<typeof renderSheet>>) => tap(buttonNamed(sheet, 'Zavřít'))],
  ['ťuknutí do ztmavlého rozhovoru', (sheet: Awaited<ReturnType<typeof renderSheet>>) => byType(sheet, 'Pressable')[0].props.onPress()],
  ['systémové Zpět na Androidu', (sheet: Awaited<ReturnType<typeof renderSheet>>) => byType(sheet, 'Modal')[0].props.onRequestClose()],
  ['gesto zpět čtečky', (sheet: Awaited<ReturnType<typeof renderSheet>>) => visibleToReaderOf(sheet).find((node) => node.props.accessibilityViewIsModal)?.props.onAccessibilityEscape()],
])('%s list zavře', async (_way, close) => {
  const onClose = vi.fn();
  await close(await renderSheet(true, onClose));

  expect(onClose).toHaveBeenCalledTimes(1);
});

it('čtečka zůstane v listu a ztmavlý rozhovor ani úchyt nečte', async () => {
  const sheet = await renderSheet(true);
  const reachable = visibleToReaderOf(sheet);

  expect(reachable.some((node) => node.props.accessibilityViewIsModal === true)).toBe(true);
  expect(reachable.filter((node) => node.type === 'Pressable').map((node) => node.props.accessibilityLabel)).toEqual(['Zavřít']);
});

it('bez „Omezit pohyb“ list vyjede a rozhovor ztmavne animací', async () => {
  await renderSheet(true);

  expect(nativeSystem.timings).toBe(2);
});

it('s „Omezit pohyb“ je list hned na místě, bez animace', async () => {
  nativeSystem.reduceMotion = true;
  await renderSheet(true);

  expect(nativeSystem.timings).toBe(0);
});

it('obsah listu se posouvá a hlavička se zavřením stojí mimo posuv, ať při velkém písmu neuteče', async () => {
  const sheet = await renderNative(
    <BottomSheet visible title="Šuplík" onClose={vi.fn()}>
      <Text>Poslední dny</Text>
    </BottomSheet>,
  );
  const [scroll] = byType(sheet, 'ScrollView');
  const inScroll = (label: string) => scroll.queryAll((node) => node.props.accessibilityLabel === label).length;

  expect(textsOf(scroll)).toEqual(['Poslední dny']);
  expect([inScroll('Zavřít'), buttonNamed(sheet, 'Zavřít') !== undefined]).toEqual([0, true]);
});
