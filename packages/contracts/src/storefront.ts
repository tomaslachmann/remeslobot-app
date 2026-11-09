/** Události živé výlohy (`events/storefront.json`): stav psaní a celé doručené zprávy. */
export type StorefrontEvent =
  | { type: 'typing'; active: boolean }
  | { type: 'message'; id: string; text: string; cursor: string };
