// Převod času v audiu (sekundy od začátku streamu, jak je hlásí Deepgram) na wall clock.
// Každý rámec od Vonage nese ~20 ms zvuku a přichází, až je celý nahraný: jeho konec ≈ čas příchodu.
export class AudioClock {
  #frameEnds: number[] = []; // offset konce rámce v bajtech
  #arrivals: number[] = []; // Date.now() při příchodu rámce
  #bytes = 0;
  readonly #bytesPerSecond: number;

  constructor(bytesPerSecond = 32_000) {
    this.#bytesPerSecond = bytesPerSecond;
  }

  push(bytes: number, at = Date.now()): void {
    this.#bytes += bytes;
    this.#frameEnds.push(this.#bytes);
    this.#arrivals.push(at);
  }

  get seconds(): number {
    return this.#bytes / this.#bytesPerSecond;
  }

  /** Wall clock (ms) okamžiku `seconds` v audiu; null, pokud ten zvuk ještě nepřišel. */
  wallAt(seconds: number): number | null {
    const offset = seconds * this.#bytesPerSecond;
    let low = 0;
    let high = this.#frameEnds.length - 1;
    if (high < 0 || offset > this.#frameEnds[high]!) return null;
    while (low < high) {
      const mid = (low + high) >> 1;
      if (this.#frameEnds[mid]! < offset) low = mid + 1;
      else high = mid;
    }
    const remainingMs = ((this.#frameEnds[low]! - offset) / this.#bytesPerSecond) * 1000;
    return Math.round(this.#arrivals[low]! - remainingMs);
  }
}

/** Hlasitost rámce L16 v dBFS. */
export function frameDbfs(frame: Buffer): number {
  let sum = 0;
  const samples = Math.floor(frame.length / 2);
  for (let i = 0; i < samples; i++) {
    const sample = frame.readInt16LE(i * 2) / 32_768;
    sum += sample * sample;
  }
  return samples === 0 ? -120 : 10 * Math.log10(sum / samples + 1e-12);
}
