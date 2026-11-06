import { useEffect, useRef } from 'react';
import { announce } from '../../ui/accessibility/useAnnouncement';
import type { ConversationRow } from './conversationRows';

/**
 * VoiceOver nový text sám neohlásí, čtečka dostane celou hotovou větu Báry. Každou jednou: rozepsaná
 * odpověď a její záznam jsou tatáž věta (stejný klíč), stejný text v dalším tahu je nová věta.
 */
export function useSentenceAnnouncement(rows: readonly ConversationRow[]): void {
  const finished = rows.findLast((row) => row.arriving && row.final);
  const key = finished?.key;
  const text = finished?.text.trim();
  const announced = useRef<string | null>(null);

  useEffect(() => {
    if (key === undefined || !text) return;
    const sentence = `${key}:${text}`;
    if (announced.current === sentence) return;
    announced.current = sentence;
    announce(text);
  }, [key, text]);
}
