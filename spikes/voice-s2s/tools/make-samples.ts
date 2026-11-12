// Testovací věty bez hovoru: macOS `say -v Zuzana` → L16 16 kHz mono (.raw) do data/samples/<scénář>/
// podle tools/script.ts. Syntézu bere ze spikes/voice-latency (jen čtení). Použití: node tools/make-samples.ts [scénář]
import '../src/config/data-dir.ts';
import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { sayPcm } from '../../voice-latency/src/speech/socket/say-synth.ts';
import { settings } from '../src/config/settings.ts';
import { sampleName, scripts } from './script.ts';

const only = process.argv[2];
for (const [scriptName, script] of Object.entries(scripts).filter(([name]) => only === undefined || name === only)) {
  const dir = join(settings.dataDir, 'samples', scriptName);
  mkdirSync(dir, { recursive: true });
  for (const [index, line] of script.entries()) {
    const pcm = await sayPcm(line.text);
    writeFileSync(join(dir, sampleName(index)), pcm);
    console.log(`${scriptName}/${sampleName(index)} ${(pcm.length / 32_000).toFixed(2)} s${line.barge ? ' [barge]' : ''}  ${line.text}`);
  }
}
