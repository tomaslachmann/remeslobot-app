// Poslechové soubory: PCM 16 kHz mono z Azure (WAV) a hlášky `say -v Zuzana` („před“, „po“) se slepí
// s krátkým tichem do jednoho WAV a ffmpeg ho převede na m4a (AAC). Bez nových balíčků.
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const RATE = 16_000;

/** PCM z WAV (najde chunk `data`, hlavička Azure i `say` nemusí mít přesně 44 B). */
export function pcmOf(wav: Buffer): Buffer {
  let at = 12;
  while (at + 8 <= wav.length) {
    const size = wav.readUInt32LE(at + 4);
    if (wav.toString('ascii', at, at + 4) === 'data') return wav.subarray(at + 8, at + 8 + size);
    at += 8 + size + (size % 2);
  }
  throw new Error('WAV bez chunku data');
}

export const silence = (ms: number): Buffer => Buffer.alloc(Math.round((RATE * ms) / 1000) * 2);

/** Hláška hlasem Zuzana (macOS `say`) jako PCM 16 kHz. */
export function announce(text: string): Buffer {
  const dir = mkdtempSync(join(tmpdir(), 'say-'));
  try {
    const file = join(dir, 'say.wav');
    execFileSync('say', ['-v', 'Zuzana', '--file-format=WAVE', `--data-format=LEI16@${RATE}`, '-o', file, text]);
    return pcmOf(readFileSync(file));
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
}

function wavOf(pcm: Buffer): Buffer {
  const header = Buffer.alloc(44);
  header.write('RIFF', 0, 'ascii');
  header.writeUInt32LE(36 + pcm.length, 4);
  header.write('WAVEfmt ', 8, 'ascii');
  header.writeUInt32LE(16, 16);
  header.writeUInt16LE(1, 20);
  header.writeUInt16LE(1, 22);
  header.writeUInt32LE(RATE, 24);
  header.writeUInt32LE(RATE * 2, 28);
  header.writeUInt16LE(2, 32);
  header.writeUInt16LE(16, 34);
  header.write('data', 36, 'ascii');
  header.writeUInt32LE(pcm.length, 40);
  return Buffer.concat([header, pcm]);
}

/** Části PCM s tichem 400 ms mezi sebou do m4a. */
export function writeM4a(path: string, parts: Buffer[]): void {
  const dir = mkdtempSync(join(tmpdir(), 'clip-'));
  try {
    const wav = join(dir, 'clip.wav');
    writeFileSync(wav, wavOf(Buffer.concat(parts.flatMap((part) => [part, silence(400)]))));
    execFileSync('ffmpeg', ['-y', '-loglevel', 'error', '-i', wav, '-c:a', 'aac', '-b:a', '64k', path]);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
}
