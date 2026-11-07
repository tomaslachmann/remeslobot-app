import type { BlockRow, ConversationRow } from './conversationRows';

/** Bára větu právě říká: objevuje se po slovech a ještě nedoběhla. */
export const isSpeaking = (row: ConversationRow, said: ReadonlyMap<string, string>) => row.arriving && said.get(row.key) !== row.text.trim();

/**
 * Karta až po větě (rozhodnutí zakladatele k #594): nová karta čeká, dokud Bára nedořekne větu
 * svého tahu, a když věta nepřijde vůbec, do konce tahu. Karta z otevření rozhovoru nečeká,
 * stejně jako blok mimo tah: ten nemá na co čekat.
 */
function isHeld(block: BlockRow, rows: readonly ConversationRow[], said: ReadonlyMap<string, string>, endedTurns: ReadonlySet<string>): boolean {
  if (!block.fresh || block.turnId === null) return false;
  const sentence = rows.findLast((row) => row.view === 'assistant' && row.turnId === block.turnId);
  if (sentence && isSpeaking(sentence, said)) return true;

  return sentence?.final !== true && !endedTurns.has(block.turnId);
}

/** Karty, které ještě nemají být vidět. */
export const heldBlocks = (rows: readonly ConversationRow[], said: ReadonlyMap<string, string>, endedTurns: ReadonlySet<string>): readonly BlockRow[] =>
  rows.filter((row): row is BlockRow => row.view === 'block' && isHeld(row, rows, said, endedTurns));
