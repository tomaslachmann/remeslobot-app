import { heardSentence } from '@/ui/conversation/assistantSentence/markup/sentenceMarkup';
import { gapAfter, pauseAfter } from '@/ui/conversation/assistantSentence/spoken/wordReveal';
import { motion } from '@/ui/theme';

const { word: pace, lineMinWords } = motion.thinking;

/** Slovo přemýšlení: kdy se objeví (čas hodin) a na kterém viditelném řádku stojí. */
export type ThoughtWord = { readonly word: string; readonly at: number; readonly line: number };

/**
 * Rozvrh slov jedné myšlenky (návrh 35d): tempo drží čas, ne stream, text jednoho volání modelu
 * přijde celý najednou. Nový řádek začne po pauze v řeči, když ten dosavadní má aspoň
 * `lineMinWords` slov (rytmus, ne porozumění textu). `moving: false` („Omezit pohyb“): všechna
 * slova rovnou. Další myšlenka začíná na vlastním řádku (`firstLine`).
 */
export function thoughtWords(text: string, startsAt: number, firstLine: number, moving: boolean): readonly ThoughtWord[] {
  const words = heardSentence(text)
    .replaceAll('\n', ' ')
    .split(' ')
    .filter((word) => word !== '');
  const scheduled: ThoughtWord[] = [];
  let at = startsAt;
  let line = firstLine;
  let inLine = 0;
  words.forEach((word, index) => {
    const previous = words[index - 1];
    if (previous !== undefined) {
      at += moving ? gapAfter(previous, pace, word) : 0;
      if (pauseAfter(previous, pace, word) > 0 && inLine >= lineMinWords) {
        line += 1;
        inLine = 0;
      }
    }
    inLine += 1;
    scheduled.push({ word, at, line });
  });

  return scheduled;
}
