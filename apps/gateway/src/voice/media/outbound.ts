import type { SpeechItem } from '../synthesis/phone/response.ts';

export const frameBytes = 640;
const frameMs = 20;
/** O kolik zvuk předbíhá přehrávání (spike #18), aby zpoždění časovače ani sítě neudělalo v řeči díru. */
const leadMs = 100;

type Source = 'response' | 'phrase';
export type Stop = {
  boundary: 'not_started' | 'segment_end' | 'already_sent' | 'interrupted';
  audioStarted: boolean;
  /** Zvuk zahozený z fronty. Věty, které se kvůli zastavení vůbec nevyrobily, v něm nejsou. */
  droppedMs: number;
};
type PendingStop = { promise: Promise<Stop>; resolve: (value: Stop) => void };

class Response {
  /** Zrušená odpověď už nic nepřijme a její syntéza se má ukončit. */
  readonly cancel = new AbortController();
  source: Source = 'response';
  /** Úsek, který se zapisuje a ještě nemá značku konce. */
  open: number | undefined;
  /** Úsek, který hraje, nebo čeká na svůj zbytek. */
  active: number | undefined;
  started = false;
  finished = false;
  stop: PendingStop | undefined;
  readonly played = new Set<number>();
}

/**
 * Jedna fronta na hovor. Rámce odcházejí podle pevné časové osy s předstihem `leadMs`.
 * Značka konce úseku se započítá, až jeho poslední rámec podle osy dozní; je to odhad, operátor
 * ho nepotvrzuje. Další úsek před ní neodejde, takže ho oprava stihne zahodit bez `clear`.
 * Pořadí odpovědí a frází drží automat: fronta hraje v pořadí zápisu a frázi do věty vloží.
 */
export class Outbound {
  private queue: { item: SpeechItem; response: Response }[] = [];
  private readonly responses = new Map<string, Response>();
  private timer: ReturnType<typeof setTimeout> | undefined;
  /** Kdy na časové ose dozní poslední odeslaný rámec. */
  private playedUntil = 0;
  private closed = false;

  /** `stalled` říká, že odeslaná data ještě leží v procesu, takže nic nedoznívá. */
  constructor(private readonly send: (data: Buffer | string) => void, private readonly stalled = () => false) {}

  /** Vstup jedné odpovědi nebo fráze. Syntéza se řídí jeho signálem, viz `callResponse`. */
  writer(id: string, source: Source = 'response') {
    const response = this.response(id);
    response.source = source;
    const { signal } = response.cancel;
    return {
      signal,
      write: (item: SpeechItem) => {
        if (signal.aborted) return;
        if (item.kind === 'audio' && item.pcm.length !== frameBytes) throw new RangeError('Neplatná délka rámce hovoru.');
        this.queue.push({ item, response });
        response.open = item.kind === 'audio' ? item.segmentId : undefined;
        // Hraný úsek je celý, víc už oprava nepotřebuje.
        if (response.stop && item.kind === 'segment_end') response.cancel.abort();
        this.timer ??= setTimeout(() => this.tick(), 0);
      },
      /** Všechny úseky jsou zapsané. Teprve pak smí zastavení říct `already_sent`. */
      finish: () => { response.finished = !signal.aborted; },
      /** Syntéza selhala: celé věty dohrají, nedopsaná se zahodí. */
      fail: () => {
        response.cancel.abort();
        const { open } = response;
        if (open === undefined) return;
        const droppedMs = this.drop(response, open);
        if (response.active === open) this.settle(response, 'interrupted', droppedMs);
      },
    };
  }

  played(responseId: string, segmentId: number): Source | undefined {
    const response = this.responses.get(responseId);
    return response?.played.has(segmentId) ? response.source : undefined;
  }

  /** Oprava po zamítnutí věty: právě hraný úsek dohraje, zbytek odpovědi se zahodí a nevyrobí. */
  stopAtSegmentEnd(id: string): Promise<Stop> {
    const response = this.response(id);
    if (response.stop) return response.stop.promise;
    let resolve!: (value: Stop) => void;
    const promise = new Promise<Stop>((done) => { resolve = done; });
    response.stop = { promise, resolve };
    if (response.active === undefined) {
      const droppedMs = this.drop(response);
      const heard = response.finished && droppedMs === 0 ? 'already_sent' : 'segment_end';
      this.settle(response, response.started ? heard : 'not_started', droppedMs);
    } else if (response.open !== response.active) {
      response.cancel.abort();
    }
    return promise;
  }

  /** Jen skočení do řeči ruší i zvuk, který už je u operátora. */
  clear() {
    if (this.closed) return;
    this.reset();
    this.send(JSON.stringify({ action: 'clear' }));
  }

  close() {
    this.closed = true;
    this.reset();
  }

  private response(id: string) {
    let response = this.responses.get(id);
    if (!response) {
      response = new Response();
      if (this.closed) response.cancel.abort();
      this.responses.set(id, response);
    }
    return response;
  }

  private reset() {
    clearTimeout(this.timer);
    this.timer = undefined;
    this.playedUntil = 0;
    for (const response of this.responses.values()) this.settle(response, 'interrupted', this.drop(response));
  }

  private drop(response: Response, segmentId?: number) {
    let droppedMs = 0;
    this.queue = this.queue.filter(({ item, response: owner }) => {
      if (owner !== response || (segmentId !== undefined && item.segmentId !== segmentId)) return true;
      if (item.kind === 'audio') droppedMs += frameMs;
      return false;
    });
    return droppedMs;
  }

  private settle(response: Response, boundary: Stop['boundary'], droppedMs: number) {
    response.active = undefined;
    response.cancel.abort();
    response.stop?.resolve({ boundary, audioStarted: response.started, droppedMs });
    response.stop = undefined;
  }

  private tick() {
    this.timer = undefined;
    while (this.queue.length) {
      const { item, response } = this.queue[0]!;
      const now = performance.now();
      const due = item.kind === 'audio' ? this.playedUntil + frameMs - leadMs : this.playedUntil;
      const wait = item.kind === 'segment_end' && this.stalled() ? frameMs : Math.ceil(due - now);
      if (wait > 0) {
        this.timer = setTimeout(() => this.tick(), wait);
        return;
      }
      this.queue.shift();
      if (item.kind === 'audio') {
        response.started = true;
        response.active = item.segmentId;
        this.playedUntil = Math.max(this.playedUntil, now) + frameMs;
        this.send(item.pcm);
        continue;
      }
      response.active = undefined;
      response.played.add(item.segmentId);
      if (response.stop) this.settle(response, 'segment_end', this.drop(response));
    }
  }
}
