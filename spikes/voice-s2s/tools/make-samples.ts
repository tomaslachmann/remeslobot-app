// Testovací věty bez hovoru: macOS `say -v Zuzana` → L16 16 kHz mono (.raw) podle tools/script.ts.
// Syntézu bere ze spikes/voice-latency (jen čtení). Použití: node tools/make-samples.ts
import '../src/config/data-dir.ts';
import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { sayPcm } from '../../voice-latency/src/speech/socket/say-synth.ts';
import { settings } from '../src/config/settings.ts';
import { script } from './script.ts';

const dir = join(settings.dataDir, 'samples');
mkdirSync(dir, { recursive: true });
for (const [index, line] of script.entries()) {
  const name = String(index + 1).padStart(2, '0');
  const pcm = await sayPcm(line.text);
  writeFileSync(join(dir, `${name}.raw`), pcm);
  console.log(`${name}.raw ${(pcm.length / 32_000).toFixed(2)} s${line.barge ? ' [barge]' : ''}  ${line.text}`);
}
