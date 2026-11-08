import { isRejection, type Rejection } from '@/api/rejection';
import type { IdempotencyHeader } from '@/api/idempotency/RequestKey';
import { ROOM_PAGE, type Room, type RoomDraft, type RoomMessage, type RoomSource } from './roomSource';

/**
 * Co obrazovka místnosti ukazuje. `messages` je `null`, dokud pro zvolenou zakázku (`jobId`,
 * `null` = všechno) nepřišla první stránka. `failure` je poslední neúspěch; data, která už
 * přišla, zůstávají (bez signálu aplikace ukáže poslední stav, ADR 0043). `crash` je chyba
 * v kódu (ne odmítnutí z API): obrazovka ji vyhodí při renderu, ať ji chytí error boundary.
 */
export type RoomHistoryState = {
  readonly room: Room | null;
  readonly jobId: string | null;
  readonly messages: readonly RoomMessage[] | null;
  readonly hasOlder: boolean;
  readonly loading: boolean;
  readonly failure: Rejection | null;
  readonly crash: { readonly error: unknown } | null;
};

/**
 * Historie místnosti: hlavička, nejnovější stránka zpráv, zúžení na zakázku a dočtení starších.
 * Všechno je online, nic se nikam neukládá (ADR 0043). Odpověď, která patří ke staršímu
 * zúžení, se zahodí. „Zkusit znovu“ zopakuje to, co selhalo, načtené stránky nezahodí.
 */
export class RoomHistory {
  private current: RoomHistoryState;
  private attempt = 0;
  private failed: () => Promise<void> = async () => undefined;
  private readonly listeners = new Set<() => void>();

  constructor(
    private readonly source: RoomSource,
    jobId: string | null,
  ) {
    this.current = { room: null, jobId, messages: null, hasOlder: false, loading: true, failure: null, crash: null };
  }

  readonly state = (): RoomHistoryState => this.current;

  readonly subscribe = (listener: () => void): (() => void) => {
    this.listeners.add(listener);

    return () => this.listeners.delete(listener);
  };

  /** Načte hlavičku (když ještě není) a nejnovější zprávy zvoleného zúžení. */
  readonly load = async (): Promise<void> => {
    const attempt = ++this.attempt;
    const { jobId } = this.current;
    this.set({ loading: true, failure: null });
    try {
      const [room, messages] = await Promise.all([this.current.room ?? this.source.room(), this.source.messages({ jobId })]);
      if (attempt === this.attempt) this.set({ room, messages, hasOlder: messages.length === ROOM_PAGE, loading: false });
    } catch (failure) {
      if (attempt === this.attempt) this.fail(failure, this.load);
    }
  };

  /** Zúží historii na zakázku (`null` = všechno) a načte její nejnovější zprávy. */
  readonly narrow = async (jobId: string | null): Promise<void> => {
    if (jobId === this.current.jobId && this.current.messages !== null) return;
    this.set({ jobId, messages: null, hasOlder: false });
    await this.load();
  };

  /** Dočte starší zprávy před první, kterou obrazovka má. */
  readonly older = async (): Promise<void> => {
    const { messages, hasOlder, loading, jobId } = this.current;
    const first = messages?.[0];
    if (!hasOlder || loading || messages === null || first === undefined) return;
    const attempt = ++this.attempt;
    this.set({ loading: true, failure: null });
    try {
      const older = await this.source.messages({ jobId, beforeId: first.id });
      if (attempt === this.attempt) this.set({ messages: [...older, ...messages], hasOlder: older.length === ROOM_PAGE, loading: false });
    } catch (failure) {
      if (attempt === this.attempt) this.fail(failure, this.older);
    }
  };

  /**
   * Napíše zákazníkovi a zprávu z odpovědi přidá na konec historie, i když je zúžená na zakázku
   * (řemeslník musí vidět, co poslal, a moct to vrátit). Opakování se stejným klíčem vrátí tutéž
   * zprávu, ta se nezdvojí. Neúspěch vyhodí `Rejection`.
   */
  readonly write = async (draft: RoomDraft, key: IdempotencyHeader): Promise<void> => {
    const written = await this.source.write(draft, key);
    const { messages } = this.current;
    if (messages !== null) this.set({ messages: [...messages.filter(({ id }) => id !== written.id), written] });
  };

  /** Vrátí čekající zprávu a vyřadí ji z historie (vrácenou API v historii nemá); vrátí ji i s textem. */
  readonly undo = async (messageId: string, key: IdempotencyHeader): Promise<RoomMessage> => {
    const undone = await this.source.undo(messageId, key);
    const { messages } = this.current;
    if (messages !== null) this.set({ messages: messages.filter(({ id }) => id !== messageId) });

    return undone;
  };

  /** Zopakuje načtení, které selhalo: první stránku, nebo starší zprávy. */
  readonly retry = (): Promise<void> => this.failed();

  /**
   * Odmítnutí z API ukáže s „Zkusit znovu“. Chybu v kódu uloží jako `crash`: načítání se volá
   * bez čekání (`void`), takže vyhozená by skončila jako neošetřené odmítnutí a věčné kolečko.
   */
  private fail(failure: unknown, again: () => Promise<void>): void {
    if (isRejection(failure)) {
      this.failed = again;
      this.set({ loading: false, failure });
    } else {
      this.set({ loading: false, crash: { error: failure } });
    }
  }

  private set(change: Partial<RoomHistoryState>): void {
    this.current = { ...this.current, ...change };
    this.listeners.forEach((listener) => listener());
  }
}
