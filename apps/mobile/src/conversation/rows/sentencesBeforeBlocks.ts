import type { ConversationEntry } from '@/conversation/conversationSource';

/**
 * Záznamy dne v pořadí na obrazovce. Server ukládá blok dřív než větu (nástroj běží před koncem
 * tahu), ale Bára nejdřív mluví a kartu podá pod větou: blok jde za poslední větu svého tahu.
 */
export function sentencesBeforeBlocks(entries: readonly ConversationEntry[]): readonly ConversationEntry[] {
  const lastSentence = new Map<string, number>();
  entries.forEach((entry, index) => {
    if (entry.turn_id !== null && entry.author === 'assistant' && entry.text !== null) lastSentence.set(entry.turn_id, index);
  });
  const placeOf = (entry: ConversationEntry, index: number) => {
    const sentence = entry.turn_id === null || entry.text !== null ? undefined : lastSentence.get(entry.turn_id);

    return sentence !== undefined && sentence > index ? sentence + 0.5 : index;
  };

  return entries
    .map((entry, index) => ({ entry, place: placeOf(entry, index) }))
    .sort((a, b) => a.place - b.place)
    .map(({ entry }) => entry);
}
