// Latence streamovaného Cloud TTS (gRPC StreamingSynthesize) na 10 větách Báry: první zvuk a celek, medián a p90.
// Použití: node tools/cloud-tts/latency-stream.ts [varianta…] (výchozí Chirp Kore + Gemini Kore).
import '../../src/config/env.ts';
import { summarize } from '../../../voice-latency/src/report/stats.ts';
import { closeStreamChannel, cloudStream } from '../../src/cloud-tts/stream.ts';
import { BARA_SENTENCES } from '../tts/sentences.ts';
import { CHIRP_VARIANTS, GEMINI_VARIANTS } from './variants.ts';

const wanted = process.argv.slice(2);
const all = [...CHIRP_VARIANTS, ...GEMINI_VARIANTS];
const variants = wanted.length === 0 ? all.filter((variant) => variant.label === 'Chirp Kore' || variant.label.startsWith('gemini')) : all.filter((variant) => wanted.includes(variant.label));
const s = (ms: number | null) => (ms === null ? '–' : `${(ms / 1000).toFixed(2)} s`);

for (const variant of variants) {
  const first: number[] = [];
  const total: number[] = [];
  let seconds = 0;
  await cloudStream(variant.request('Zahřátí spojení.')).catch(() => undefined);
  for (const text of BARA_SENTENCES) {
    try {
      const result = await cloudStream(variant.request(text));
      first.push(result.firstByteMs);
      total.push(result.totalMs);
      seconds += result.chunks.reduce((sum, chunk) => sum + chunk.length, 0) / 2 / result.rate;
    } catch (error) {
      console.log(`${variant.label} CHYBA ${(error as Error).message.slice(0, 200)}`);
      break;
    }
  }
  const f = summarize(first);
  const t = summarize(total);
  console.log(`${variant.label.padEnd(40)} stream první zvuk ${s(f.median)} / p90 ${s(f.p90)}, celek ${s(t.median)} / ${s(t.p90)}, zvuk ${seconds.toFixed(1)} s, n=${f.n}`);
}
closeStreamChannel();
