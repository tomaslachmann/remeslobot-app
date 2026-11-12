// Poslechový soubor skupiny: před každým hlasem jeho jméno přes `say -v Zuzana` („Hlas Kore“), mezery 0,6 s, m4a.
import { execFile } from 'node:child_process';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { promisify } from 'node:util';
import { readPcm, silence, writePcm } from '../../src/audio/ffmpeg.ts';

const run = promisify(execFile);
const GAP_S = 0.6;

export async function sayName(text: string, rate: number): Promise<Buffer> {
  const dir = mkdtempSync(join(tmpdir(), 'bara-name-'));
  try {
    const file = join(dir, 'name.aiff');
    await run('say', ['-v', 'Zuzana', '-o', file, text]);
    return await readPcm(file, rate);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
}

export async function writeCompilation(entries: { voice: string; file: string }[], rate: number, out: string): Promise<void> {
  const parts: Buffer[] = [];
  for (const entry of entries) {
    parts.push(await sayName(`Hlas ${entry.voice}`, rate), silence(GAP_S, rate), await readPcm(entry.file, rate), silence(GAP_S, rate));
  }
  await writePcm(Buffer.concat(parts), rate, out);
}
