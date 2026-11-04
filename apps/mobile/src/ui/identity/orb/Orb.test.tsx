import { act } from 'react';
import { create, type ReactTestRenderer } from 'react-test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { Orb } from './Orb';
import type { OrbState } from './orbStates';

/**
 * Koule vykreslená přes React s napodobeným React Native: test vidí, které smyčky animace
 * běží a jestli se velikost stavu animuje. „Omezit pohyb“ se nastavuje jako v systému
 * (`AccessibilityInfo`), takže test hlídá i napojení koule na systém, ne jen čistou funkci.
 */
const system = vi.hoisted(() => ({
  reduceMotion: false,
  listeners: [] as ((enabled: boolean) => void)[],
  loops: new Set<object>(),
  timings: 0,
}));

vi.mock('react-native', () => {
  class Value {
    constructor(public value: number) {}
    setValue(value: number) {
      this.value = value;
    }
    interpolate() {
      return {};
    }
  }
  const animation = () => ({ start: () => undefined, stop: () => undefined });

  return {
    AccessibilityInfo: {
      isReduceMotionEnabled: () => Promise.resolve(system.reduceMotion),
      addEventListener: (_event: string, listener: (enabled: boolean) => void) => {
        system.listeners.push(listener);
        return { remove: () => system.listeners.splice(system.listeners.indexOf(listener), 1) };
      },
    },
    Animated: {
      Value,
      View: 'Animated.View',
      timing: () => ({ start: () => (system.timings += 1), stop: () => undefined }),
      sequence: animation,
      multiply: () => ({}),
      loop: () => {
        const loop = { start: () => system.loops.add(loop), stop: () => system.loops.delete(loop) };
        return loop;
      },
    },
    Easing: { linear: () => 0, ease: () => 0, inOut: () => () => 0, bezier: () => () => 0 },
    StyleSheet: { create: <T,>(styles: T) => styles },
    View: 'View',
  };
});

vi.mock('react-native-svg', () => ({
  default: 'Svg',
  Circle: 'Circle',
  Defs: 'Defs',
  FeGaussianBlur: 'FeGaussianBlur',
  Filter: 'Filter',
  G: 'G',
  Path: 'Path',
  RadialGradient: 'RadialGradient',
  Stop: 'Stop',
}));

declare global {
  var IS_REACT_ACT_ENVIRONMENT: boolean;
}

let renderer: ReactTestRenderer | undefined;

beforeEach(() => {
  globalThis.IS_REACT_ACT_ENVIRONMENT = true;
  Object.assign(system, { reduceMotion: false, listeners: [], loops: new Set(), timings: 0 });
});

afterEach(async () => {
  await act(async () => renderer?.unmount());
  renderer = undefined;
});

async function renderOrb(state: OrbState) {
  await act(async () => {
    renderer = create(<Orb size="large" state={state} />);
  });
}

it('s „Omezit pohyb“ se koule, která mluví, nehýbe: neotáčí se, nedýchá a velikost neanimuje', async () => {
  system.reduceMotion = true;
  await renderOrb('speaking');

  expect(system.loops.size).toBe(0);
  expect(system.timings).toBe(0);
});

it('bez „Omezit pohyb“ se koule, která mluví, otáčí a dýchá', async () => {
  await renderOrb('speaking');

  expect(system.loops.size).toBe(2);
});

it.each<OrbState>(['silent', 'listening', 'awaitingConsent'])('koule ve stavu %s se neotáčí ani nedýchá', async (state) => {
  await renderOrb(state);

  expect(system.loops.size).toBe(0);
});

it('zapnutí „Omezit pohyb“ za běhu kouli zastaví', async () => {
  await renderOrb('speaking');
  await act(async () => system.listeners.forEach((listener) => listener(true)));

  expect(system.loops.size).toBe(0);
});
