// Energetický detektor řeči volajícího nad rámci z Vonage (20 ms). Dává jednotný „konec řeči“ pro všechny
// režimy, nezávislý na VAD OpenAI: nástup = 3 hlasité rámce za sebou, konec = poslední hlasitý rámec
// před tichem `callerEndSilenceMs`. Ozvěnu Báry v kanálu volajícího neodliší (po telefonu bývá slabá).
import { frameDbfs } from '../../../voice-latency/src/audio/clock.ts';
import { settings } from '../config/settings.ts';

const ONSET_FRAMES = 3;

export type CallerActivityHandlers = {
  started(at: number): void;
  ended(startAt: number, endAt: number): void;
};

export class CallerActivity {
  readonly #handlers: CallerActivityHandlers;
  #loudRun = 0;
  #firstLoudAt = 0;
  #speechStart: number | null = null;
  #lastLoudAt = 0;

  constructor(handlers: CallerActivityHandlers) {
    this.#handlers = handlers;
  }

  push(frame: Buffer, at: number): void {
    const loud = frameDbfs(frame) > settings.callerOnsetDbfs;
    if (loud) {
      if (this.#loudRun === 0) this.#firstLoudAt = at - 20;
      this.#loudRun++;
      this.#lastLoudAt = at;
      if (this.#speechStart === null && this.#loudRun >= ONSET_FRAMES) {
        this.#speechStart = this.#firstLoudAt;
        this.#handlers.started(this.#firstLoudAt);
      }
      return;
    }
    this.#loudRun = 0;
    if (this.#speechStart !== null && at - this.#lastLoudAt >= settings.callerEndSilenceMs) {
      this.#handlers.ended(this.#speechStart, this.#lastLoudAt);
      this.#speechStart = null;
    }
  }

  get speaking(): boolean {
    return this.#speechStart !== null;
  }
}
