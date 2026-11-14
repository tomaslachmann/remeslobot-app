// Outbound L16 16 kHz, 20 ms frames. Caller barge-in uses immediate flush;
// judge repair finishes the current TTS segment before dropping later segments.
import WebSocket from 'ws';
import { frameDbfs } from '../../../voice-latency/src/audio/clock.ts';
import type { Journal } from '../../../voice-latency/src/metrics/journal.ts';
import { settings } from '../config/settings.ts';

const FRAME_BYTES = 640;
const FRAME_MS = 20;
const SEGMENT_GAP_MS = 300;
const AUDIBLE_DBFS = -45;

type Chunk = {
  pcm: Buffer;
  label: string;
  responseId?: string;
  segmentId?: number;
  segmentEnd?: boolean;
};
type Segment = { n: number; label: string; startAt: number; frames: number };
export type NaturalStop = {
  boundary: 'not_started' | 'segment_end' | 'already_sent' | 'interrupted';
  audioStarted: boolean;
  droppedMs: number;
};
type StopWaiter = { resolve: (result: NaturalStop) => void; started: boolean };

export class OutboundAudio {
  #socket: WebSocket | null = null;
  readonly #journal: Journal;
  readonly #call: string;
  readonly #queue: Chunk[] = [];
  #timer: NodeJS.Timeout | null = null;
  #queuedBytes = 0;
  #timelineStart = 0;
  #framesSent = 0;
  #segment: Segment | null = null;
  #segments = 0;
  #lastAudibleEnd = 0;
  #lastSpeechStart = 0;
  #drainWaiters: (() => void)[] = [];
  readonly #startedResponses = new Set<string>();
  readonly #discardResponses = new Set<string>();
  readonly #stopWaiters = new Map<string, StopWaiter>();

  constructor(journal: Journal, call: string) {
    this.#journal = journal;
    this.#call = call;
  }

  attach(socket: WebSocket): void {
    this.#socket = socket;
    this.#timer = setInterval(() => this.#tick(), 10);
  }

  get #playedUntil(): number {
    return this.#timelineStart + this.#framesSent * FRAME_MS;
  }

  get playing(): boolean {
    return this.#segment !== null;
  }

  enqueue(pcm: Buffer, label: string, responseId?: string, segmentId?: number): void {
    if (!pcm.length || (responseId !== undefined && this.#discardResponses.has(responseId))) return;
    if (this.#socket === null && this.#queue.length === 0 && frameDbfs(pcm) <= AUDIBLE_DBFS) return;
    this.#queue.push({ pcm, label, ...(responseId === undefined ? {} : { responseId }),
      ...(segmentId === undefined ? {} : { segmentId }) });
    this.#queuedBytes += pcm.length;
  }

  /** The marker follows all PCM for one *complete* TTS segment, in FIFO order. */
  segmentEnd(responseId: string, segmentId: number, label: string): void {
    if (this.#discardResponses.has(responseId)) return;
    this.#queue.push({ pcm: Buffer.alloc(0), label, responseId, segmentId, segmentEnd: true });
  }

  /**
   * Never clears Vonage's already buffered audio. If this response has started,
   * finishes the next complete TTS segment (not a guessed silence inside a word).
   * If no PCM has been sent yet, discards it before playback.
   * hasInFlightAudio is from the TTS channel for THIS response, not global pending.
   */
  stopAtSegmentEnd(responseId: string, hasInFlightAudio: boolean): Promise<NaturalStop> {
    const existing = this.#stopWaiters.get(responseId);
    if (existing) return new Promise((resolve) => {
      const previousResolve = existing.resolve;
      existing.resolve = (result) => { previousResolve(result); resolve(result); };
    });
    const started = this.#startedResponses.has(responseId);
    if (!started) {
      this.#discardResponses.add(responseId);
      const droppedMs = this.#dropResponse(responseId);
      this.#journal.write({ type: 'repair_audio_boundary', call: this.#call, response: responseId, boundary: 'not_started', dropped_ms: droppedMs });
      return Promise.resolve({ boundary: 'not_started', audioStarted: false, droppedMs });
    }
    if (!hasInFlightAudio && !this.#queue.some((c) => c.responseId === responseId)) {
      return Promise.resolve({ boundary: 'already_sent', audioStarted: true, droppedMs: 0 });
    }
    return new Promise((resolve) => this.#stopWaiters.set(responseId, { resolve, started: true }));
  }

  /** Only caller interruptions are allowed to send Vonage clear. */
  flush(reason: string): number {
    const droppedMs = (this.#queuedBytes / FRAME_BYTES) * FRAME_MS + Math.max(0, this.#playedUntil - Date.now());
    this.#queue.length = 0;
    this.#queuedBytes = 0;
    const now = Date.now();
    this.#lastAudibleEnd = Math.min(this.#lastAudibleEnd, now);
    this.#closeSegment(now, { flushed: reason, dropped_ms: Math.round(droppedMs) });
    this.#timelineStart = now;
    this.#framesSent = 0;
    const socket = this.#socket;
    if (socket !== null && socket.readyState === WebSocket.OPEN) socket.send(JSON.stringify({ action: 'clear' }));
    for (const [id, waiter] of this.#stopWaiters) {
      waiter.resolve({ boundary: 'interrupted', audioStarted: waiter.started, droppedMs: Math.round(droppedMs) });
      this.#stopWaiters.delete(id);
    }
    this.#notifyDrained();
    return Math.round(droppedMs);
  }

  get lastSpeechEnd(): number { return this.#lastAudibleEnd; }
  get lastSpeechStart(): number { return this.#lastSpeechStart; }

  drained(): Promise<void> {
    if (this.#segment === null) return Promise.resolve();
    return new Promise((resolve) => this.#drainWaiters.push(resolve));
  }

  stop(): void {
    if (this.#timer !== null) clearInterval(this.#timer);
    this.#timer = null;
    this.#closeSegment(Math.min(Date.now(), this.#lastAudibleEnd), {});
    for (const [id, waiter] of this.#stopWaiters) {
      waiter.resolve({ boundary: 'interrupted', audioStarted: waiter.started, droppedMs: 0 });
      this.#stopWaiters.delete(id);
    }
    this.#notifyDrained();
  }

  #dropResponse(responseId: string): number {
    let dropped = 0;
    for (let i = this.#queue.length - 1; i >= 0; i--) {
      if (this.#queue[i]!.responseId !== responseId) continue;
      dropped += this.#queue[i]!.pcm.length;
      this.#queue.splice(i, 1);
    }
    this.#queuedBytes = Math.max(0, this.#queuedBytes - dropped);
    return Math.round(dropped / 32); // 16k PCM16: 32 bytes per millisecond.
  }

  #consumeMarkers(): void {
    while (this.#queue[0]?.segmentEnd) {
      const marker = this.#queue.shift()!;
      const id = marker.responseId;
      if (!id) continue;
      const waiter = this.#stopWaiters.get(id);
      if (!waiter) continue;
      this.#stopWaiters.delete(id);
      this.#discardResponses.add(id);
      const droppedMs = this.#dropResponse(id);
      const result: NaturalStop = { boundary: 'segment_end', audioStarted: waiter.started, droppedMs };
      this.#journal.write({ type: 'repair_audio_boundary', call: this.#call, response: id, segment: marker.segmentId, ...result });
      waiter.resolve(result);
    }
  }

  #tick(): void {
    const now = Date.now();
    if (now > this.#playedUntil) {
      this.#timelineStart = now;
      this.#framesSent = 0;
    }
    this.#consumeMarkers();
    while (this.#queuedBytes > 0 && this.#playedUntil < now + settings.outboundLeadMs) {
      const { frame, label, responseId } = this.#takeFrame();
      const frameStart = this.#playedUntil;
      if (responseId !== undefined) this.#startedResponses.add(responseId);
      if (frameDbfs(frame) > AUDIBLE_DBFS) {
        if (this.#segment !== null && this.#segment.label !== label) this.#closeSegment(frameStart, {});
        if (this.#segment === null) {
          this.#segment = { n: ++this.#segments, label, startAt: frameStart, frames: 0 };
          this.#lastSpeechStart = frameStart;
          this.#journal.write({ type: 'bara_segment_start', call: this.#call, n: this.#segment.n, label, start_at: frameStart });
        }
        this.#segment.frames++;
        this.#lastAudibleEnd = frameStart + FRAME_MS;
      }
      const socket = this.#socket;
      if (socket !== null && socket.readyState === WebSocket.OPEN) socket.send(frame);
      this.#framesSent++;
      this.#consumeMarkers();
    }
    if (this.#segment !== null && Math.max(now, this.#playedUntil) - this.#lastAudibleEnd > SEGMENT_GAP_MS) {
      this.#closeSegment(this.#lastAudibleEnd, {});
    }
    if (this.#segment === null) this.#notifyDrained();
  }

  #takeFrame(): { frame: Buffer; label: string; responseId?: string } {
    const frame = Buffer.alloc(FRAME_BYTES);
    const first = this.#queue[0]!;
    const label = first.label;
    const responseId = first.responseId;
    const segmentId = first.segmentId;
    let filled = 0;
    while (filled < FRAME_BYTES && this.#queue.length > 0) {
      const head = this.#queue[0]!;
      // Do not join two TTS segments or responses in one PCM frame.
      if (head.segmentEnd || head.responseId !== responseId || head.segmentId !== segmentId) break;
      const take = Math.min(FRAME_BYTES - filled, head.pcm.length);
      head.pcm.copy(frame, filled, 0, take);
      filled += take;
      if (take === head.pcm.length) this.#queue.shift();
      else head.pcm = head.pcm.subarray(take);
    }
    this.#queuedBytes = Math.max(0, this.#queuedBytes - filled);
    return { frame, label, ...(responseId === undefined ? {} : { responseId }) };
  }

  #closeSegment(endAt: number, extra: Record<string, unknown>): void {
    const segment = this.#segment;
    if (segment === null) return;
    this.#segment = null;
    this.#journal.write({ type: 'bara_segment', call: this.#call, n: segment.n, label: segment.label,
      start_at: segment.startAt, end_at: endAt, audio_ms: segment.frames * FRAME_MS, ...extra });
  }

  #notifyDrained(): void {
    const waiters = this.#drainWaiters;
    this.#drainWaiters = [];
    for (const resolve of waiters) resolve();
  }
}
