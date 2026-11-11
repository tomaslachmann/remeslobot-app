// Proudové převzorkování PCM16 mono lineární interpolací (16 → 24 kHz pro OpenAI, 24 → 16 kHz pro Vonage).
// Při snižování frekvence nejdřív jednoduchý dolní propust [1 2 1]/4 proti aliasingu.
export class Resampler {
  readonly #step: number;
  readonly #lowPass: boolean;
  #position = 0; // pozice dalšího výstupního vzorku vůči začátku bufferu (ve vstupních vzorcích)
  #tail: number[] = []; // poslední vstupní vzorky z předchozího kousku
  #odd: Buffer = Buffer.alloc(0);

  constructor(fromRate: number, toRate: number) {
    this.#step = fromRate / toRate;
    this.#lowPass = toRate < fromRate;
  }

  push(chunk: Buffer): Buffer {
    const data = this.#odd.length > 0 ? Buffer.concat([this.#odd, chunk]) : chunk;
    const whole = data.length - (data.length % 2);
    this.#odd = Buffer.from(data.subarray(whole));
    const input = [...this.#tail];
    for (let offset = 0; offset < whole; offset += 2) input.push(data.readInt16LE(offset));
    const samples = this.#lowPass ? input.map((value, i) => ((input[i - 1] ?? value) + 2 * value + (input[i + 1] ?? value)) / 4) : input;

    const out: number[] = [];
    // Poslední vzorek chybí soused vpravo; zpracuje se v dalším kousku.
    while (this.#position + 1 < samples.length - 1) {
      const index = Math.floor(this.#position);
      const fraction = this.#position - index;
      out.push(samples[index]! * (1 - fraction) + samples[index + 1]! * fraction);
      this.#position += this.#step;
    }
    const keepFrom = Math.max(0, Math.floor(this.#position) - 1);
    this.#tail = input.slice(keepFrom);
    this.#position -= keepFrom;

    const buffer = Buffer.alloc(out.length * 2);
    out.forEach((value, i) => buffer.writeInt16LE(Math.max(-32_768, Math.min(32_767, Math.round(value))), i * 2));
    return buffer;
  }
}
