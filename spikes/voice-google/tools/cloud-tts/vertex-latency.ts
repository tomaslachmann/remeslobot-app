// Latence Gemini TTS přes Agent Platform (streamGenerateContent) na 10 větách Báry: první zvuk a celek, regiony
// střídavě (věta po větě), ať drift sítě nezkreslí jeden z nich. `styl` = přidá speechMetadata.style (gemini.tts.style).
// Použití: node tools/cloud-tts/vertex-latency.ts [model] [kola = 2] [styl]
import '../../src/config/env.ts';
import { summarize } from '../../../voice-latency/src/report/stats.ts';
import { gemini } from '../../src/config/gemini.ts';
import { ttsCostUsd, ttsStream, type TtsUsage } from '../../src/gemini/tts/tts-api.ts';
import { vertexPrewarm } from '../../src/gemini/tts/vertex.ts';
import { BARA_SENTENCES } from '../tts/sentences.ts';

const [model = 'gemini-3.8-flash-lite-tts', rounds = '2', withStyle] = process.argv.slice(2);
const style = withStyle === 'styl' ? gemini.tts.style : null;
const regions = ['eu', 'global'];
const s = (ms: number | null) => (ms === null ? '–' : `${(ms / 1000).toFixed(2)} s`);
const samples = new Map<string, { first: number[]; total: number[]; seconds: number; chars: number; usd: number }>(regions.map((region) => [region, { first: [], total: [], seconds: 0, chars: 0, usd: 0 }]));

for (const region of regions) await vertexPrewarm(region);
for (let round = 0; round < Number(rounds); round++) {
  for (const [index, text] of BARA_SENTENCES.entries()) {
    for (const region of (index + round) % 2 === 0 ? regions : [...regions].reverse()) {
      const start = Date.now();
      let first = 0;
      let bytes = 0;
      const chunks = ttsStream('vertex')({ model, voice: 'Kore', text, style, region });
      let step = await chunks.next();
      for (; !step.done; step = await chunks.next()) {
        first ||= Date.now() - start;
        bytes += step.value.length;
      }
      const sample = samples.get(region)!;
      sample.first.push(first);
      sample.total.push(Date.now() - start);
      sample.chars += text.length;
      sample.seconds += bytes / 2 / 24_000;
      sample.usd += ttsCostUsd(model, step.value as TtsUsage);
    }
  }
}
for (const [region, sample] of samples) {
  const f = summarize(sample.first);
  const t = summarize(sample.total);
  console.log(`${model} ${style === null ? 'bez stylu' : 'styl'} ${region.padEnd(6)} první zvuk ${s(f.median)} / p90 ${s(f.p90)}, celek ${s(t.median)} / ${s(t.p90)}, zvuk ${sample.seconds.toFixed(1)} s (${(sample.seconds / sample.chars).toFixed(3)} s/znak), ${sample.usd.toFixed(4)} USD, n=${f.n}`);
}
