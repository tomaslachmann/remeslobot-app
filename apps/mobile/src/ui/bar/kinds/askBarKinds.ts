import type { ComponentType } from 'react';
import { conversationKind } from './conversation/conversationKind';
import { searchKind } from './search/searchKind';

/** Druh lišty: nápověda v poli, co stojí na jeho začátku a jak daleko od okraje. */
export type AskBarKind = {
  /** Nápověda v prázdném poli; čtečka ji čte jako popisek pole. */
  readonly placeholder: string;
  readonly Leading: ComponentType;
  readonly paddingStart: number;
};

/**
 * Registr druhů lišty „Zeptej se Báry“. Lišta je všude stejná (pole 52 a mikrofon 52); liší
 * se jen začátek pole a nápověda. Nový druh = nový modul a záznam tady.
 */
export const askBarKinds = {
  conversation: conversationKind,
  search: searchKind,
} as const satisfies Record<string, AskBarKind>;

export type AskBarKindName = keyof typeof askBarKinds;
