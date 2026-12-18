import { useRef, useState } from 'react';
import type { QuickReplyActions } from './QuickReplies';

/**
 * Ťuknutí na rychlou odpověď (#1817) pošle její text zprávou řemeslníka stejnou cestou jako lišta
 * (`sendText` z `useComposer`). Nabídka zmizí hned, ne až po odpovědi serveru; když zpráva neodejde,
 * vrátí se a jde ťuknout znovu. Po doručení ji skryje záznam, který přišel po zprávě Báry
 * (`quickRepliesPlacement`). `suppressed`: nabídka je skrytá, i když nic neodchází (připojená karta:
 * text z lišty by šel jako odpověď na ni, a možnost patří k otázce Báry).
 */
export function useQuickReplies(send: (text: string) => Promise<boolean>, suppressed: boolean): QuickReplyActions {
  const [sending, setSending] = useState(false);
  const running = useRef(false);

  const onReply = async (text: string) => {
    if (running.current || suppressed) return false;
    running.current = true;
    setSending(true);
    try {
      return await send(text);
    } finally {
      running.current = false;
      setSending(false);
    }
  };

  return { busy: sending || suppressed, onReply };
}
