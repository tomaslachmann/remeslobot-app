import { useRef, useState } from 'react';
import { IdempotentWrite } from '@/api/idempotency/IdempotentWrite';
import { asRejection, isTemporaryFailure } from '@/api/rejection';
import type { Room } from '@/room/history/roomSource';
import type { ReplyMode, ReplyModeSource } from './replyModeSource';

/** „Mluvím jen já“ v místnosti: jestli platí, jestli se právě přepíná a proč se přepnutí nepovedlo. */
export type ReplyModeState = {
  readonly silent: boolean;
  readonly busy: boolean;
  readonly failure: string | null;
  readonly toggle: () => void;
};

/**
 * Přepínání „Mluvím jen já“ (#184, #182). Platí, co řekl server: přepínač se překlopí až s jeho odpovědí,
 * do té doby je neaktivní. Všechno je online (ADR 0043): bez spojení je to chyba a režim zůstává. Po výpadku
 * nebo chybě serveru přepnutí možná proběhlo, další ťuknutí na tentýž režim proto nese tentýž klíč; odmítnutí
 * je vyřízené a další ťuknutí je nová akce. Po přepnutí se místnost načte znovu (`onChanged`); dokud nepřijde,
 * platí režim z odpovědi. Místnost bez člověka režim nemá (`null`).
 */
export function useRoomReplyMode(room: Room | null, change: ReplyModeSource, newKey: () => string, onChanged: () => void): ReplyModeState | null {
  // Režim z odpovědi serveru platí, dokud obrazovka drží místnost, nad kterou se přepínalo.
  const [answered, setAnswered] = useState<{ readonly mode: ReplyMode; readonly over: Room } | null>(null);
  const [busy, setBusy] = useState(false);
  const [failure, setFailure] = useState<string | null>(null);
  const [write] = useState(() => new IdempotentWrite(newKey));
  const running = useRef(false);
  const tried = useRef<ReplyMode | null>(null);

  const stored = room?.reply_mode ?? null;
  if (room === null || stored === null) return null;
  const mode = answered !== null && answered.over === room ? answered.mode : stored;

  const toggle = async () => {
    if (running.current) return;
    const next: ReplyMode = mode === 'silent' ? 'normal' : 'silent';
    if (tried.current !== next) write.reset();
    tried.current = next;
    running.current = true;
    setBusy(true);
    setFailure(null);
    try {
      const changed = await write.run((key) => change(next, key.headers()));
      tried.current = null;
      setAnswered({ mode: changed.reply_mode ?? next, over: room });
      onChanged();
    } catch (error) {
      const rejection = asRejection(error);
      if (!isTemporaryFailure(rejection)) {
        write.reset();
        tried.current = null;
      }
      setFailure(rejection.message);
    } finally {
      running.current = false;
      setBusy(false);
    }
  };

  return { silent: mode === 'silent', busy, failure, toggle: () => void toggle() };
}
