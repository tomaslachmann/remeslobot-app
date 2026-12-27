import type { ComponentType } from 'react';
import type { Assistant } from '@/ui/identity/assistant/assistantIdentity';
import { conversationKind } from './conversation/conversationKind';
import { searchKind } from './search/searchKind';

/** Druh lišty: nápověda v poli, co stojí na jeho začátku a jak daleko od okraje. */
export type AskBarKind = {
  /** Nápověda v prázdném poli; jméno parťáka firmy skloňuje z `Assistant` (#457); čtečka ji čte jako popisek pole. */
  readonly placeholder: (assistant: Assistant) => string;
  readonly Leading: ComponentType;
  readonly paddingStart: number;
  /** Strop zvětšení nápovědy v prázdném poli: dlouhá nápověda se nevejde a systém by ji zmenšil a posadil nízko. */
  readonly placeholderMaxScale: number;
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
