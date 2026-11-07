import { useEffect, useRef } from 'react';
import { announce } from '../../ui/accessibility/useAnnouncement';
import { blockTexts } from '../blocks/blockTexts';
import type { BlockRow, ConversationRow } from './conversationRows';

/** Text řekne čtečka jednou: stejný text pod jiným klíčem je nová zpráva, návrat k předchozí ne. */
function useAnnounceOnce(key: string | undefined, text: string | undefined): void {
  const announced = useRef<string | null>(null);

  useEffect(() => {
    if (key === undefined || !text) return;
    const sentence = `${key}:${text}`;
    if (announced.current === sentence) return;
    announced.current = sentence;
    announce(text);
  }, [key, text]);
}

/**
 * VoiceOver nový text sám neohlásí, čtečka dostane větu Báry, až je uložená. Tah jen s kartou žádnou
 * větu nemá: čtečka se stručně dozví, že karta přišla.
 */
export function useSentenceAnnouncement(rows: readonly ConversationRow[]): void {
  const finished = rows.findLast((row) => row.arriving && row.final);
  const hasSentence = ({ turnId }: BlockRow) => turnId !== null && rows.some((row) => row.view === 'assistant' && row.final && row.turnId === turnId);
  const card = rows.findLast((row): row is BlockRow => row.view === 'block' && row.fresh && !hasSentence(row));

  useAnnounceOnce(finished?.key, finished?.text.trim());
  useAnnounceOnce(card?.key, card ? blockTexts.arrived[card.block.type] : undefined);
}
