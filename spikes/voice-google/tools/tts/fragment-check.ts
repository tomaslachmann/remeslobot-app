// Kontrola, jestli Gemini TTS úsek věty sám nedoplní: syntéza (generate) → 16 kHz WAV → Azure STT (Lexical,
// heardAs ze spikes/voice-prompt, jen čtení) a audio tokeny proti délce textu. Použití: node tools/tts/fragment-check.ts ["úsek" …]
import '../../src/config/env.ts';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { Resampler } from '../../../voice-latency/src/audio/resample.ts';
import { heardAs } from '../../../voice-prompt/src/azure/recognize.ts';
import { writePcm } from '../../src/audio/ffmpeg.ts';
import { gemini } from '../../src/config/gemini.ts';
import { ttsStream } from '../../src/gemini/tts/tts-api.ts';

const fragments = process.argv.length > 2 ? process.argv.slice(2) : ['listopadu dopoledne, mezi 8 a 12 hodinou, případně pátek 20.', 'Máme volný čtvrtek 19.', 'listopadu odpoledne.'];
const dir = mkdtempSync(join(tmpdir(), 'bara-fragment-'));
try {
  for (const text of fragments) {
    for (const model of Object.keys(gemini.ttsModels)) {
      const resample = new Resampler(gemini.ttsRate, 16_000);
      const parts: Buffer[] = [];
      const chunks = ttsStream('generate')({ model, voice: gemini.tts.voice, text, style: null });
      let step = await chunks.next();
      for (; !step.done; step = await chunks.next()) parts.push(resample.push(step.value));
      const file = join(dir, 'clip.wav');
      await writePcm(Buffer.concat(parts), 16_000, file);
      const seconds = Buffer.concat(parts).length / 32_000;
      console.log(`${model} | ${text} | ${step.value.audioTokens} tok (${(step.value.audioTokens / text.length).toFixed(1)}/zn.), ${seconds.toFixed(1)} s | slyšet: ${await heardAs(readFileSync(file))}`);
    }
  }
} finally {
  rmSync(dir, { recursive: true, force: true });
}
