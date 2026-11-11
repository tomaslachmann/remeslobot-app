// Jeden přepis běžící nad zvukem hovoru: převádí události poskytovatele na promluvy s časy
// a zapisuje je do deníku. Hlavní stopa řídí výměny, srovnávací stopy (`?compare=`) jen zapisují.
import type { AudioClock } from '../audio/clock.ts';
import { UtteranceAssembler, type Utterance } from '../conversation/utterance.ts';
import type { Journal } from '../metrics/journal.ts';
import type { Transcriber, TranscriberFactory, TranscriberOptions } from '../stt/transcriber.ts';

export type TimedUtterance = Utterance & { speechStartAt: number | null; speechEndAt: number | null };

export type TrackOptions = {
  factory: TranscriberFactory;
  settings: TranscriberOptions;
  primary: boolean;
  clock: AudioClock;
  journal: Journal;
  call: string | null;
  /** Slova volajícího (interim i final) — pro barge-in. */
  onWords?(text: string): void;
  onUtterance?(utterance: TimedUtterance): void;
};

export class TranscriptionTrack {
  readonly #options: TrackOptions;
  readonly #assembler = new UtteranceAssembler();
  readonly #transcriber: Transcriber;

  constructor(options: TrackOptions) {
    this.#options = options;
    const { factory, journal, call, clock } = options;
    const provider = factory.name;
    const base = { call, provider, primary: options.primary };
    try {
      this.#transcriber = factory.open(
        {
          transcript: (event) => {
            const processed = event.processedUntil ?? event.end;
            journal.write({
              type: 'stt',
              ...base,
              kind: event.kind,
              end_of_utterance: event.endOfUtterance,
              audio_start: event.start,
              audio_end: processed,
              audio_end_wall: clock.wallAt(processed),
              last_word_end_wall: clock.wallAt(event.end),
              confidence: event.confidence,
              text: event.text,
            });
            options.onWords?.(event.text);
            this.#emit(this.#assembler.onTranscript(event));
          },
          utteranceEnd: (lastWordEnd) => {
            journal.write({ type: 'stt_utterance_end', ...base, last_word_end: lastWordEnd, wall: clock.wallAt(lastWordEnd) });
            this.#emit(this.#assembler.onUtteranceEnd());
          },
          note: (type, data) => journal.write({ type, ...base, ...data }),
          failed: (reason) => journal.write({ type: 'stt_error', ...base, reason }),
        },
        options.settings,
      );
    } catch (error) {
      journal.write({ type: 'stt_error', ...base, reason: (error as Error).message });
      this.#transcriber = { send() {}, close() {} };
    }
  }

  send(audio: Buffer): void {
    this.#transcriber.send(audio);
  }

  close(): void {
    this.#transcriber.close();
  }

  #emit(utterance: Utterance | null): void {
    if (utterance === null) return;
    const { clock, journal, call, factory, primary } = this.#options;
    const timed: TimedUtterance = {
      ...utterance,
      speechStartAt: clock.wallAt(utterance.firstWordStart),
      speechEndAt: clock.wallAt(utterance.lastWordEnd),
    };
    journal.write({
      type: 'utterance',
      call,
      provider: factory.name,
      primary,
      text: timed.text,
      trigger: timed.trigger,
      speech_start_at: timed.speechStartAt,
      speech_end_at: timed.speechEndAt,
      final_at: timed.finalAt,
      first_interim_at: timed.firstInterimAt,
      interim_count: timed.interimCount,
    });
    this.#options.onUtterance?.(timed);
  }
}
