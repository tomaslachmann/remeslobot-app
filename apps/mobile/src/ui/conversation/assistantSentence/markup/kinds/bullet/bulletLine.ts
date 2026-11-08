import type { LineKind } from '@/ui/conversation/assistantSentence/markup/lineKind';

/**
 * Odrážka „- text“ nebo „* text“: oko vidí puntík, čtečka jen text. „+“ záměrně ne: na začátku
 * řádku spíš znamená příplatek a zmizelo by ze sdělení.
 */
export const bulletLine: LineKind = {
  pattern: /^\s*([-*])\s+(.*)$/,
  mark: () => ({ shown: '•', heardPrefix: '' }),
};
