import { createContext, createElement, type ReactNode } from 'react';
import { resetProvidedServices } from './servicesMock';

/**
 * Napodobený systém pro test komponent bez nativní části: „Omezit pohyb“ a jeho posluchači,
 * ohlášení čtečky a animace, které právě běží (smyčky a jednorázové přechody).
 */
export const nativeSystem = {
  reduceMotion: false,
  listeners: [] as ((enabled: boolean) => void)[],
  announcements: [] as string[],
  loops: new Set<object>(),
  timings: 0,
  /** Přechody, které obrazovka požádala router udělat (`routerMock`). */
  navigations: [] as { method: 'push' | 'replace'; href: unknown }[],
};

/** Výchozí stav systému před každým testem, včetně služeb podstrčených přes `provideServices`. */
export function resetNativeSystem() {
  resetProvidedServices();
  Object.assign(nativeSystem, { reduceMotion: false, listeners: [], announcements: [], loops: new Set(), timings: 0, navigations: [] });
}

/** Zapne nebo vypne „Omezit pohyb“ za běhu, jako přepnutí v nastavení systému. */
export function setReduceMotion(enabled: boolean) {
  nativeSystem.reduceMotion = enabled;
  nativeSystem.listeners.forEach((listener) => listener(enabled));
}

class Value {
  constructor(public value: number) {}
  setValue(value: number) {
    this.value = value;
  }
  interpolate() {
    return {};
  }
}

type PressableProps = {
  children?: ReactNode | ((state: { pressed: boolean }) => ReactNode);
  style?: unknown;
  [prop: string]: unknown;
};

/** `Pressable` jako hostitelský prvek: styl a obsah dané funkcí dostanou stav „nezmáčknuto“; klik je `props.onPress()`. */
function Pressable({ children, style, ...props }: PressableProps) {
  const idleState = { pressed: false };
  return createElement('Pressable', { ...props, style: typeof style === 'function' ? style(idleState) : style }, typeof children === 'function' ? children(idleState) : children);
}

const idle = () => ({ start: () => undefined, stop: () => undefined });

/**
 * `react-native` pro `vi.mock`: prvky jsou hostitelské typy se jménem (`View`, `Text`),
 * takže test čte jejich vlastnosti; systémové služby jdou přes `nativeSystem`.
 */
export const reactNativeMock = {
  ActivityIndicator: 'ActivityIndicator',
  AccessibilityInfo: {
    isReduceMotionEnabled: () => Promise.resolve(nativeSystem.reduceMotion),
    addEventListener: (_event: string, listener: (enabled: boolean) => void) => {
      nativeSystem.listeners.push(listener);
      return { remove: () => nativeSystem.listeners.splice(nativeSystem.listeners.indexOf(listener), 1) };
    },
    announceForAccessibility: (message: string) => nativeSystem.announcements.push(message),
  },
  Animated: {
    Value,
    View: 'Animated.View',
    timing: () => ({ start: () => (nativeSystem.timings += 1), stop: () => undefined }),
    /** Řada spustí a zastaví své části (smyčka v řadě se tak počítá do `loops`). */
    sequence: (animations: { start: () => void; stop: () => void }[]) => ({
      start: () => animations.forEach((animation) => animation.start()),
      stop: () => animations.forEach((animation) => animation.stop()),
    }),
    delay: idle,
    multiply: () => ({}),
    loop: () => {
      const loop = { start: () => nativeSystem.loops.add(loop), stop: () => nativeSystem.loops.delete(loop) };
      return loop;
    },
  },
  KeyboardAvoidingView: 'KeyboardAvoidingView',
  Modal: 'Modal',
  Platform: { OS: 'ios' },
  ScrollView: 'ScrollView',
  Easing: { linear: () => 0, ease: () => 0, inOut: () => () => 0, out: () => () => 0, bezier: () => () => 0 },
  Pressable,
  StyleSheet: { create: <T,>(styles: T) => styles, absoluteFill: {} },
  Text: 'Text',
  TextInput: 'TextInput',
  View: 'View',
  useWindowDimensions: () => ({ width: 390, height: 844, scale: 3, fontScale: 1 }),
};

const svgElement = (name: string) => (props: { children?: ReactNode }) => createElement(name, props);

/** `react-native-svg` pro `vi.mock`: kresba koule jako hostitelské prvky. */
export const svgMock = Object.fromEntries(
  ['Svg', 'Circle', 'Defs', 'FeGaussianBlur', 'Filter', 'G', 'Path', 'RadialGradient', 'Stop'].map((name) => [name === 'Svg' ? 'default' : name, svgElement(name)]),
);

/** `ui/icon/Icon` pro `vi.mock`: ikona jako hostitelský prvek `Icon`, test čte její `name`. */
export const iconMock = { Icon: (props: object) => createElement('Icon', props) };

/** `react-native-safe-area-context` pro `vi.mock`: obrazovka bez výřezů displeje. */
export const safeAreaMock = {
  SafeAreaView: 'SafeAreaView',
  useSafeAreaInsets: () => ({ top: 0, right: 0, bottom: 0, left: 0 }),
};

/** `expo-router/react-navigation` pro `vi.mock`: obrazovka mimo navigaci, bez hlavičky. */
export const navigationMock = { HeaderHeightContext: createContext<number | undefined>(undefined) };

const router = {
  push: (href: unknown) => nativeSystem.navigations.push({ method: 'push', href }),
  replace: (href: unknown) => nativeSystem.navigations.push({ method: 'replace', href }),
  back: () => undefined,
};

/** `expo-router` pro `vi.mock`: router zapíše přechody do `nativeSystem.navigations`. */
export const routerMock = { useRouter: () => router };
