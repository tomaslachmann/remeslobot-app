// Konec promluvy na naší straně pro OpenAI (gpt-transcribe ani gpt-live-transcribe nemají server_vad,
// dokumentace doporučuje VAD u klienta a commit): energie rámců 20 ms nad pohyblivým šumem linky.
import { frameDbfs } from '../../audio/clock.ts';

const FRAME_BYTES = 640;
const FRAME_SECONDS = 0.02;
const START_FRAMES = 3;
const MIN_SPEECH_SECONDS = 0.2;
const PREROLL_FRAMES = 15;

export type TurnEvents = {
  /** Začátek řeči: rámce, které se mají poslat (včetně krátkého předstihu). */
  started(preroll: Buffer[], at: number): void;
  speech(frame: Buffer): void;
  /** Konec promluvy po tichu `silenceMs`; start a end v sekundách audia. */
  ended(start: number, end: number): void;
};

export class TurnVad {
  readonly #events: TurnEvents;
  readonly #silenceFrames: number;
  #carry = Buffer.alloc(0);
  #frames = 0;
  #floor = -60;
  #recent: Buffer[] = [];
  #loudRun = 0;
  #speechStart: number | null = null;
  #lastLoud = 0;
  #quiet = 0;

  readonly #maxSegmentFrames: number;

  /** `maxSegmentMs` > 0 = pojistka (#109): souvislá řeč se po tolika ms utne commitem i bez ticha (hluk stavby). */
  constructor(silenceMs: number, events: TurnEvents, maxSegmentMs = 0) {
    this.#silenceFrames = Math.max(5, Math.round(silenceMs / 20));
    this.#events = events;
    this.#maxSegmentFrames = maxSegmentMs > 0 ? Math.round(maxSegmentMs / 20) : Number.POSITIVE_INFINITY;
  }

  push(audio: Buffer): void {
    const data = this.#carry.length > 0 ? Buffer.concat([this.#carry, audio]) : audio;
    let offset = 0;
    for (; offset + FRAME_BYTES <= data.length; offset += FRAME_BYTES) this.#frame(Buffer.from(data.subarray(offset, offset + FRAME_BYTES)));
    this.#carry = Buffer.from(data.subarray(offset));
  }

  #frame(frame: Buffer): void {
    const level = frameDbfs(frame);
    const time = this.#frames * FRAME_SECONDS;
    this.#frames++;
    // Šum linky: hned dolů, nahoru pomalu (~1 dB/s), ať ho řeč nevytáhne.
    this.#floor = level < this.#floor ? level : this.#floor + 0.02;
    const loud = level > Math.max(this.#floor + 12, -50);

    if (this.#speechStart === null) {
      this.#recent.push(frame);
      if (this.#recent.length > PREROLL_FRAMES) this.#recent.shift();
      this.#loudRun = loud ? this.#loudRun + 1 : 0;
      if (this.#loudRun < START_FRAMES) return;
      this.#speechStart = time - (START_FRAMES - 1) * FRAME_SECONDS;
      this.#lastLoud = time + FRAME_SECONDS;
      this.#quiet = 0;
      this.#events.started(this.#recent.splice(0), Date.now());
      return;
    }

    this.#events.speech(frame);
    if ((time - this.#speechStart) / FRAME_SECONDS >= this.#maxSegmentFrames) {
      // Pojistka: řeč pokračuje, commit rozdělí segment; další segment začíná hned za tímto rámcem.
      const start = this.#speechStart;
      this.#speechStart = time + FRAME_SECONDS;
      this.#lastLoud = this.#speechStart;
      this.#quiet = 0;
      this.#events.ended(start, time + FRAME_SECONDS);
      return;
    }
    if (loud) {
      this.#lastLoud = time + FRAME_SECONDS;
      this.#quiet = 0;
      return;
    }
    if (++this.#quiet < this.#silenceFrames) return;
    const start = this.#speechStart;
    this.#speechStart = null;
    this.#loudRun = 0;
    if (this.#lastLoud - start >= MIN_SPEECH_SECONDS) this.#events.ended(start, this.#lastLoud);
  }
}
