// Skládá promluvu z finálních výsledků Deepgramu. Konec promluvy = `speech_final` (endpointing),
// záloha = `UtteranceEnd` (pro hlučné linky, kde endpointing nepřijde).
import type { DeepgramResult } from '../stt/deepgram.ts';

export type Utterance = {
  text: string;
  /** Začátek prvního a konec posledního slova v sekundách audia. */
  firstWordStart: number;
  lastWordEnd: number;
  trigger: 'speech_final' | 'utterance_end';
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

  /** Vrátí hotovou promluvu, pokud tímto výsledkem skončila. */
  onResult(result: DeepgramResult, at = Date.now()): Utterance | null {
    const alternative = result.channel.alternatives[0];
    const words = alternative?.words ?? [];
    if (!result.is_final) {
      if (alternative?.transcript) {
        this.#firstInterimAt ??= at;
        this.#interimCount++;
      }
      return null;
    }
    if (alternative?.transcript) {
      this.#parts.push(alternative.transcript);
      this.#firstWordStart ??= words[0]?.start ?? result.start;
      this.#lastWordEnd = words.at(-1)?.end ?? result.start + result.duration;
    }
    return result.speech_final ? this.#flush('speech_final', at) : null;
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
