// Lokální syntéza macOS `say -v Zuzana` do L16 16 kHz: vzorky pro testy a srovnávací varianta B bez cloudu.
import { execFile } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { promisify } from 'node:util';
import { parseWav } from '../../audio/wav.ts';
import type { Synthesizer } from './synthesizer.ts';

const run = promisify(execFile);

/** Celá věta jako PCM (pro vzorky). */
export async function sayPcm(text: string): Promise<Buffer> {
  const dir = mkdtempSync(join(tmpdir(), 'bara-say-'));
  const file = join(dir, 'out.wav');
  try {
    await run('say', ['-v', 'Zuzana', '-o', file, '--file-format=WAVE', '--data-format=LEI16@16000', text]);
    return parseWav(readFileSync(file)).data;
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
}

export const saySynth: Synthesizer = {
  async *stream(text) {
    yield await sayPcm(text);
  },
};
