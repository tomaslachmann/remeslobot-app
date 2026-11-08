import { useEffect, useRef } from 'react';
import { announce, announceAfterSpeech } from '@/ui/accessibility/useAnnouncement';
import type { CardRow, ConversationRow } from './conversationRows';

/**
 * Jediné místo pro věty Báry a příchod karet (výsledek návrhu ohlásí `useProposals`). VoiceOver nový
 * text sám neohlásí: dostane větu, až je uložená, a karty, které mají co říct (`cardsToAnnounce`),
 * řazené za rozběhlou řeč. Text řekne jednou: stejný text pod jiným klíčem je nová zpráva, návrat
 * k dřívější ne. Pod místností (`focused` je `false`) mlčí a co neřekla, řekne po návratu.
 */
export function useSentenceAnnouncement(rows: readonly ConversationRow[], cards: readonly CardRow[], focused: boolean): void {
  const announced = useRef(new Set<string>());
  const finished = rows.findLast((row) => row.arriving && row.final);
  const key = finished?.key;
  const sentence = finished?.text.trim();

  useEffect(() => {
    if (!focused) return;
    const once = (id: string, text: string, say: (text: string) => void) => {
      const said = `${id}:${text}`;
      if (announced.current.has(said)) return;
      announced.current.add(said);
      say(text);
    };
    if (key !== undefined && sentence) once(key, sentence, announce);
    cards.forEach((card) => once(card.key, card.arrival, announceAfterSpeech));
  }, [cards, focused, key, sentence]);
}
