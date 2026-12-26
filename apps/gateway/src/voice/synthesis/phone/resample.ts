/**
 * Převzorkování PCM16 mono 24 → 16 kHz filtrem FIR (vážený sinc, okno Hamming) na společných 48 kHz.
 * Pásmo nad 8 kHz se musí odstranit dřív, než se přeloží do řeči; nejvíc by utrpěly sykavky.
 */
const taps = 63;
const cutoff = 7_500 / 48_000;
const middle = (taps - 1) / 2;
const filter = Array.from({ length: taps }, (_, i) => {
  const x = 2 * Math.PI * cutoff * (i - middle);
  const sinc = x === 0 ? 1 : Math.sin(x) / x;
  return sinc * (0.54 - 0.46 * Math.cos((2 * Math.PI * i) / (taps - 1)));
});

/** Mezi vstupními vzorky jsou na 48 kHz nuly, výstup proto střídá sudé a liché koeficienty se součtem 1. */
const phases = [0, 1].map((offset) => {
  const part = filter.filter((_, i) => i % 2 === offset);
  const sum = part.reduce((total, value) => total + value, 0);
  return part.map((value) => value / sum);
});
const history = phases[0]!.length - 1;

/**
 * Převodník jednoho úseku; stav nese přes rámce. Vstup má vždy násobek tří vzorků (6 bajtů).
 * Zpoždění filtru je 0,65 ms, o tolik se zkrátí konec úseku, který vyjde přesně na rámec.
 */
export function phoneResampler() {
  let past = new Array<number>(history).fill(0);

  return (input: Buffer): Buffer => {
    const samples = [...past];
    for (let i = 0; i < input.length; i += 2) samples.push(input.readInt16LE(i));
    past = samples.slice(-history);

    const output = Buffer.alloc((input.length / 3) * 2);
    for (let i = 0; i < output.length / 2; i++) {
      const newest = history + Math.floor((i * 3) / 2);
      const value = phases[i % 2]!.reduce((total, weight, age) => total + weight * samples[newest - age]!, 0);
      output.writeInt16LE(Math.max(-32_768, Math.min(32_767, Math.round(value))), i * 2);
    }
    return output;
  };
}
