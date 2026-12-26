import { randomUUID } from 'node:crypto';
import { createWriteStream } from 'node:fs';
import { log } from '../../../logging/logger.ts';
import type { CallMedia } from '../../media/socket.ts';

export const recordingsDirectory = '/recordings';
/** Názvy stop, které zakládá `record`; úklid (`retention.ts`) nic jiného nesmaže. */
export const trackName = /^[a-f0-9-]{36}-(in|out)\.pcm$/;

export function developmentRecording(env: NodeJS.ProcessEnv, directory = recordingsDirectory) {
  const flag = env.VOICE_RECORD_CALLS;
  if (!flag || flag === 'false' || flag === '0') return undefined;
  if ((flag !== 'true' && flag !== '1') || env.NODE_ENV !== 'development') {
    throw new Error('VOICE_RECORD_CALLS je povolené jen ve vývoji.');
  }
  return (media: CallMedia) => record(media, directory);
}

/**
 * Dvě lokální stopy L16 16 kHz, bez čísla v názvu; po týdnu je smaže `retention.ts`.
 * Stopa `out` není časově přesná: zachycuje odeslání, tedy až o 100 ms dřív, než rámec zazní.
 * Při pomalém disku hovor nezdržujeme.
 */
function record(media: CallMedia, directory: string) {
  const id = randomUUID();
  function track(name: string, subscribe: CallMedia['onAudio']) {
    const file = createWriteStream(`${directory}/${id}-${name}.pcm`, { flags: 'wx', mode: 0o600 });
    const unsubscribe = subscribe((pcm) => {
      if (!file.write(pcm)) file.destroy(new Error('Pomalý zápis.'));
    });
    file.on('error', () => {
      unsubscribe();
      log.error('call_recording_failed');
    });
    media.signal.addEventListener('abort', () => file.end(), { once: true });
  }
  track('in', media.onAudio);
  track('out', media.onSent);
}
