import { isNetworkFailure, isRejection, type Rejection } from '@/api/rejection';
import type { IdempotencyHeader } from '@/api/idempotency/RequestKey';
import { isOnline } from '@/connectivity/onlineSignal';
import { undoResultOf } from '@/room/messages/undo/undoResults';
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
 * zúžení, se zahodí. „Zkusit znovu“ zopakuje to, co selhalo, načtené stránky nezahodí. Po návratu
 * signálu se historie obnoví sama (`reconnected`).
 */
export class RoomHistory {
  private current: RoomHistoryState;
  private attempt = 0;
  private failed: () => Promise<void> = async () => undefined;
  /** Signál se vrátil během rozběhlého čtení: to mohlo vyjít ještě bez signálu. */
  private reconnectedDuringRead = false;
  /** Co bylo naposledy opravdu vidět, než je zúžení smazalo; vrátí se, když čtení spadne na výpadku. Je jen, dokud `messages` je `null`. */
  private lastShown: Pick<RoomHistoryState, 'jobId' | 'hasOlder'> & { readonly messages: readonly RoomMessage[] } | null = null;
  private readonly listeners = new Set<() => void>();
  /** Co se v historii změnilo od začátku posledního čtení; server to v odpovědi mít nemusí. */
  private readonly writtenDuringRead = new Map<string, RoomMessage>();
  private readonly undoneDuringRead = new Set<string>();
  /** Zprávy, které po „Vrátit“ v historii zůstaly (`unknown`): odpověď čtení je může nést ještě jako čekající. */
  private readonly keptDuringRead = new Map<string, RoomMessage>();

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
    this.writtenDuringRead.clear();
    this.undoneDuringRead.clear();
    this.keptDuringRead.clear();
    this.set({ loading: true, failure: null });
    try {
      const [room, fresh] = await Promise.all([this.current.room ?? this.source.room(), this.source.messages({ jobId })]);
      if (attempt === this.attempt) {
        this.reconnectedDuringRead = false;
        this.lastShown = null;
        const kept = this.olderThan(fresh);
        // Hlavička, kterou mezitím obnovil `refreshRoom`, má přednost před tou z doby začátku čtení.
        this.set({ room: this.current.room ?? room, messages: this.withChangesDuringRead([...kept, ...fresh]), hasOlder: kept.length > 0 ? this.current.hasOlder : fresh.length === ROOM_PAGE, loading: false });
      }
    } catch (failure) {
      if (attempt === this.attempt) this.readFailed(failure, this.load);
    }
  };

  /**
   * Zúží historii na zakázku (`null` = všechno) a načte její nejnovější zprávy. Bez signálu zůstane
   * nebo se vrátí to, co bylo naposledy vidět (ADR 0043); stejně když výpadek přeruší až čtení.
   */
  readonly narrow = async (jobId: string | null): Promise<void> => {
    const { jobId: shownJob, messages, hasOlder } = this.current;
    if (jobId === shownJob && messages !== null) return;
    if (!isOnline() && (messages !== null || this.lastShown !== null)) {
      this.returnToLastShown();

      return;
    }
    if (messages !== null) this.lastShown = { jobId: shownJob, messages, hasOlder };
    this.set({ jobId, messages: null, hasOlder: false });
    await this.load();
  };

  /** Dočte starší zprávy před první, kterou obrazovka má. */
  readonly older = async (): Promise<void> => {
    const { messages, hasOlder, loading, jobId } = this.current;
    const first = messages?.[0];
    if (!hasOlder || loading || first === undefined) return;
    const attempt = ++this.attempt;
    this.set({ loading: true, failure: null });
    try {
      const older = await this.source.messages({ jobId, beforeId: first.id });
      // Skládá se až z toho, co je v historii teď: zpráva mezitím zapsaná nebo vrácená se nesmí ztratit ani vrátit.
      if (attempt === this.attempt) {
        this.reconnectedDuringRead = false;
        this.set({ messages: [...older, ...(this.current.messages ?? [])], hasOlder: older.length === ROOM_PAGE, loading: false });
      }
    } catch (failure) {
      if (attempt === this.attempt) this.readFailed(failure, this.older);
    }
  };

  /**
   * Napíše zákazníkovi a zprávu z odpovědi přidá na konec historie, i když je zúžená na zakázku
   * (řemeslník musí vidět, co poslal, a moct to vrátit). Opakování se stejným klíčem vrátí tutéž
   * zprávu, ta se nezdvojí. Neúspěch vyhodí `Rejection`.
   */
  readonly write = async (draft: RoomDraft, key: IdempotencyHeader): Promise<void> => {
    const written = await this.source.write(draft, key);
    this.writtenDuringRead.set(written.id, written);
    this.changeMessages((messages) => [...messages.filter(({ id }) => id !== written.id), written]);
  };

  /**
   * Vrátí čekající zprávu a vrátí ji i s textem. Vrácenou (`undone`) vyřadí z historie (API ji v ní
   * nemá). Zpráva, která po vrácení nového pokusu zůstává (`unknown`, #1055), se v historii nahradí
   * tou z odpovědi.
   */
  readonly undo = async (messageId: string, key: IdempotencyHeader): Promise<RoomMessage> => {
    const result = await this.source.undo(messageId, key);
    if (undoResultOf(result.status).retracted) {
      this.writtenDuringRead.delete(messageId);
      this.undoneDuringRead.add(messageId);
      this.changeMessages((messages) => messages.filter(({ id }) => id !== messageId));
    } else {
      this.keptDuringRead.set(messageId, result);
      this.changeMessages((messages) => messages.map((each) => (each.id === messageId ? result : each)));
    }

    return result;
  };

  /** Znovu načte hlavičku s nabídkou kanálů; historii nechá být. */
  readonly refreshRoom = async (): Promise<void> => {
    try {
      this.set({ room: await this.source.room() });
    } catch (failure) {
      this.fail(failure, this.refreshRoom);
    }
  };

  /** Zopakuje načtení, které selhalo: první stránku, nebo starší zprávy. */
  readonly retry = (): Promise<void> => {
    this.set({ failure: null });

    return this.failed();
  };

  /**
   * Signál je zpátky: načte znovu nejnovější zprávy (zobrazené zůstávají) i hlavičku a dočte starší,
   * pokud je výpadek přerušil. Během rozběhlého čtení si to jen poznamená; když to čtení spadne na
   * síti, proběhne obnova jednou po něm.
   */
  readonly reconnected = async (): Promise<void> => {
    if (this.current.loading) {
      this.reconnectedDuringRead = true;

      return;
    }
    const interruptedOlder = this.failed === this.older && isNetworkFailure(this.current.failure);
    const headerShown = this.current.room !== null;
    await this.load();
    if (this.current.failure !== null || this.current.crash !== null) return;
    if (headerShown) await this.refreshRoom();
    if (interruptedOlder) await this.older();
  };

  /** Dočtené stránky starší než nejnovější stránka `fresh`; bez navázání na ni (mezera, jiné zúžení) nic. */
  private olderThan(fresh: readonly RoomMessage[]): readonly RoomMessage[] {
    const known = this.current.messages ?? [];
    const seam = known.findIndex(({ id }) => id === fresh[0]?.id);

    return seam > 0 ? known.slice(0, seam) : [];
  }

  /** Odpověď čtení doplněná o to, co se během něj zapsalo nebo vrátilo (podle `id`). */
  private withChangesDuringRead(read: readonly RoomMessage[]): readonly RoomMessage[] {
    const ids = new Set(read.map(({ id }) => id));

    return [...read, ...[...this.writtenDuringRead.values()].filter(({ id }) => !ids.has(id))].filter(({ id }) => !this.undoneDuringRead.has(id)).map((each) => this.keptDuringRead.get(each.id) ?? each);
  }

  private readFailed(failure: unknown, again: () => Promise<void>): void {
    const recover = this.reconnectedDuringRead && isNetworkFailure(failure);
    const wanted = this.current.jobId;
    this.reconnectedDuringRead = false;
    this.fail(failure, again);
    if (recover) {
      void this.reconnected();
    } else if (this.lastShown !== null && isNetworkFailure(failure)) {
      this.failed = () => this.narrow(wanted);
      this.returnToLastShown();
    }
  }

  /** Promítne zápis nebo vrácení do zobrazených zpráv i do posledního stavu, ke kterému se dá vrátit. */
  private changeMessages(change: (messages: readonly RoomMessage[]) => readonly RoomMessage[]): void {
    if (this.lastShown !== null) this.lastShown = { ...this.lastShown, messages: change(this.lastShown.messages) };
    const { messages } = this.current;
    if (messages !== null) this.set({ messages: change(messages) });
  }

  /** Vrátí poslední zobrazený stav; zápisy do něj promítá `changeMessages`, rozběhlé čtení se zahodí. */
  private returnToLastShown(): void {
    if (this.lastShown === null) return;
    const { jobId, messages, hasOlder } = this.lastShown;
    this.lastShown = null;
    this.attempt++;
    this.set({ jobId, messages, hasOlder, loading: false });
  }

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
