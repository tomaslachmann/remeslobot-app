// Skládá promluvu z finálních výsledků přepisu. Konec promluvy = konec podle poskytovatele
// (endOfUtterance), záloha = utteranceEnd (Deepgram UtteranceEnd pro hlučné linky).
import type { TranscriptEvent } from '../stt/transcriber.ts';

export type Utterance = {
  text: string;
  /** Začátek prvního a konec posledního slova v sekundách audia. */
  firstWordStart: number;
  lastWordEnd: number;
  trigger: 'end_of_utterance' | 'utterance_end';
  finalAt: number;
  /** Kdy přišel první interim výsledek této promluvy. */
  firstInterimAt: number | null;
  interimCount: number;
};

export class UtteranceAssembler {
  #parts: string[] = [];
  #firstWordStart: number | null = null;
  #lastWordEnd = 0;
  #firstInterimAt: number | null = null;
  #interimCount = 0;

  /** Vrátí hotovou promluvu, pokud touto událostí skončila. */
  onTranscript(event: TranscriptEvent, at = Date.now()): Utterance | null {
    if (event.kind === 'interim') {
      this.#firstInterimAt ??= at;
      this.#interimCount++;
      return null;
    }
    this.#parts.push(event.text);
    this.#firstWordStart ??= event.start;
    this.#lastWordEnd = event.end;
    return event.endOfUtterance ? this.#flush('end_of_utterance', at) : null;
  }

  onUtteranceEnd(at = Date.now()): Utterance | null {
    return this.#flush('utterance_end', at);
  }

  #flush(trigger: Utterance['trigger'], at: number): Utterance | null {
    if (this.#parts.length === 0) return null;
    const utterance: Utterance = {
      text: this.#parts.join(' '),
      firstWordStart: this.#firstWordStart ?? 0,
      lastWordEnd: this.#lastWordEnd,
      trigger,
      finalAt: at,
      firstInterimAt: this.#firstInterimAt,
      interimCount: this.#interimCount,
    };
    this.#parts = [];
    this.#firstWordStart = null;
    this.#firstInterimAt = null;
    this.#interimCount = 0;
    return utterance;
  }
}
