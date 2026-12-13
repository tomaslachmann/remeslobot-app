import { useRef, useState } from 'react';
import { IdempotentWrite } from '@/api/idempotency/IdempotentWrite';
import { isCode, isRejection, isTemporaryFailure, rejectionOf, type Rejection } from '@/api/rejection';
import { roomTexts } from '@/room/roomTexts';
import type { RoomHistory } from '@/room/history/useRoomHistory';
import type { Room, RoomMessage } from '@/room/history/roomSource';
import { undoResultOf } from '@/room/messages/undo/undoResults';
import { hasText } from '@/ui/bar/field/hasText';
import { pendingSignOff, withoutSignOff, withSignOff } from './signOff';
import { defaultChannel, offeredChannels, type WritableChannel } from './channel/writableChannels';

/** Vrácení běží, nebo spadlo tak, že nevíme, jak dopadlo (`unsure`), a jde zopakovat. */
export type UndoPhase = 'running' | 'unsure';

/** Co skladatel a „Vrátit“ ukazují a co jde udělat. */
export type ComposerState = {
  readonly text: string;
  readonly offered: readonly WritableChannel[];
  readonly channel: WritableChannel | null;
  readonly sending: boolean;
  readonly canSend: boolean;
  /** Podpis, který se k textu při odeslání připojí a je vidět pod polem; jinak `null`. */
  readonly signOff: string | null;
  readonly undoPhases: ReadonlyMap<string, UndoPhase>;
  /** Běží odeslání nebo vrácení. */
  readonly busy: boolean;
  /** Kolik zpráv se z téhle obrazovky odeslalo. */
  readonly sent: number;
  /** Proč poslední odeslání nebo vrácení neprošlo, nebo co vrácení nechalo v historii (`undoResults`). */
  readonly failure: string | null;
  readonly changeText: (text: string) => void;
  readonly chooseChannel: (channel: WritableChannel) => void;
  readonly send: () => void;
  readonly undo: (message: RoomMessage) => void;
  /** Řekne, proč teď nejde odejít: běží odeslání nebo vrácení. */
  readonly explainBusy: () => void;
};

/** `typed` je text v poli, `outgoing` to, co odešlo (s podpisem): opakování po nejisté chybě pošle totéž tělo. */
type Tried = { readonly typed: string; readonly outgoing: string; readonly channel: string };
type UndoAttempt = { readonly write: IdempotentWrite; running: boolean };

/**
 * Psaní zákazníkovi a vrácení čekající zprávy (#184). Všechno je online, nic nečeká ve frontě
 * (ADR 0043): co začne bez spojení, je chyba a text zůstane v poli; rozběhnuté odeslání přerušené
 * výpadkem klient API chvíli opakuje (`interruptedWriteRetry`), mezitím běží odesílání. Text odejde přesně tak, jak
 * je napsaný. Klíč idempotence patří obsahu: stejný text stejným kanálem po nejisté chybě nese
 * tentýž klíč, ať se mezi tím v poli dělo cokoli. Druhé ťuknutí během odesílání nic nepošle
 * (stav by se překreslil pozdě, hlídají to refy); odeslání a vrácení neběží přes sebe.
 * Vrácený text se vrátí do pole k opravě (rozhodnutí manažera k #180) a rozepsaný text nepřepíše.
 * Zpráva, která po vrácení nového pokusu zůstala „neznámá“, se do pole nevrací (možná došla, #1055).
 */
export function useRoomComposer(history: RoomHistory, room: Room | null, newKey: () => string): ComposerState {
  const [text, setText] = useState('');
  // `undefined`: hlavička ještě nepřišla. Předvolba se vezme jednou, ať ji nová nabídka tiše nezmění.
  const [picked, setPicked] = useState<WritableChannel | null | undefined>(undefined);
  const [sending, setSending] = useState(false);
  const [sent, setSent] = useState(0);
  const [undoPhases, setUndoPhases] = useState<ReadonlyMap<string, UndoPhase>>(new Map());
  const [failure, setFailure] = useState<string | null>(null);
  // Podpis, který už odešel: dokud ho nepřevezme čerstvá místnost, další zpráva ho nedostane (první zpráva už byla).
  const [spentSignOff, setSpentSignOff] = useState<string | null>(null);
  const [write] = useState(() => new IdempotentWrite(newKey));
  const sendRunning = useRef(false);
  const tried = useRef<Tried | null>(null);
  const undoAttempts = useRef(new Map<string, UndoAttempt>());

  if (room !== null && picked === undefined) setPicked(defaultChannel(room));

  const offered = room === null ? [] : offeredChannels(room);
  // Kanál, který z nabídky zmizel, se nenahrazuje jiným: řemeslník zvolí sám.
  const channel = picked && offered.includes(picked) ? picked : null;
  const undoing = [...undoPhases.values()].includes('running');
  const roomSignOff = room?.sign_off !== undefined && room.sign_off === spentSignOff ? undefined : room?.sign_off;
  const signOff = pendingSignOff(roomSignOff, text);
  const canSend = hasText(text) && channel !== null && !sending && !undoing;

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

  /** Hotový požadavek už nemá proč říkat „ještě to odesílám“; skutečné selhání zůstává. */
  const dropBusyNotice = () => setFailure((current) => (current === roomTexts.composer.stillSending ? null : current));

  const publishUndos = () => setUndoPhases(new Map([...undoAttempts.current].map(([id, { running }]) => [id, running ? 'running' : 'unsure'])));

  const send = async () => {
    const undoRunning = [...undoAttempts.current.values()].some(({ running }) => running);
    if (sendRunning.current || undoRunning || !hasText(text) || channel === null) return;
    const repeated = tried.current !== null && tried.current.typed === text && tried.current.channel === channel;
    // Opakování po nejisté chybě pošle stejné tělo, i když místnost mezitím podpis přestala vracet.
    const outgoing = repeated && tried.current !== null ? tried.current.outgoing : withSignOff(text, roomSignOff);
    if (tried.current !== null && !repeated) write.reset();
    tried.current = { typed: text, outgoing, channel };
    sendRunning.current = true;
    setSending(true);
    setFailure(null);
    try {
      await write.run((key) => history.write({ text: outgoing, channel }, key.headers()));
      tried.current = null;
      // Co se během odesílání připsalo za odeslaný text, zůstane v poli.
      setText((current) => (current.startsWith(text) ? current.slice(text.length) : current));
      setSent((count) => count + 1);
      // Zpráva už první není: podpis se hned potlačí, čerstvá místnost ho potvrdí.
      if (room?.sign_off !== undefined) {
        setSpentSignOff(room.sign_off);
        history.refreshRoom();
      }
    } catch (error) {
      const rejection = refuse(write, error);
      if (isTemporaryFailure(rejection)) {
        // Server zprávu možná zařadil: čerstvá historie ji ukáže i s „Vrátit“.
        void history.load();
      } else {
        tried.current = null;
        if (isCode(rejection.code, 'unreachable_channel')) void history.refreshRoom();
      }
    } finally {
      sendRunning.current = false;
      setSending(false);
      dropBusyNotice();
    }
  };

  const takeBack = (undone: RoomMessage) => {
    // Vrátila se zpráva z nejistého odeslání: pod jejím klíčem by server jen vrátil tuhle vrácenou.
    if (tried.current?.outgoing === undone.body && tried.current.channel === undone.channel) {
      write.reset();
      tried.current = null;
    }
    // Zpráva je zase první: podpis se vrátí pod pole, v textu zůstat nesmí.
    setSpentSignOff(null);
    const restored = withoutSignOff(undone.body, spentSignOff ?? room?.sign_off);
    setText((current) => (hasText(current) && current !== restored ? `${restored}\n${current}` : restored));
    const channelOfUndone = offered.find((each) => each === undone.channel);
    if (channelOfUndone !== undefined) setPicked(channelOfUndone);
  };

  const undo = async ({ id }: RoomMessage) => {
    const attempt = undoAttempts.current.get(id) ?? { write: new IdempotentWrite(newKey), running: false };
    if (sendRunning.current || attempt.running) return;
    attempt.running = true;
    undoAttempts.current.set(id, attempt);
    publishUndos();
    setFailure(null);
    try {
      const returned = await attempt.write.run((key) => history.undo(id, key.headers()));
      undoAttempts.current.delete(id);
      const { retracted, notice } = undoResultOf(returned.status);
      if (retracted) takeBack(returned);
      else setFailure(notice);
    } catch (error) {
      // Server vrácení odmítl: zpráva zůstává a čerstvá historie ukáže, v jakém je stavu.
      if (!isTemporaryFailure(refuse(attempt.write, error))) {
        undoAttempts.current.delete(id);
        void history.load();
      }
    } finally {
      attempt.running = false;
      publishUndos();
      dropBusyNotice();
    }
  };

  return {
    text,
    offered,
    channel,
    sending,
    canSend,
    signOff,
    undoPhases,
    busy: sending || undoing,
    sent,
    failure,
    changeText: setText,
    chooseChannel: setPicked,
    send: () => void send(),
    undo: (message) => void undo(message),
    explainBusy: () => setFailure(roomTexts.composer.stillSending),
  };
}
