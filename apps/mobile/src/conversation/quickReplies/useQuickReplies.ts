import { useRef, useState } from 'react';
import type { QuickReplyActions } from './QuickReplies';

/**
 * Ťuknutí na rychlou odpověď (#1817) pošle její text zprávou řemeslníka stejnou cestou jako lišta
 * (`send` z `useComposer`). Nabídka zmizí hned, ne až po odpovědi serveru; když zpráva neodejde,
 * vrátí se a jde ťuknout znovu. Za odeslání se nepovažuje nic víc: po doručení nabídku skryje
 * záznam, který přišel po zprávě Báry (`quickRepliesPlacement`).
 */
export function useQuickReplies(send: (text: string) => Promise<boolean>): QuickReplyActions {
  const [pending, setPending] = useState<string | null>(null);
  const running = useRef(false);

  const onReply = (rowKey: string, text: string) => {
    if (running.current) return;
    running.current = true;
    setPending(rowKey);
    void send(text).finally(() => {
      running.current = false;
      setPending(null);
    });
  };

  return { pending, onReply };
}
