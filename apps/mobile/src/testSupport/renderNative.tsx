import { act, type ReactElement } from 'react';
import { createRoot, type Root, type TestInstance } from 'test-renderer';

declare global {
  var IS_REACT_ACT_ENVIRONMENT: boolean;
}

const mounted: Root[] = [];

/** Vykreslí prvek a počká na efekty (dotaz na „Omezit pohyb“, ohlášení). */
export async function renderNative(element: ReactElement): Promise<TestInstance> {
  globalThis.IS_REACT_ACT_ENVIRONMENT = true;
  const root = createRoot();
  mounted.push(root);
  await act(async () => root.render(element));

  return root.container;
}

/** Vykreslí znovu s novými vlastnostmi do posledního kořene. */
export async function rerenderNative(element: ReactElement) {
  await act(async () => mounted.at(-1)?.render(element));
}

/** Odpojí všechno vykreslené (do `afterEach`). */
export async function unmountAll() {
  await act(async () => mounted.splice(0).forEach((root) => root.unmount()));
}

/** Prvky daného hostitelského typu (`View`, `Text`, `Icon`). */
export const byType = (container: TestInstance, type: string) => container.queryAll((node) => node.type === type);

/** Texty, které komponenta ukáže (obsah prvků `Text`). */
export const textsOf = (container: TestInstance) => byType(container, 'Text').flatMap((node) => node.children.filter((child) => typeof child === 'string'));

const ancestry = (node: TestInstance) => {
  const chain: TestInstance[] = [];
  for (let current: TestInstance | null = node; current; current = current.parent) chain.push(current);
  return chain;
};

const hidesFromReader = (node: TestInstance) => node.props.accessibilityElementsHidden === true || node.props.importantForAccessibility === 'no-hide-descendants';

/**
 * Předek, přes kterého se čtečka k prvku nedostane: skrývá potomky, nebo je sám `accessible`
 * (na iOS takový prvek své potomky slučuje do sebe a čtečka je jednotlivě nevidí).
 */
const closesToReader = (ancestor: TestInstance) => hidesFromReader(ancestor) || ancestor.props.accessible === true;

/**
 * Prvky, ke kterým se čtečka dostane: prvek ani předek nejsou pro čtečku skryté a žádný předek
 * není `accessible` (prvek `accessible` sám dostupný je, jeho vnitřek ne).
 */
export const visibleToReaderOf = (container: TestInstance) =>
  container.queryAll((node) => typeof node.type === 'string' && !hidesFromReader(node) && !ancestry(node).slice(1).some(closesToReader));

/** Co čtečka přečte: prvky `accessible` (každý jako jeden celek), ke kterým se dostane. */
export const readableOf = (container: TestInstance) => visibleToReaderOf(container).filter((node) => node.props.accessible === true);

/** Prvky, které chytí dotyk: ani ony, ani žádný předek nemají `pointerEvents="none"`. */
export const touchableOf = (container: TestInstance) => container.queryAll((node) => typeof node.type === 'string' && !ancestry(node).some((each) => each.props.pointerEvents === 'none'));

/** Tlačítko s popiskem, na které jde ťuknout (`accessibilityRole="button"`). */
export const buttonNamed = (container: TestInstance, label: string | RegExp) =>
  touchableOf(container).find((node) => node.props.accessibilityRole === 'button' && (typeof label === 'string' ? node.props.accessibilityLabel === label : label.test(String(node.props.accessibilityLabel))));

/** Prvek, který čtečka přečte s daným popiskem (řádek, odkaz, dlaždice); `undefined`, když tam není. */
export const byLabel = (container: TestInstance, label: string) => visibleToReaderOf(container).find((node) => node.props.accessibilityLabel === label);

/** Prvky, které čtečka přečte s popiskem, i ty, které nejsou `accessible` výslovně (tlačítko vedle řádku). */
export const labelledOf = (container: TestInstance) => visibleToReaderOf(container).filter((node) => node.props.accessibilityLabel);

/**
 * Ťukne na prvek jako prst: prvek pod `pointerEvents="none"` prst nechytí (chyba testu), vypnutý
 * (`disabled`) stisk nepustí, stejně jako `Pressable`.
 */
export async function tap(target: TestInstance | undefined) {
  if (!target) throw new Error('Prvek, na který se má ťuknout, není vidět.');
  const root = ancestry(target).at(-1) ?? target;
  if (!touchableOf(root).includes(target)) throw new Error('Na prvek prst nedosáhne (`pointerEvents="none"`).');
  await act(async () => {
    if (!target.props.disabled) target.props.onPress();
  });
}
