import { useRef, useState } from 'react';
import { IdempotentWrite } from '@/api/idempotency/IdempotentWrite';
import { isRejection, isTemporaryFailure, rejectionOf, type Rejection } from '@/api/rejection';
import type { RoomHistory } from '@/room/history/RoomHistory';
import type { Room, RoomMessage } from '@/room/history/roomSource';
import { hasText } from '@/ui/bar/field/hasText';
import { defaultChannel, offeredChannels, type WritableChannel } from './channel/writableChannels';

/** Co skladatel a „Vrátit“ ukazují a co jde udělat. */
export type ComposerState = {
  readonly text: string;
  readonly offered: readonly WritableChannel[];
  readonly channel: WritableChannel | null;
  readonly sending: boolean;
  readonly canSend: boolean;
  readonly undoing: ReadonlySet<string>;
  /** Proč poslední odeslání nebo vrácení neprošlo. */
  readonly failure: string | null;
  readonly changeText: (text: string) => void;
  readonly chooseChannel: (channel: WritableChannel) => void;
  readonly send: () => void;
  readonly undo: (message: RoomMessage) => void;
};

/**
 * Psaní zákazníkovi a vrácení čekající zprávy (#184). Všechno je online, nic nečeká ve frontě
 * (ADR 0043): bez spojení je odeslání chyba a text zůstane v poli. Text odejde přesně tak, jak
 * je napsaný. Druhé ťuknutí během odesílání nic nepošle (stav by se překreslil pozdě, hlídá to
 * `useRef`); opakování po výpadku nese tentýž klíč, změna textu nebo kanálu začne akci novou.
 * Vrácený text se vrátí do pole k opravě (rozhodnutí manažera k #180) a rozepsaný text nepřepíše.
 */
export function useRoomComposer(history: RoomHistory, room: Room | null, newKey: () => string): ComposerState {
  const [text, setText] = useState('');
  const [picked, setPicked] = useState<WritableChannel | null>(null);
  const [sending, setSending] = useState(false);
  const [undoing, setUndoing] = useState<ReadonlySet<string>>(new Set());
  const [failure, setFailure] = useState<string | null>(null);
  const [write] = useState(() => new IdempotentWrite(newKey));
  const sendRunning = useRef(false);
  const undoRunning = useRef(new Set<string>());
  const undoWrites = useRef(new Map<string, IdempotentWrite>());

  const offered = room === null ? [] : offeredChannels(room);
  const channel = picked !== null && offered.includes(picked) ? picked : room === null ? null : defaultChannel(room);
  const canSend = hasText(text) && channel !== null && !sending;

  /**
   * Ukáže, proč akce neprošla. Po výpadku nebo chybě serveru mohla akce proběhnout, klíč proto
   * zůstává; odmítnutí má server pod klíčem uložené, další pokus je nová akce.
   */
  const refuse = (attempt: IdempotentWrite, error: unknown): Rejection => {
    const rejection = isRejection(error) ? error : rejectionOf(error);
    if (!isTemporaryFailure(rejection)) attempt.reset();
    setFailure(rejection.message);

    return rejection;
  };

  const send = async () => {
    if (sendRunning.current || !hasText(text) || channel === null) return;
    sendRunning.current = true;
    setSending(true);
    setFailure(null);
    try {
      await write.run((key) => history.write({ text, channel }, key.headers()));
      // Vrácený text, který mezitím přibyl do pole, se s odeslaným nesmaže.
      setText((current) => (current === text ? '' : current));
    } catch (error) {
      refuse(write, error);
    } finally {
      sendRunning.current = false;
      setSending(false);
    }
  };

  const undo = async ({ id }: RoomMessage) => {
    if (undoRunning.current.has(id)) return;
    const attempt = undoWrites.current.get(id) ?? new IdempotentWrite(newKey);
    undoWrites.current.set(id, attempt);
    undoRunning.current.add(id);
    setUndoing(new Set(undoRunning.current));
    setFailure(null);
    try {
      const undone = await attempt.run((key) => history.undo(id, key.headers()));
      undoWrites.current.delete(id);
      write.reset();
      setText((current) => (hasText(current) ? `${undone.body}\n${current}` : undone.body));
    } catch (error) {
      // Server vrácení odmítl: zpráva zůstává a čerstvá historie ukáže, v jakém je stavu.
      if (!isTemporaryFailure(refuse(attempt, error))) void history.load();
    } finally {
      undoRunning.current.delete(id);
      setUndoing(new Set(undoRunning.current));
    }
  };

  return {
    text,
    offered,
    channel,
    sending,
    canSend,
    undoing,
    failure,
    changeText: (next) => {
      write.reset();
      setText(next);
    },
    chooseChannel: (next) => {
      write.reset();
      setPicked(next);
    },
    send: () => void send(),
    undo: (message) => void undo(message),
  };
}
