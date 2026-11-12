// W6g krok 1–2: latence Gemini TTS (první zvuk a celá věta) a tokeny za sekundu zvuku z usage, proti Vlastě
// (REST po větách, +15 %) na stejných větách. Výstup tabulka a data/tts-latency.jsonl.
// Použití: node tools/tts/latency.ts [hlas = Kore] [api,api…] [model,model…]
import '../../src/config/env.ts';
import { appendFileSync } from 'node:fs';
import { join } from 'node:path';
import { summarize } from '../../../voice-latency/src/report/stats.ts';
import { settings } from '../../../voice-s2s/src/config/settings.ts';
import { speechRate } from '../../../voice-s2s/src/speech/azure/rate.ts';
import { synthesize } from '../../../voice-s2s/src/speech/azure/rest-synth.ts';
import { gemini } from '../../src/config/gemini.ts';
import { ttsCostUsd, ttsStream } from '../../src/gemini/tts/tts-api.ts';
import { BARA_SENTENCES } from './sentences.ts';

const voice = process.argv[2] ?? 'Kore';
const apis = (process.argv[3] ?? 'generate,interactions').split(',');
const models = (process.argv[4] ?? Object.keys(gemini.ttsModels).join(',')).split(',');
const out = join(settings.dataDir, 'tts-latency.jsonl');

type Sample = { firstMs: number; totalMs: number; seconds: number; tokens: number; usd: number };

async function measure(run: () => AsyncGenerator<Buffer, unknown> | AsyncIterable<Buffer>, rate: number): Promise<Sample & { usage: unknown }> {
  const start = Date.now();
  let firstMs = 0;
  let bytes = 0;
  const iterator = (run() as AsyncIterable<Buffer>)[Symbol.asyncIterator]();
  let step = await iterator.next();
  for (; !step.done; step = await iterator.next()) {
    firstMs ||= Date.now() - start;
    bytes += step.value.length;
  }
  return { firstMs, totalMs: Date.now() - start, seconds: bytes / 2 / rate, tokens: 0, usd: 0, usage: step.value };
}

const results = new Map<string, Sample[]>();
const record = (label: string, sample: Sample, text: string) => {
  results.set(label, [...(results.get(label) ?? []), sample]);
  appendFileSync(out, `${JSON.stringify({ at: Date.now(), label, voice, text, ...sample })}\n`);
};

for (const text of BARA_SENTENCES) {
  for (const api of apis) {
    for (const model of models) {
      const sample = await measure(() => ttsStream(api)({ model, voice, text, style: gemini.tts.style }), gemini.outputRate);
      const usage = sample.usage as { textTokens: number; audioTokens: number };
      record(`${api} ${model}`, { ...sample, tokens: usage.audioTokens, usd: ttsCostUsd(model, usage) }, text);
    }
  }
  const vlasta = await measure(() => synthesize({ text, voice: settings.azureTts.voice, rate: speechRate(null), signal: AbortSignal.timeout(20_000) }), 16_000);
  record('azure vlasta +15 %', { ...vlasta, tokens: 0, usd: (text.length / 1e6) * settings.azureTts.usdPerMillionChars }, text);
}

const s = (ms: number | null) => (ms === null ? '–' : `${(ms / 1000).toFixed(2)} s`);
for (const [label, samples] of results) {
  const first = summarize(samples.map((sample) => sample.firstMs));
  const total = summarize(samples.map((sample) => sample.totalMs));
  const seconds = samples.reduce((sum, sample) => sum + sample.seconds, 0);
  const tokens = samples.reduce((sum, sample) => sum + sample.tokens, 0);
  const usd = samples.reduce((sum, sample) => sum + sample.usd, 0);
  console.log(`${label.padEnd(40)} první zvuk ${s(first.median)} / p90 ${s(first.p90)}, celá věta ${s(total.median)} / ${s(total.p90)}, zvuk ${seconds.toFixed(1)} s, ${seconds > 0 ? (tokens / seconds).toFixed(1) : '–'} tok/s, ${usd.toFixed(5)} USD = ${seconds > 0 ? ((usd / seconds) * 60).toFixed(4) : '–'} USD/min řeči`);
}
