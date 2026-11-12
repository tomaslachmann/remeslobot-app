// Krok 1 spiku Google: věta s Ř všemi hlasy Live API (native audio) a TTS modelů Gemini, které umí česky.
// Nahrávky data/r-test/<model>-<hlas>.wav, poslechové soubory data/r-test/<model>.m4a. Hotové nahrávky se
// přeskakují (jde navázat). Útrata do data/r-test/spend.jsonl. Použití: node tools/r-test.ts [live|tts]
import '../src/config/env.ts';
import { appendFileSync, existsSync, mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { settings } from '../../voice-s2s/src/config/settings.ts';
import { writePcm } from '../src/audio/ffmpeg.ts';
import { gemini, GEMINI_VOICES } from '../src/config/gemini.ts';
import { ttsCostUsd, ttsStream } from '../src/gemini/tts/tts-api.ts';
import { writeCompilation } from './r-test/compilation.ts';
import { liveSay } from './r-test/live-say.ts';

const SENTENCE = 'Řemeslník vám to zařídí, potřebujete zaměření příští středu v Přerově.';
const STYLE = 'mluv česky s rodilou českou výslovností';
const dir = join(settings.dataDir, 'r-test');
mkdirSync(dir, { recursive: true });

type Speak = (model: string, voice: string) => Promise<{ pcm: Buffer; usd: number; transcript?: string }>;
const groups: Record<string, { models: string[]; speak: Speak }> = {
  live: { models: Object.keys(gemini.livePrices), speak: (model, voice) => liveSay(model, voice, SENTENCE) },
  tts: { models: Object.keys(gemini.ttsModels), speak: (model, voice) => synthesize(model, voice) },
};

/** Celá věta přes Interactions API (styl v anotaci, model ho nečte nahlas). */
async function synthesize(model: string, voice: string): Promise<{ pcm: Buffer; usd: number }> {
  const chunks: Buffer[] = [];
  const stream = ttsStream('interactions')({ model, voice, text: SENTENCE, style: STYLE });
  let step = await stream.next();
  for (; !step.done; step = await stream.next()) chunks.push(step.value);
  return { pcm: Buffer.concat(chunks), usd: ttsCostUsd(model, step.value) };
}

async function withRetry<T>(work: () => Promise<T>, attempts = 4): Promise<T> {
  for (let attempt = 1; ; attempt++) {
    try {
      return await work();
    } catch (error) {
      if (attempt >= attempts) throw error;
      await new Promise((resolve) => setTimeout(resolve, 5_000 * attempt));
    }
  }
}

let total = 0;
for (const [group, { models, speak }] of Object.entries(groups).filter(([name]) => process.argv[2] === undefined || name === process.argv[2])) {
  for (const model of models) {
    const done: { voice: string; file: string }[] = [];
    for (const voice of GEMINI_VOICES) {
      const file = join(dir, `${model}-${voice}.wav`);
      if (!existsSync(file)) {
        try {
          const result = await withRetry(() => speak(model, voice));
          await writePcm(result.pcm, gemini.outputRate, file);
          total += result.usd;
          appendFileSync(join(dir, 'spend.jsonl'), `${JSON.stringify({ at: Date.now(), group, model, voice, usd: result.usd, seconds: result.pcm.length / 2 / gemini.outputRate, transcript: result.transcript })}\n`);
          console.log(`${model} ${voice} ${(result.pcm.length / 2 / gemini.outputRate).toFixed(1)} s ${result.usd.toFixed(5)} USD ${result.transcript ?? ''}`);
        } catch (error) {
          console.log(`${model} ${voice} CHYBA ${(error as Error).message}`);
          continue;
        }
      }
      done.push({ voice, file });
    }
    if (done.length > 0) await writeCompilation(done, gemini.outputRate, join(dir, `${model}.m4a`));
  }
}
console.log(`útrata tohoto běhu ${total.toFixed(4)} USD`);
