import { randomUUID } from 'node:crypto';
import { log } from '../../logging/logger.ts';

/** Jeden deník na hovor. Přepis nemá textový parametr, do logu patří jen značka. */
export function callJournal(caller: string | null) {
  const journalId = randomUUID();
  log.info('call_started', { journalId, caller: caller ? '***' : 'withheld' });

  return {
    transcript: () => log.info('call_transcript_redacted', { journalId }),
    end: () => log.info('call_ended', { journalId }),
  };
}
