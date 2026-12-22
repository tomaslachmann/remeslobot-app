import { useEffect, useRef } from 'react';
import { announce, announceAfterSpeech } from '@/ui/accessibility/useAnnouncement';
import { conversationTexts } from '@/conversation/conversationTexts';
import { showsThinking } from '@/conversation/thinking/placeThinking';
import { useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { heardSentence } from '@/ui/conversation/assistantSentence/markup/sentenceMarkup';
import type { CardRow, ConversationRow } from './conversationRows';

/**
 * Jediné místo pro věty Báry a příchod karet (výsledek návrhu ohlásí `useProposals`). VoiceOver nový
 * text sám neohlásí: dostane větu, až je uložená, a karty, které mají co říct (`cardsToAnnounce`),
 * řazené za rozběhlou řeč. Text řekne jednou: stejný text pod jiným klíčem je nová zpráva, návrat
 * k dřívější ne. Pod místností (`focused` je `false`) mlčí. Po návratu řekne poslední větu, starší
 * z překrytí nedohání, a řadí ji za rozběhlou řeč, ať nepřeruší ohlášení výsledku návrhu.
 * „Bára přemýšlí“ řekne jednou, když kolo začne, a řadí ho za rozběhlou řeč; kolo začaté pod místností nedohání.
 */
export function useSentenceAnnouncement(rows: readonly ConversationRow[], cards: readonly CardRow[], focused: boolean): void {
  const announced = useRef(new Set<string>());
  const behind = useRef(false);
  const finished = rows.findLast((row) => row.arriving && row.final);
  const key = finished?.key;
  const sentence = finished ? heardSentence(finished.text) : undefined;

  useEffect(() => {
    if (!focused) {
      behind.current = true;

      return;
    }
    const catchingUp = behind.current;
    behind.current = false;
    const once = (id: string, text: string, say: (text: string) => void) => {
      const said = `${id}:${text}`;
      if (announced.current.has(said)) return;
      announced.current.add(said);
      say(text);
    };
    if (key !== undefined && sentence) once(key, sentence, catchingUp ? announceAfterSpeech : announce);
    cards.forEach((card) => once(card.key, card.arrival, announceAfterSpeech));
  }, [cards, focused, key, sentence]);

  const thinking = showsThinking(rows);
  const wasThinking = useRef(false);
  const thinkingNow = conversationTexts.thinking.now(useAssistant());
  useEffect(() => {
    const started = thinking && !wasThinking.current;
    wasThinking.current = thinking;
    if (started && focused) announceAfterSpeech(thinkingNow);
  }, [focused, thinking, thinkingNow]);
}
