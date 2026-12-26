import { SpeechFailed } from '../speech.ts';

// 20 ms mono PCM16. Jeden rámec patří vždy jedinému úseku.
const inputSize = 960;
const outputSize = 640;

/** Převzorkování 24 → 16 kHz. Dva průměry přes 1,5 vzorku sdílejí prostřední vzorek. */
function convert(input: Buffer): Buffer {
  const output = Buffer.alloc(outputSize);
  for (let i = 0, j = 0; i < inputSize; i += 6, j += 4) {
    const middle = input.readInt16LE(i + 2);
    output.writeInt16LE(Math.round((2 * input.readInt16LE(i) + middle) / 3), j);
    output.writeInt16LE(Math.round((middle + 2 * input.readInt16LE(i + 4)) / 3), j + 2);
  }
  return output;
}

/** Hranice paketů SSE nemusí být ani na hranici vzorku. Jen poslední rámec doplníme tichem. */
export async function* phoneFrames(chunks: AsyncIterable<Buffer>, signal: AbortSignal) {
  const input = Buffer.alloc(inputSize);
  let used = 0;
  for await (const chunk of chunks) {
    if (signal.aborted) return;
    let offset = 0;
    while (offset < chunk.length) {
      const copied = chunk.copy(input, used, offset);
      offset += copied;
      used += copied;
      if (used === inputSize) {
        yield convert(input);
        if (signal.aborted) return;
        used = 0;
      }
    }
  }
  if (signal.aborted || used === 0) return;
  if (used % 2 !== 0) throw new SpeechFailed('speech_failed');
  yield convert(input.fill(0, used));
}
