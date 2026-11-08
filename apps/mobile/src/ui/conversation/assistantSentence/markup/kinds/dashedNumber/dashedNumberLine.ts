import type { LineKind } from '@/ui/conversation/assistantSentence/markup/lineKind';

/**
 * Pomlčka před číslem: „- 500 Kč“ může být sleva, puntík by z ní udělal částku. Znak proto zůstane
 * vidět i pro čtečku; „- 10:00 obhlídka“ se tím nerozbije, jen má pomlčku místo puntíku.
 */
export const dashedNumberLine: LineKind = {
  pattern: /^\s*(-)\s+(\d.*)$/,
  mark: (written) => ({ shown: written, heardPrefix: `${written} ` }),
};
