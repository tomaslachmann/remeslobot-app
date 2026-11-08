import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { nativeSystem, resetNativeSystem, setReduceMotion } from '@/testSupport/nativeMock';
import { renderNative, unmountAll } from '@/testSupport/renderNative';
import { ThinkingOrb } from './ThinkingOrb';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

it('přemýšlející koule dýchá, otáčí se a kolem ní běží dvě vlny halo', async () => {
  await renderNative(<ThinkingOrb />);

  expect(nativeSystem.loops.size).toBe(4);
});

it('s „Omezit pohyb“ koule stojí a vlny nejsou', async () => {
  nativeSystem.reduceMotion = true;
  await renderNative(<ThinkingOrb />);

  expect(nativeSystem.loops.size).toBe(0);
});

it('zapnutí „Omezit pohyb“ za běhu všechno zastaví', async () => {
  await renderNative(<ThinkingOrb />);
  await act(async () => setReduceMotion(true));

  expect(nativeSystem.loops.size).toBe(0);
});
