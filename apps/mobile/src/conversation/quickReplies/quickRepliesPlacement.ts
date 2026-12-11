import { quickRepliesOf, type ConversationEntry } from '@/conversation/conversationSource';
import type { Draft } from '@/conversation/stream/streamHandlers';

/**
 * Rychlé odpovědi (#1817) patří jen poslední zprávě dneška, a to zprávě Báry, a jen když po ní nepíše
 * další odpověď (`draft`). Poslední je jako na serveru: jakýkoli záznam řemeslníka (i příloha bez textu)
 * nebo záznam Báry s textem. Server je u starších nevrací, ale mezipaměť může držet starší stav, než
 * dorazí záznam, který nabídku přebil. Vrací funkci, která pro záznam řekne, jaké rychlé odpovědi má mít jeho řádek.
 */
export function quickRepliesPlacement(todayEntries: readonly ConversationEntry[], draft: Draft | null) {
  let last: ConversationEntry | null = null;
  for (const entry of todayEntries) if (entry.author === 'tradesman' || entry.text !== null) last = entry;

  return (entry: ConversationEntry): { readonly quickReplies?: readonly string[] } => {
    const replies = quickRepliesOf(entry);

    return entry === last && entry.author === 'assistant' && draft === null && replies.length > 0 ? { quickReplies: replies } : {};
  };
}
