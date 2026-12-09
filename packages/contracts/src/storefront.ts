/** Kdo zprávu napsal: člen firmy sám, nebo parťák (ten je AI). */
export type StorefrontAuthor = { kind: 'assistant' | 'tradesman'; name: string };

/** Události živé výlohy (`events/storefront.json`): stav psaní a celé doručené zprávy s autorem. */
export type StorefrontEvent =
  | { type: 'typing'; active: boolean }
  | { type: 'message'; id: string; text: string; cursor: string; author: StorefrontAuthor; quickReplies?: string[] };
