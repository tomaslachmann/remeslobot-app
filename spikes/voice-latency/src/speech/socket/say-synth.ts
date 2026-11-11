// Zástupná syntéza pro variantu B: macOS `say -v Zuzana` přímo do L16 16 kHz.
// Skutečná varianta B potřebuje cloudové TTS (Azure Speech nebo ElevenLabs); klíč v .env zatím není.
// Výměna = jiná funkce stejného tvaru (text → PCM L16 16 kHz mono), viz Synthesizer.
import { execFile } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { promisify } from 'node:util';
import { parseWav } from '../../audio/wav.ts';

export type Synthesizer = (text: string) => Promise<Buffer>;

const run = promisify(execFile);

export const saySynth: Synthesizer = async (text) => {
  const dir = mkdtempSync(join(tmpdir(), 'bara-say-'));
  const file = join(dir, 'out.wav');
  try {
    await run('say', ['-v', 'Zuzana', '-o', file, '--file-format=WAVE', '--data-format=LEI16@16000', text]);
    return parseWav(readFileSync(file)).data;
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
};
