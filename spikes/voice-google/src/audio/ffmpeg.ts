// Uložení PCM16 mono do souboru přes ffmpeg (WAV i m4a podle přípony), bez vlastního zapisovače formátů.
import { execFile } from 'node:child_process';
import { promisify } from 'node:util';

const run = promisify(execFile);

export async function writePcm(pcm: Buffer, rate: number, file: string): Promise<void> {
  const args = ['-y', '-loglevel', 'error', '-f', 's16le', '-ar', String(rate), '-ac', '1', '-i', 'pipe:0'];
  const codec = file.endsWith('.m4a') ? ['-c:a', 'aac', '-b:a', '96k'] : [];
  await new Promise<void>((resolve, reject) => {
    const child = execFile('ffmpeg', [...args, ...codec, file], (error) => (error ? reject(error) : resolve()));
    child.stdin?.end(pcm);
  });
}

/** Libovolný zvukový soubor jako PCM16 mono v dané frekvenci. */
export async function readPcm(file: string, rate: number): Promise<Buffer> {
  const { stdout } = await run('ffmpeg', ['-loglevel', 'error', '-i', file, '-f', 's16le', '-ar', String(rate), '-ac', '1', 'pipe:1'], { encoding: 'buffer', maxBuffer: 1 << 28 });
  return stdout;
}

export const silence = (seconds: number, rate: number): Buffer => Buffer.alloc(Math.round(seconds * rate) * 2);
