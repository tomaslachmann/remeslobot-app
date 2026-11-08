import { createContext, createElement, Fragment, useImperativeHandle, useRef, useSyncExternalStore, type ReactElement, type ReactNode, type Ref } from 'react';
import { resetProvidedServices } from './servicesMock';

/**
 * Napodobený systém pro test komponent bez nativní části: „Omezit pohyb“ a jeho posluchači,
 * ohlášení čtečky a animace, které právě běží (smyčky a jednorázové přechody).
 */
export const nativeSystem = {
  reduceMotion: false,
  listeners: [] as ((enabled: boolean) => void)[],
  announcements: [] as string[],
  /** Ohlášení s volbou `queue`: čtečka je řekne až po rozběhlé řeči. */
  queuedAnnouncements: [] as string[],
  loops: new Set<object>(),
  /** Jednorázové přechody (`Animated.timing`), které běží: `start` přidá, `stop` odebere. */
  transitions: new Set<object>(),
  /** Kolik přechodů se kdy spustilo. */
  timings: 0,
  /** Kolikrát aplikace schovala splash screen (`routerMock`). */
  splashHides: 0,
  /** Přechody, které obrazovka požádala router udělat (`routerMock`). */
  navigations: [] as { method: 'push' | 'navigate' | 'replace' | 'back'; href?: unknown }[],
  /** Obrazovka je nahoře zásobníku (`useIsFocused`). */
  screenFocused: true,
  /** Kdo poslouchá změnu fokusu obrazovky (`useIsFocused`). */
  focusListeners: [] as (() => void)[],
  /** Stav aplikace, jak ho čte `AppState.currentState`. */
  appState: 'active' as 'active' | 'background',
  /** Kdo poslouchá změny stavu aplikace (`AppState`). */
  appStateListeners: [] as ((status: string) => void)[],
  /** Kolikrát seznam nativně sjel na konec (`getNativeScrollRef().scrollToEnd`). */
  scrollsToEnd: 0,
  /** Kam seznam sjel na řádek (`scrollToIndex`). */
  scrollsToIndex: [] as { index: number; viewPosition?: number }[],
  /** Kam seznam skočil (`scrollToOffset`). */
  scrollsToOffset: [] as { offset: number }[],
  /** Komu poslala obrazovka událost čtečky (`sendAccessibilityEvent`). */
  accessibilityEvents: [] as { node: unknown; type: string }[],
  /** Kdo poslouchá klávesnici (`Keyboard.addListener`). */
  keyboardListeners: [] as { event: string; listener: () => void }[],
  /** O kolik je obrazovka odsunutá od horního okraje okna (`useSafeAreaFrame`). */
  screenTop: 0,
};

/** Výchozí stav systému před každým testem, včetně služeb podstrčených přes `provideServices`. */
export function resetNativeSystem() {
  resetProvidedServices();
  Object.assign(nativeSystem, { reduceMotion: false, appState: 'active', appStateListeners: [], listeners: [], announcements: [], queuedAnnouncements: [], loops: new Set(), transitions: new Set(), timings: 0, splashHides: 0, navigations: [], screenFocused: true, focusListeners: [], scrollsToEnd: 0, scrollsToIndex: [], scrollsToOffset: [], accessibilityEvents: [], keyboardListeners: [], screenTop: 0 });
}

/** Klávesnice dojela na své místo. */
export function keyboardDidShow() {
  keyboardEvent('keyboardDidShow');
}

/** Klávesnice se zavřela. */
export function keyboardDidHide() {
  keyboardEvent('keyboardDidHide');
}

function keyboardEvent(name: string) {
  nativeSystem.keyboardListeners.filter(({ event }) => event === name).forEach(({ listener }) => listener());
}

/** Aplikace přejde do popředí nebo pozadí, jako přepnutí aplikací v telefonu. */
export function setAppState(status: 'active' | 'background') {
  nativeSystem.appState = status;
  nativeSystem.appStateListeners.forEach((listener) => listener(status));
}

/** Jiná obrazovka překryje tuhle (`false`), nebo se k ní uživatel vrátí (`true`). */
export function setScreenFocused(focused: boolean) {
  nativeSystem.screenFocused = focused;
  nativeSystem.focusListeners.forEach((listener) => listener());
}

/** Zapne nebo vypne „Omezit pohyb“ za běhu, jako přepnutí v nastavení systému. */
export function setReduceMotion(enabled: boolean) {
  nativeSystem.reduceMotion = enabled;
  nativeSystem.listeners.forEach((listener) => listener(enabled));
}

type InterpolationConfig = { inputRange: readonly number[]; outputRange: readonly (number | string)[]; extrapolate?: 'clamp' | 'extend' };

class Value {
  constructor(public value: number) {}
  setValue(value: number) {
    this.value = value;
  }
  interpolate(config: InterpolationConfig) {
    return new Interpolation(this, config);
  }
}

/**
 * Výsledek `interpolate`: `current` je číslo, které by nativní strana právě vykreslila
 * (lineárně po úsecích, s `extrapolate: 'clamp'` sevřené na krajích), test tak přečte,
 * jestli je karta vidět.
 */
class Interpolation {
  constructor(
    private readonly source: Value,
    private readonly config: InterpolationConfig,
  ) {}

  get current() {
    const { inputRange, outputRange, extrapolate } = this.config;
    const [first, last] = [inputRange[0], inputRange[inputRange.length - 1]];
    const input = extrapolate === 'clamp' ? Math.min(Math.max(this.source.value, first), last) : this.source.value;
    const end = inputRange.findIndex((edge, index) => index > 0 && input <= edge);
    const segment = (end === -1 ? inputRange.length - 1 : end) - 1;
    const [from, to] = [Number(outputRange[segment]), Number(outputRange[segment + 1])];

    return from + ((to - from) * (input - inputRange[segment])) / (inputRange[segment + 1] - inputRange[segment]);
  }
}

/** Přechod, který test zastihne uprostřed: po spuštění stojí hodnota v půli cesty k cíli. */
function timing(value: Value, { toValue }: { toValue: number }) {
  const transition = {
    start: () => {
      nativeSystem.timings += 1;
      nativeSystem.transitions.add(transition);
      value.setValue((value.value + toValue) / 2);
    },
    stop: () => nativeSystem.transitions.delete(transition),
  };
  return transition;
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
    sendAccessibilityEvent: (node: unknown, type: string) => nativeSystem.accessibilityEvents.push({ node, type }),
    announceForAccessibilityWithOptions: (message: string, options: { queue?: boolean }) => {
      nativeSystem.announcements.push(message);
      if (options.queue) nativeSystem.queuedAnnouncements.push(message);
    },
  },
  AppState: {
    get currentState() {
      return nativeSystem.appState;
    },
    addEventListener: (_event: string, listener: (status: string) => void) => {
      nativeSystem.appStateListeners.push(listener);
      return { remove: () => nativeSystem.appStateListeners.splice(nativeSystem.appStateListeners.indexOf(listener), 1) };
    },
  },
  Animated: {
    Value,
    View: 'Animated.View',
    timing,
    /** Řada spustí a zastaví své části (smyčka v řadě se tak počítá do `loops`). */
    sequence: (animations: { start: () => void; stop: () => void }[]) => ({
      start: () => animations.forEach((animation) => animation.start()),
      stop: () => animations.forEach((animation) => animation.stop()),
    }),
    delay: idle,
    add: () => ({}),
    multiply: () => ({}),
    loop: () => {
      const loop = { start: () => nativeSystem.loops.add(loop), stop: () => nativeSystem.loops.delete(loop) };
      return loop;
    },
  },
  Keyboard: {
    addListener: (event: string, listener: () => void) => {
      nativeSystem.keyboardListeners.push({ event, listener });

      return { remove: () => (nativeSystem.keyboardListeners = nativeSystem.keyboardListeners.filter((each) => each.listener !== listener)) };
    },
  },
  KeyboardAvoidingView: 'KeyboardAvoidingView',
  Modal: 'Modal',
  Platform: { OS: 'ios' },
  ScrollView: 'ScrollView',
  FlatList,
  Easing: { linear: () => 0, ease: () => 0, inOut: () => () => 0, out: () => () => 0, bezier: () => () => 0 },
  Pressable,
  StyleSheet: { create: <T,>(styles: T) => styles, absoluteFill: {}, hairlineWidth: 0.33 },
  Text: 'Text',
  TextInput: 'TextInput',
  View: 'View',
  useWindowDimensions: () => ({ width: 390, height: 844, scale: 3, fontScale: 1 }),
};

type FlatListProps = {
  data: readonly unknown[];
  renderItem: (info: { item: unknown; index: number }) => ReactElement | null;
  keyExtractor: (item: unknown, index: number) => string;
  ListHeaderComponent?: ReactElement | null;
  onScroll?: (event: ReturnType<typeof scrollEventAt>) => void;
  onContentSizeChange?: (width: number, height: number) => void;
  ref?: Ref<unknown>;
  [prop: string]: unknown;
};

/** Napodobený seznam: výřez 600 bodů, obsah výchozí 4000 bodů (vyšší než obrazovka). */
export const listGeometry = { width: 390, content: 4000, viewport: 600 };

/** Událost posunu seznamu na `y` od horního okraje obsahu výšky `content`. */
export const scrollEventAt = (y: number, content = listGeometry.content) => ({
  nativeEvent: {
    contentOffset: { x: 0, y },
    contentSize: { width: listGeometry.width, height: content },
    layoutMeasurement: { width: listGeometry.width, height: listGeometry.viewport },
  },
});

/**
 * `FlatList` jako hostitelský prvek `FlatList` se záhlavím a všemi položkami (test čte jeho
 * `onScroll`, `onLayout` a `onContentSizeChange`). Nativní `scrollToEnd` posun zapíše a jako
 * skutečný seznam ho ohlásí událostí posunu dole; obsah, který se vejde do výřezu, se neposune.
 */
function FlatList({ data, renderItem, keyExtractor, ListHeaderComponent = null, ref, ...props }: FlatListProps) {
  const items = data.map((item, index) => createElement(Fragment, { key: keyExtractor(item, index) }, renderItem({ item, index })));
  const content = useRef(0);
  const onContentSizeChange = (width: number, height: number) => {
    content.current = height;
    props.onContentSizeChange?.(width, height);
  };
  useImperativeHandle(ref, () => ({
    getNativeScrollRef: () => ({
      scrollToEnd: () => {
        nativeSystem.scrollsToEnd++;
        if (content.current > listGeometry.viewport) props.onScroll?.(scrollEventAt(content.current - listGeometry.viewport, content.current));
      },
    }),
    scrollToIndex: ({ index, viewPosition }: { index: number; viewPosition?: number }) => nativeSystem.scrollsToIndex.push({ index, ...(viewPosition === undefined ? {} : { viewPosition }) }),
    scrollToOffset: ({ offset }: { offset: number }) => nativeSystem.scrollsToOffset.push({ offset }),
  }));

  return createElement('FlatList', { ...props, onContentSizeChange }, ListHeaderComponent, ...items);
}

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
  SafeAreaProvider: ({ children }: { children: ReactNode }) => children,
  useSafeAreaInsets: () => ({ top: 0, right: 0, bottom: 0, left: 0 }),
  useSafeAreaFrame: () => ({ x: 0, y: nativeSystem.screenTop, width: 390, height: 844 }),
};

/** `expo-router/react-navigation` pro `vi.mock`: obrazovka mimo navigaci, bez hlavičky. */
export const navigationMock = { HeaderHeightContext: createContext<number | undefined>(undefined) };

const router = {
  push: (href: unknown) => nativeSystem.navigations.push({ method: 'push', href }),
  navigate: (href: unknown) => nativeSystem.navigations.push({ method: 'navigate', href }),
  replace: (href: unknown) => nativeSystem.navigations.push({ method: 'replace', href }),
  back: () => nativeSystem.navigations.push({ method: 'back' }),
};

const subscribeToFocus = (listener: () => void) => {
  nativeSystem.focusListeners.push(listener);

  return () => void nativeSystem.focusListeners.splice(nativeSystem.focusListeners.indexOf(listener), 1);
};

/** Zásobník jako hostitelské prvky: test kořenového rozvržení čte `guard` a `name` tras. */
const Stack = Object.assign(({ children }: { children: ReactNode }) => createElement('Stack', null, children), {
  Screen: (props: { name: string }) => createElement('StackScreen', props),
  Protected: (props: { guard: boolean; children: ReactNode }) => createElement('StackProtected', props),
});

const SplashScreen = {
  preventAutoHideAsync: async () => true,
  hide: () => void nativeSystem.splashHides++,
};

/**
 * `expo-router` pro `vi.mock`: router zapíše přechody do `nativeSystem.navigations`, fokus čte
 * `setScreenFocused`, splash screen počítá `nativeSystem.splashHides`.
 */
export const routerMock = { useRouter: () => router, useIsFocused: () => useSyncExternalStore(subscribeToFocus, () => nativeSystem.screenFocused), Stack, SplashScreen };
