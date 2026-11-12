// Jedno volání Cloud TTS pro ověření klíče a názvů: node tools/cloud-tts/probe.ts <hlas> [model]
import { cloudSynthesize } from '../../src/cloud-tts/synthesize.ts';

const [voice = 'cs-CZ-Chirp3-HD-Kore', model] = process.argv.slice(2);
try {
  const result = await cloudSynthesize({ text: 'Dobrý den, tady Bára.', voice, ...(model === undefined ? {} : { model }) });
  console.log(`${voice} ${model ?? ''} ok ${(result.pcm.length / 2 / result.rate).toFixed(2)} s, ${result.rate} Hz, ${result.totalMs} ms`);
} catch (error) {
  console.log(`${voice} ${model ?? ''} ${(error as Error).message}`);
}
