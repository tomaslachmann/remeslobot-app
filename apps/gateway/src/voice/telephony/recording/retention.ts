import { readdir, stat, unlink } from 'node:fs/promises';
import { join } from 'node:path';
import { log } from '../../../logging/logger.ts';
import { recordingsDirectory, trackName } from './development.ts';

/** Rozhodnutí zakladatele 26. 12. 2026: vývojové nahrávky se mažou samy po týdnu. */
const retentionMs = 7 * 24 * 60 * 60_000;
const sweepEveryMs = 60 * 60_000;

/**
 * Smaže prošlé nahrávky hned a pak každou hodinu. Běží i s vypnutým nahráváním, aby po testu
 * nezůstaly ležet; bez složky nedělá nic a chyba úklidu službu neshodí.
 */
export function expireRecordings(directory = recordingsDirectory) {
  void sweep(directory);
  const timer = setInterval(() => void sweep(directory), sweepEveryMs).unref();
  return () => clearInterval(timer);
}

async function sweep(directory: string) {
  try {
    for (const name of await readdir(directory)) {
      if (trackName.test(name)) await expire(join(directory, name));
    }
  } catch (error) {
    if (!missing(error)) log.error('call_recording_cleanup_failed', { error });
  }
}

/** Jeden nesmazatelný soubor nesmí zastavit úklid ostatních. */
async function expire(path: string) {
  try {
    if (Date.now() - (await stat(path)).mtimeMs > retentionMs) await unlink(path);
  } catch (error) {
    if (!missing(error)) log.error('call_recording_cleanup_failed', { error });
  }
}

const missing = (error: unknown) => (error as NodeJS.ErrnoException).code === 'ENOENT';
