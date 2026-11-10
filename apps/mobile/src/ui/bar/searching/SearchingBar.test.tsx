import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { nativeSystem, resetNativeSystem, setReduceMotion } from '@/testSupport/nativeMock';
import { buttonNamed, byType, renderNative, rerenderNative, textsOf, tap, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { SearchingBar } from './SearchingBar';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

it('ukáže větu, kde Bára hledá, a čtečka ji ohlásí; koule nezazní zvlášť', async () => {
  const bar = await renderNative(<SearchingBar status="Hledám v Dokladech…" />);

  expect(textsOf(bar)).toEqual(['Hledám v Dokladech…']);
  expect(nativeSystem.announcements).toEqual(['Hledám v Dokladech…']);
  expect(visibleToReaderOf(bar).map((node) => node.props.accessibilityLabel)).not.toContain('Bára, přemýšlí');
});

it('když Bára řekne další větu, lišta ji ukáže a čtečka ohlásí; stejná věta podruhé nezazní', async () => {
  const bar = await renderNative(<SearchingBar status="Hledám v Dokladech…" />);
  await rerenderNative(<SearchingBar status="Hledám v Dokladech…" />);
  await rerenderNative(<SearchingBar status="Dívám se na faktury Nováka." />);

  expect(textsOf(bar)).toEqual(['Dívám se na faktury Nováka.']);
  expect(nativeSystem.announcements).toEqual(['Hledám v Dokladech…', 'Dívám se na faktury Nováka.']);
});

it('do lišty nejde psát ani nic stisknout, dokud Bára hledá', async () => {
  const bar = await renderNative(<SearchingBar status="Hledám v Dokladech…" />);

  expect(byType(bar, 'TextInput')).toEqual([]);
  expect(visibleToReaderOf(bar).filter((node) => node.props.accessibilityRole === 'button')).toEqual([]);
});

it('s křížkem je „Zrušit hledání“ tlačítko, které hledání zruší; věta se kvůli němu nemění', async () => {
  const onCancel = vi.fn();
  const bar = await renderNative(<SearchingBar status="Hledám v Dokladech…" onCancel={onCancel} />);

  expect(textsOf(bar)).toEqual(['Hledám v Dokladech…']);
  expect(visibleToReaderOf(bar).filter((node) => node.props.accessibilityRole === 'button').map((node) => node.props.accessibilityLabel)).toEqual(['Zrušit hledání']);

  await tap(buttonNamed(bar, 'Zrušit hledání'));

  expect(onCancel).toHaveBeenCalledTimes(1);
});

it('zrušení je na cestě: křížek nejde ťuknout podruhé', async () => {
  const onCancel = vi.fn();
  const bar = await renderNative(<SearchingBar status="Hledám v Dokladech…" onCancel={onCancel} cancelling />);

  expect(buttonNamed(bar, 'Zrušit hledání')?.props.accessibilityState).toEqual({ disabled: true });

  await tap(buttonNamed(bar, 'Zrušit hledání'));

  expect(onCancel).not.toHaveBeenCalled();
});

it('s velkým písmem se věta nezkracuje', async () => {
  const bar = await renderNative(<SearchingBar status="Hledám v tom, co jsem udělala…" />);

  expect(byType(bar, 'Text').map((text) => [text.props.numberOfLines, text.props.allowFontScaling, text.props.maxFontSizeMultiplier])).toEqual([[undefined, undefined, undefined]]);
});

it('při „Omezit pohyb“ se koule nehýbe', async () => {
  setReduceMotion(true);
  await renderNative(<SearchingBar status="Hledám v Dokladech…" />);

  expect(nativeSystem.loops.size).toBe(0);
});
