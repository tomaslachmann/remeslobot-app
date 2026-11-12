// Latence Cloud TTS na 10 větách Báry: první bajt (hlavičky odpovědi) a celek, medián a p90. Unární REST,
// první bajt je proto skoro celá syntéza. Použití: node tools/cloud-tts/latency.ts [varianta…] (výchozí Chirp Kore).
import '../../src/config/env.ts';
import { appendFileSync } from 'node:fs';
import { join } from 'node:path';
import { summarize } from '../../../voice-latency/src/report/stats.ts';
import { cloudSynthesize } from '../../src/cloud-tts/synthesize.ts';
import { dataDir } from '../../src/config/env.ts';
import { BARA_SENTENCES } from '../tts/sentences.ts';
import { CHIRP_VARIANTS, GEMINI_VARIANTS, LEGACY_VARIANTS } from './variants.ts';

const wanted = process.argv.slice(2);
const all = [...CHIRP_VARIANTS, ...LEGACY_VARIANTS, ...GEMINI_VARIANTS];
const variants = wanted.length === 0 ? all.filter((variant) => variant.label === 'Chirp Kore') : all.filter((variant) => wanted.includes(variant.label));
const s = (ms: number | null) => (ms === null ? '–' : `${(ms / 1000).toFixed(2)} s`);

for (const variant of variants) {
  const first: number[] = [];
  const total: number[] = [];
  let seconds = 0;
  let chars = 0;
  await cloudSynthesize(variant.request('Zahřátí spojení.')).catch(() => undefined);
  for (const text of BARA_SENTENCES) {
    try {
      const result = await cloudSynthesize(variant.request(text));
      first.push(result.firstByteMs);
      total.push(result.totalMs);
      seconds += result.pcm.length / 2 / result.rate;
      chars += text.length;
      appendFileSync(join(dataDir, 'cloud-tts', 'latency.jsonl'), `${JSON.stringify({ at: Date.now(), variant: variant.label, text, ...result, pcm: undefined })}\n`);
    } catch (error) {
      console.log(`${variant.label} CHYBA ${(error as Error).message.slice(0, 200)}`);
      break;
    }
  }
  const f = summarize(first);
  const t = summarize(total);
  console.log(`${variant.label.padEnd(36)} první bajt ${s(f.median)} / p90 ${s(f.p90)}, celek ${s(t.median)} / ${s(t.p90)}, zvuk ${seconds.toFixed(1)} s, ${chars} znaků = ${(chars / seconds).toFixed(1)} znaků/s, n=${f.n}`);
}
