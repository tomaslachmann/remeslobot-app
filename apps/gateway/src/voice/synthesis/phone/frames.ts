import { SpeechFailed } from '../speech.ts';
import { phoneResampler } from './resample.ts';

// 20 ms mono PCM16 na 24 kHz. Jeden rámec patří vždy jedinému úseku.
const inputSize = 960;

/** Hranice paketů SSE nemusí být ani na hranici vzorku. Jen poslední rámec doplníme tichem. */
export async function* phoneFrames(chunks: AsyncIterable<Buffer>) {
  const input = Buffer.alloc(inputSize);
  const convert = phoneResampler();
  let used = 0;
  for await (const chunk of chunks) {
    let offset = 0;
    while (offset < chunk.length) {
      const copied = chunk.copy(input, used, offset);
      offset += copied;
      used += copied;
      if (used === inputSize) {
        yield convert(input);
        used = 0;
      }
    }
  }
  if (used === 0) return;
  if (used % 2 !== 0) throw new SpeechFailed('speech_failed');
  yield convert(input.fill(0, used));
}
