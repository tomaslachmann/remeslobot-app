// Zvuk Báry do WebSocketu Vonage: L16 16 kHz po 640 B (20 ms), posílaný v reálném čase s malým předstihem.
// Díky tomu jde Bára při skákání do řeči umlčet hned (vyprázdnit frontu + `{"action":"clear"}` pro Vonage).
// Úseky slyšitelné řeči se značkou (překlenutí, obsah…) zapisuje do deníku jako `bara_segment`.
// GPT-Live posílá zvuk nepřetržitě (i ticho, 100 ms po 100 ms), proto se úseky řídí hlasitostí rámců.
import WebSocket from 'ws';
import { frameDbfs } from '../../../voice-latency/src/audio/clock.ts';
import type { Journal } from '../../../voice-latency/src/metrics/journal.ts';
import { settings } from '../config/settings.ts';

const FRAME_BYTES = 640;
const FRAME_MS = 20;
/** Ticho, po kterém úsek řeči Báry končí. */
const SEGMENT_GAP_MS = 300;
/** Rámec hlasitější než tohle je řeč Báry (ticho z GPT-Live je kolem nuly). */
const AUDIBLE_DBFS = -45;

type Chunk = { pcm: Buffer; label: string };
type Segment = { n: number; label: string; startAt: number; frames: number };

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

  /** Bez socketu: hovor se připravuje už během /answer a zvuk čeká ve frontě, než Vonage připojí WebSocket. */
  constructor(journal: Journal, call: string) {
    this.#journal = journal;
    this.#call = call;
  }

  /** Vonage připojil WebSocket: odsud běží časová osa a fronta (třeba hotový pozdrav) se posílá. */
  attach(socket: WebSocket): void {
    this.#socket = socket;
    this.#timer = setInterval(() => this.#tick(), 10);
  }

  /** Konec už odeslaného zvuku (wall clock), tedy přibližně kdy ho volající dohraje. */
  get #playedUntil(): number {
    return this.#timelineStart + this.#framesSent * FRAME_MS;
  }

  /** Bára právě mluví: běží úsek slyšitelné řeči (odeslaný nebo ve frontě). */
  get playing(): boolean {
    return this.#segment !== null;
  }

  enqueue(pcm: Buffer, label: string): void {
    if (pcm.length === 0) return;
    // Před připojením zahodit ticho na začátku (GPT-Live posílá ticho stále), jinak by o něj Bára zpožďovala.
    if (this.#socket === null && this.#queue.length === 0 && frameDbfs(pcm) <= AUDIBLE_DBFS) return;
    this.#queue.push({ pcm, label });
    this.#queuedBytes += pcm.length;
  }

  /** Skákání do řeči: zahodí frontu a řekne Vonage, ať zahodí, co má v bufferu. Vrátí zahozené ms. */
  flush(reason: string): number {
    const droppedMs = (this.#queuedBytes / FRAME_BYTES) * FRAME_MS + Math.max(0, this.#playedUntil - Date.now());
    this.#queue.length = 0;
    this.#queuedBytes = 0;
    const now = Date.now();
    this.#lastAudibleEnd = Math.min(this.#lastAudibleEnd, now);
    this.#closeSegment(now, { flushed: reason, dropped_ms: Math.round(droppedMs) });
    this.#timelineStart = now;
    this.#framesSent = 0;
    if (this.#socket?.readyState === WebSocket.OPEN) this.#socket.send(JSON.stringify({ action: 'clear' }));
    this.#notifyDrained();
    return Math.round(droppedMs);
  }

  /** Konec posledního slyšitelného rámce Báry (wall clock). */
  get lastSpeechEnd(): number {
    return this.#lastAudibleEnd;
  }

  /** Kdy naposledy začal úsek řeči Báry (wall clock). */
  get lastSpeechStart(): number {
    return this.#lastSpeechStart;
  }

  /** Počká, až Bára domluví (úsek řeči skončil tichem nebo zahozením fronty). */
  drained(): Promise<void> {
    if (this.#segment === null) return Promise.resolve();
    return new Promise((resolve) => this.#drainWaiters.push(resolve));
  }

  stop(): void {
    if (this.#timer !== null) clearInterval(this.#timer);
    this.#closeSegment(Math.min(Date.now(), this.#lastAudibleEnd), {});
    this.#notifyDrained();
  }

  #tick(): void {
    const now = Date.now();
    if (now > this.#playedUntil) {
      // Zvuk došel (nebo začíná nový): časová osa začíná znovu teď.
      this.#timelineStart = now;
      this.#framesSent = 0;
    }
    while (this.#queuedBytes > 0 && this.#playedUntil < now + settings.outboundLeadMs) {
      const { frame, label } = this.#takeFrame();
      const frameStart = this.#playedUntil;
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
      if (this.#socket?.readyState === WebSocket.OPEN) this.#socket.send(frame);
      this.#framesSent++;
    }
    if (this.#segment !== null && Math.max(now, this.#playedUntil) - this.#lastAudibleEnd > SEGMENT_GAP_MS) {
      this.#closeSegment(this.#lastAudibleEnd, {});
    }
    if (this.#segment === null) this.#notifyDrained();
  }

  #takeFrame(): { frame: Buffer; label: string } {
    const frame = Buffer.alloc(FRAME_BYTES);
    const label = this.#queue[0]!.label;
    let filled = 0;
    while (filled < FRAME_BYTES && this.#queue.length > 0) {
      const head = this.#queue[0]!;
      const take = Math.min(FRAME_BYTES - filled, head.pcm.length);
      head.pcm.copy(frame, filled, 0, take);
      filled += take;
      if (take === head.pcm.length) this.#queue.shift();
      else head.pcm = head.pcm.subarray(take);
    }
    this.#queuedBytes = Math.max(0, this.#queuedBytes - filled);
    return { frame, label };
  }

  #closeSegment(endAt: number, extra: Record<string, unknown>): void {
    const segment = this.#segment;
    if (segment === null) return;
    this.#segment = null;
    this.#journal.write({
      type: 'bara_segment',
      call: this.#call,
      n: segment.n,
      label: segment.label,
      start_at: segment.startAt,
      end_at: endAt,
      audio_ms: segment.frames * FRAME_MS,
      ...extra,
    });
  }

  #notifyDrained(): void {
    const waiters = this.#drainWaiters;
    this.#drainWaiters = [];
    for (const resolve of waiters) resolve();
  }
}
