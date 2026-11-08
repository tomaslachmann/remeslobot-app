import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { byType, renderNative, rerenderNative, unmountAll } from '@/testSupport/renderNative';
import { ScreenKeyboardAvoidingView } from './ScreenKeyboardAvoidingView';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);

const avoider = (screen: Awaited<ReturnType<typeof renderNative>>) => byType(screen, 'KeyboardAvoidingView')[0];
const bottomMargin = (screen: Awaited<ReturnType<typeof renderNative>>) => avoider(screen)?.props.style[1].marginBottom;

beforeEach(resetNativeSystem);
afterEach(unmountAll);

it('obrazovka pod lištou přičte k výpočtu klávesnice svůj odsun od horního okraje okna', async () => {
  nativeSystem.screenTop = 46;
  const screen = await renderNative(<ScreenKeyboardAvoidingView behavior="padding" />);

  expect(avoider(screen)?.props).toMatchObject({ behavior: 'padding', keyboardVerticalOffset: 46 });
});

it('bez lišty je posun nulový a výška obrazovky se nemění', async () => {
  const screen = await renderNative(<ScreenKeyboardAvoidingView behavior="padding" />);

  expect(avoider(screen)?.props.keyboardVerticalOffset).toBe(0);
  expect(bottomMargin(screen)).toBe(0);
});

it('příchod i odchod lišty změní výšku ve stejném renderu jako posun, aby se klávesnice přepočítala', async () => {
  const screen = await renderNative(<ScreenKeyboardAvoidingView behavior="padding" />);

  nativeSystem.screenTop = 46;
  await rerenderNative(<ScreenKeyboardAvoidingView behavior="padding" />);
  expect(avoider(screen)?.props.keyboardVerticalOffset).toBe(46);
  expect(bottomMargin(screen)).toBeGreaterThan(0);

  nativeSystem.screenTop = 0;
  await rerenderNative(<ScreenKeyboardAvoidingView behavior="padding" />);
  expect(avoider(screen)?.props.keyboardVerticalOffset).toBe(0);
  expect(bottomMargin(screen)).toBe(0);
});

it('styl od obrazovky zůstane', async () => {
  const fill = { flex: 1 };
  const screen = await renderNative(<ScreenKeyboardAvoidingView style={fill} />);

  expect(avoider(screen)?.props.style[0]).toBe(fill);
});
