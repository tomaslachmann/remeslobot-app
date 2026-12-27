import { randomUUID } from 'node:crypto';
import type { SpeechUsage } from '../synthesis/speech.ts';
import type { RoleSpend } from '@remeslobot/contracts';
import type { ResponseOutcome } from '../brain/brain.ts';
import { log } from '../../logging/logger.ts';

/** Jeden započatý úsek řeči; bez hlášených tokenů je spotřeba neznámá, ne nulová. */
type SpokenSegment = Partial<SpeechUsage> & {
  segmentId: number;
  model: string;
  seconds: number;
  complete: boolean;
  /** Zastavilo ho skočení do řeči nebo konec hovoru, ne chyba. */
  cancelled: boolean;
  status: number | undefined;
};

/** Jeden deník na hovor. Přepis nemá textový parametr, do logu patří jen značka. */
export function callJournal(caller: string | null) {
  const journalId = randomUUID();
  log.info('call_started', { journalId, caller: caller ? '***' : 'withheld' });

  return {
    status: (phase: 'started' | 'ringing' | 'answered' | 'media_closed' | 'completed' | 'failed') => log.info('call_status', { journalId, phase }),
    transcript: () => log.info('call_transcript_redacted', { journalId }),
    /** Jen řádek pro metriky. Útratu hovoru zapíše souhrn v /end (#1017, #1018), ne výkaz `app/spend.ts`. */
    speech(segment: SpokenSegment, anomaly: boolean) {
      log.info('speech_synthesized', { journalId, ...segment });
      if (anomaly) log.warn('tts_anomaly', { journalId, ...segment });
    },
    /** Odpověď mozku: jak skončila a co stála; bez ohlášené spotřeby je útrata neznámá, ne nulová. */
    brainResponse: (outcome: ResponseOutcome['status'], spend: RoleSpend | null) => log.info('brain_responded', {
      journalId, outcome, inputTokens: spend?.input_tokens, outputTokens: spend?.output_tokens, costMicrousd: spend?.cost_microusd,
    }),
    brainFailed: () => log.error('brain_failed', { journalId }),
    end: () => log.info('call_ended', { journalId }),
  };
}
