/** Kdo zprávu napsal: člen firmy sám, parťák (ten je AI), nebo zákazník výlohy (bez jména). */
export type StorefrontAuthor = { kind: 'assistant' | 'customer' | 'tradesman'; name: string };

/** Události živé výlohy (`events/storefront.json`): stav psaní a celé zprávy rozhovoru (odpovědi i zprávy zákazníka) s autorem. */
export type StorefrontEvent =
  | { type: 'typing'; active: boolean }
  | { type: 'message'; id: string; text: string; cursor: string; author: StorefrontAuthor; quickReplies?: string[] };
