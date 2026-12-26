import type { SpeechItem } from '../synthesis/phone/response.ts';

export const frameBytes = 640;
const frameMs = 20;

type Source = 'response' | 'phrase';
type Entry = { item: SpeechItem; source: Source };
type Stop = {
  boundary: 'not_started' | 'segment_end' | 'already_sent' | 'interrupted';
  audioStarted: boolean;
  droppedMs: number;
};
type PendingStop = { promise: Promise<Stop>; resolve: (value: Stop) => void };

/**
 * Jedna fronta na hovor. Posíláme jeden rámec dopředu. Vonage nepotvrzuje dohrání,
 * proto značku započítáme až po uplynutí 20 ms posledního odeslaného rámce.
 */
export class Outbound {
  private queue: Entry[] = [];
  private generation = 0;
  private readonly active = new Map<string, number>();
  private timer: ReturnType<typeof setTimeout> | undefined;
  private readonly started = new Set<string>();
  private readonly discarded = new Set<string>();
  private readonly stops = new Map<string, PendingStop>();
  private readonly completed = new Map<string, Map<number, Source>>();
  private closed = false;

  constructor(private readonly send: (data: Buffer | string) => void) {}

  /** Vytvořit před začátkem syntézy. Přerušení zneplatní i dosud čekající výstup. */
  writer(source: Source = 'response') {
    const generation = this.generation;
    return (item: SpeechItem) => {
      if (this.closed || generation !== this.generation || this.discarded.has(item.responseId)) return;
      if (item.kind === 'audio' && item.pcm.length !== frameBytes) throw new RangeError('Neplatná délka rámce hovoru.');
      this.queue.push({ item, source });
      if (!this.timer) this.timer = setTimeout(() => this.tick(), 0);
    };
  }

  played(responseId: string, segmentId: number): Source | undefined {
    return this.completed.get(responseId)?.get(segmentId);
  }

  stopAtSegmentEnd(id: string): Promise<Stop> {
    const pending = this.stops.get(id);
    if (pending) return pending.promise;
    if (!this.started.has(id)) return Promise.resolve(this.discard(id, 'not_started'));
    if (!this.active.has(id)) return Promise.resolve(this.discard(id, 'already_sent'));

    let resolve!: (value: Stop) => void;
    const promise = new Promise<Stop>((done) => { resolve = done; });
    this.stops.set(id, { promise, resolve });
    return promise;
  }

  /** Nepřišla značka konce, například při chybě poskytovatele uprostřed věty. */
  failed(id: string) {
    this.discard(id, 'interrupted');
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

  private reset() {
    this.generation++;
    clearTimeout(this.timer);
    this.timer = undefined;
    for (const id of this.stops.keys()) this.discard(id, 'interrupted');
    this.queue = [];
    this.active.clear();
  }

  private discard(id: string, boundary: Stop['boundary']): Stop {
    this.discarded.add(id);
    let droppedMs = 0;
    this.queue = this.queue.filter(({ item }) => {
      if (item.responseId !== id) return true;
      if (item.kind === 'audio') droppedMs += frameMs;
      return false;
    });
    this.active.delete(id);
    const result = { boundary, audioStarted: this.started.has(id), droppedMs };
    this.stops.get(id)?.resolve(result);
    this.stops.delete(id);
    return result;
  }

  private tick() {
    this.timer = undefined;
    while (this.queue.length) {
      const { item, source } = this.queue.shift()!;
      const { responseId, segmentId } = item;
      if (item.kind === 'audio') {
        this.started.add(responseId);
        this.active.set(responseId, segmentId);
        this.timer = setTimeout(() => this.tick(), frameMs);
        this.send(item.pcm);
        return;
      }
      if (this.active.get(responseId) !== segmentId) continue;
      this.active.delete(responseId);
      const played = this.completed.get(responseId) ?? new Map<number, Source>();
      played.set(segmentId, source);
      this.completed.set(responseId, played);
      if (this.stops.has(responseId)) this.discard(responseId, 'segment_end');
    }
  }
}
