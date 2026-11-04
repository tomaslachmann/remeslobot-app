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

/** Prvky, které čtečka přečte jako jeden celek (`accessible`). */
export const accessibleOf = (container: TestInstance) => container.queryAll((node) => node.props.accessible === true);
