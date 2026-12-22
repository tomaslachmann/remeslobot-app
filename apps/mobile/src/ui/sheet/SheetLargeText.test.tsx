import { Text } from 'react-native';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, renderNative, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { BottomSheet } from './BottomSheet';

const fontScale = vi.hoisted(() => ({ value: 1 }));

vi.mock('react-native', async () => {
  const mock = (await import('@/testSupport/nativeMock')).reactNativeMock;

  return { ...mock, useWindowDimensions: () => ({ width: 390, height: 844, scale: 3, fontScale: fontScale.value }) };
});
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(resetNativeSystem);
afterEach(() => {
  fontScale.value = 1;
  return unmountAll();
});

const renderSheet = () =>
  renderNative(
    <BottomSheet visible title="Dvořák Jaroslav" onClose={vi.fn()}>
      <Text>Obsah</Text>
    </BottomSheet>,
  );

const titleNodes = (sheet: Awaited<ReturnType<typeof renderSheet>>) => visibleToReaderOf(sheet).filter((node) => node.props.accessibilityRole === 'header');

it('při velkém písmu se nadpis posouvá s obsahem a v pevné hlavičce zůstane jen zavření, které nic nepřekrývá', async () => {
  fontScale.value = 3;
  const sheet = await renderSheet();
  const [scroll] = byType(sheet, 'ScrollView');
  const [title] = titleNodes(sheet);

  expect(titleNodes(sheet)).toHaveLength(1);
  expect(scroll.queryAll((node) => node === title)).toHaveLength(1);
  expect(scroll.queryAll((node) => node.props.accessibilityLabel === 'Zavřít')).toHaveLength(0);
  expect(buttonNamed(sheet, 'Zavřít')).toBeDefined();
});

it('nadpis nejde zvětšit nad násobek, při kterém by se jméno lámalo uprostřed slova', async () => {
  fontScale.value = 3;
  const [title] = titleNodes(await renderSheet());

  expect(title.props.maxFontSizeMultiplier).toBe(1.6);
});

it('při běžném písmu zůstává nadpis v pevné hlavičce vedle zavření', async () => {
  const sheet = await renderSheet();
  const [scroll] = byType(sheet, 'ScrollView');
  const [title] = titleNodes(sheet);

  expect(scroll.queryAll((node) => node === title)).toHaveLength(0);
});
