// Jedno streamované volání: node tools/cloud-tts/stream-probe.ts <hlas> [model]
import { closeStreamChannel, cloudStream } from '../../src/cloud-tts/stream.ts';

const [voice = 'cs-CZ-Chirp3-HD-Kore', model] = process.argv.slice(2);
try {
  const result = await cloudStream({ text: 'Dobrý den, tady Bára, asistentka řemeslníka.', voice, ...(model === undefined ? {} : { model }) });
  const bytes = result.chunks.reduce((sum, chunk) => sum + chunk.length, 0);
  console.log(`${voice} ${model ?? ''} ok ${(bytes / 2 / result.rate).toFixed(2)} s, ${result.chunks.length} kousků, první ${result.firstByteMs} ms, celek ${result.totalMs} ms`);
} catch (error) {
  console.log(`${voice} ${model ?? ''} ${(error as Error).message.slice(0, 400)}`);
}
closeStreamChannel();
