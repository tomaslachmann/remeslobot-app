// Poslechový m4a Cloud TTS: před každou variantou její jméno přes `say -v Zuzana`, mezi nimi 0,6 s ticha.
// Použije uložené WAVy Gemini 3.8 Kore z data/r-test (věta s Ř) pro srovnání. Útrata do data/cloud-tts/spend.jsonl.
// Použití: node tools/cloud-tts/listen.ts [Chirp|Gemini|all]  → data/cloud-tts/cloud-tts.m4a
import '../../src/config/env.ts';
import { appendFileSync, existsSync, mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { readPcm, silence, writePcm } from '../../src/audio/ffmpeg.ts';
import { cloudSynthesize } from '../../src/cloud-tts/synthesize.ts';
import { dataDir } from '../../src/config/env.ts';
import { sayName } from '../r-test/compilation.ts';
import { CHIRP_VARIANTS, GEMINI_VARIANTS, LEGACY_VARIANTS } from './variants.ts';

const RATE = 24_000;
const SENTENCES = [
  'Řemeslník vám to zařídí, potřebujete zaměření příští středu v Přerově.',
  'Pane Lakatoši, volný je pátek dvacátého listopadu odpoledne, mezi druhou a čtvrtou.',
  'Vaše číslo je sedm sedm sedm, jedna dva tři, čtyři pět šest. Je to tak?',
  'Řemeslník uvedl dva tisíce pět set korun včetně daně.',
];
const out = join(dataDir, 'cloud-tts');
mkdirSync(out, { recursive: true });
const gap = silence(0.6, RATE);

const filter = process.argv[2] ?? 'all';
const variants = [...(filter === 'Gemini' ? [] : CHIRP_VARIANTS), ...(filter === 'Chirp' ? [] : [...LEGACY_VARIANTS, ...GEMINI_VARIANTS])];
const parts: Buffer[] = [];
let chars = 0;

for (const variant of variants) {
  const audio: Buffer[] = [];
  try {
    for (const [index, text] of SENTENCES.entries()) {
      const result = await cloudSynthesize(variant.request(text));
      const file = join(out, `${variant.label.replace(/\W+/g, '-')}-${index + 1}.wav`);
      await writePcm(result.pcm, result.rate, file);
      audio.push(await readPcm(file, RATE), gap);
      chars += text.length;
      appendFileSync(join(out, 'spend.jsonl'), `${JSON.stringify({ at: Date.now(), variant: variant.label, chars: text.length, seconds: result.pcm.length / 2 / result.rate, usd: ((result.pcm.length / 2 / result.rate) / 60) * variant.usdPerMinute })}\n`);
    }
  } catch (error) {
    console.log(`${variant.label} CHYBA ${(error as Error).message.slice(0, 200)}`);
    continue;
  }
  parts.push(await sayName(variant.spoken, RATE), gap, ...audio);
  console.log(`${variant.label} ok ${(audio.reduce((sum, b) => sum + b.length, 0) / 2 / RATE).toFixed(1)} s`);
}

// Gemini 3.8 Kore z Gemini API: uložené nahrávky jen věty s Ř.
for (const model of ['gemini-3.8-flash-lite-tts', 'gemini-3.8-flash-tts']) {
  const file = join(dataDir, 'r-test', `${model}-Kore.wav`);
  if (existsSync(file)) parts.push(await sayName(`${model.replace('gemini-', 'Gemini ').replace(/-/g, ' ')} Kore, jen první věta`, RATE), gap, await readPcm(file, RATE), gap);
}
await writePcm(Buffer.concat(parts), RATE, join(out, 'cloud-tts.m4a'));
console.log(`znaků ${chars}, m4a ${join(out, 'cloud-tts.m4a')}`);
