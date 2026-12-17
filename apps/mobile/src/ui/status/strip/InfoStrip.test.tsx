import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, renderNative, rerenderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { InfoStrip } from './InfoStrip';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

it('stav bez signálu ukáže větu s ikonou cloud-slash a čtečka ho ohlásí, jakmile se objeví', async () => {
  const strip = await renderNative(<InfoStrip kind="offline" message="Nejsi online. Ukazuju poslední stav." />);

  expect(textsOf(strip)).toEqual(['Nejsi online. Ukazuju poslední stav.']);
  expect(byType(strip, 'Icon').map((icon) => icon.props.name)).toEqual(['cloudSlash']);
  expect(nativeSystem.announcements).toEqual(['Nejsi online. Ukazuju poslední stav.']);
});

it('obecné upozornění má obecnou ikonu výstrahy, ne offline, a čtečka ho ohlásí', async () => {
  const strip = await renderNative(<InfoStrip kind="warning" message="Nejde to." />);

  expect(byType(strip, 'Icon').map((icon) => icon.props.name)).toEqual(['warningTriangle']);
  expect(nativeSystem.announcements).toEqual(['Nejde to.']);
});

it('změněné upozornění čtečka ohlásí znovu', async () => {
  await renderNative(<InfoStrip kind="warning" message="Nejsi online." />);
  await rerenderNative(<InfoStrip kind="warning" message="Zase online." />);

  expect(nativeSystem.announcements).toEqual(['Nejsi online.', 'Zase online.']);
});

it('informaci čtečka jen přečte, neohlásí ji', async () => {
  const strip = await renderNative(<InfoStrip kind="info" message="Horáková vidí tvoje i Bářiny zprávy." />);

  expect(textsOf(strip)).toEqual(['Horáková vidí tvoje i Bářiny zprávy.']);
  expect(byType(strip, 'Icon').map((icon) => icon.props.name)).toEqual(['eye']);
  expect(nativeSystem.announcements).toEqual([]);
});

it('odkaz na konci proužku jde ťuknout, čtečka ho přečte jako tlačítko', async () => {
  const onPress = vi.fn();
  const strip = await renderNative(<InfoStrip kind="absence" message="Jsi pryč." action={{ label: 'Ukončit', accessibilityLabel: 'Ukončit nepřítomnost', onPress }} />);

  await tap(buttonNamed(strip, 'Ukončit nepřítomnost'));

  expect(onPress).toHaveBeenCalledTimes(1);
  expect(byType(strip, 'Icon').map((icon) => icon.props.name)).toEqual(['airplane']);
  expect(nativeSystem.announcements).toEqual([]);
});

it('vypnutý odkaz stisk nepustí a čtečka ho přečte jako vypnutý', async () => {
  const onPress = vi.fn();
  const strip = await renderNative(<InfoStrip kind="absence" message="Jsi pryč." action={{ label: 'Ukončit', disabled: true, onPress }} />);
  const link = buttonNamed(strip, 'Ukončit');

  await tap(link);

  expect(onPress).not.toHaveBeenCalled();
  expect(link?.props.accessibilityState).toEqual({ disabled: true });
});
