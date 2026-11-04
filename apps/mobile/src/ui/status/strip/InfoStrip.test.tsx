import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { nativeSystem, resetNativeSystem } from '../../../testSupport/nativeMock';
import { byType, renderNative, rerenderNative, textsOf, unmountAll } from '../../../testSupport/renderNative';
import { InfoStrip } from './InfoStrip';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);
vi.mock('../../icon/Icon', async () => {
  const { createElement } = await import('react');
  return { Icon: (props: object) => createElement('Icon', props) };
});

beforeEach(resetNativeSystem);
afterEach(unmountAll);

it('upozornění ukáže větu s ikonou a čtečka ho ohlásí, jakmile se objeví', async () => {
  const strip = await renderNative(<InfoStrip kind="warning" message="Nejsi online. Ukazuju poslední stav." />);

  expect(textsOf(strip)).toEqual(['Nejsi online. Ukazuju poslední stav.']);
  expect(byType(strip, 'Icon').map((icon) => icon.props.name)).toEqual(['cloudSlash']);
  expect(nativeSystem.announcements).toEqual(['Nejsi online. Ukazuju poslední stav.']);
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
