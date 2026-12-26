import { randomUUID } from 'node:crypto';
import type { SpeechUsage } from '../synthesis/speech.ts';
import { log } from '../../logging/logger.ts';

/** Jeden deník na hovor. Přepis nemá textový parametr, do logu patří jen značka. */
export function callJournal(caller: string | null) {
  const journalId = randomUUID();
  log.info('call_started', { journalId, caller: caller ? '***' : 'withheld' });

  return {
    status: (phase: 'started' | 'ringing' | 'answered' | 'media_closed' | 'completed' | 'failed') => log.info('call_status', { journalId, phase }),
    transcript: () => log.info('call_transcript_redacted', { journalId }),
    speech(seconds: number, complete: boolean, usage: SpeechUsage | undefined, anomaly: boolean) {
      log.info('speech_synthesized', { journalId, seconds, complete, ...usage });
      if (anomaly) log.warn('tts_anomaly', { journalId, seconds, ...usage });
    },
    end: () => log.info('call_ended', { journalId }),
  };
}
