// Nahrávka jako PCM16 16 kHz mono: `.wav` (jakýkoli vzorkovací kmitočet, použije se první kanál) nebo `.raw` (už 16 kHz mono).
// Doporučený postup je předem převést `ffmpeg`em (README-109); převzorkování zde je jednoduché a slouží jako pojistka.
import { readFileSync } from 'node:fs';
import { channelSamples, parseWav } from '../audio/wav.ts';
import { Resampler } from '../audio/resample.ts';

export function loadPcm16k(path: string): Buffer {
  const file = readFileSync(path);
  if (path.endsWith('.raw')) return file;
  const wav = parseWav(file);
  const samples = channelSamples(wav, 0);
  const mono = Buffer.alloc(samples.length * 2);
  samples.forEach((value, i) => mono.writeInt16LE(Math.max(-32_768, Math.min(32_767, Math.round(value * 32_768))), i * 2));
  return wav.sampleRate === 16_000 ? mono : new Resampler(wav.sampleRate, 16_000).push(mono);
}
